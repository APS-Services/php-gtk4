// Two menu shapes GTK's menu widgets crash on when the menu changes (model.h, issue 172).
#include "model.h"

#include "globals.h"
#include "object.h"

#include <algorithm>
#include <optional>
#include <set>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>

namespace phpgtk {

namespace {

constexpr std::size_t max_depth = 1000;  // deeper is endless, refused before GTK has it (model.cpp)

// A walk over menus PHP may answer for: the menus met stay referenced until it is over, so an
// answer built afresh each time is not freed and its address taken by the next one, which `seen`
// would take for the same menu.
struct Walk {
  std::vector<GMenuModel *> held;
  Walk() = default;
  Walk(const Walk &) = delete;
  Walk &operator=(const Walk &) = delete;
  Walk(Walk &&) = delete;
  Walk &operator=(Walk &&) = delete;
  // Drops the references the walk took.
  ~Walk() {
    for (GMenuModel *menu : held) g_object_unref(menu);
  }
  // The link `link` of item `i` of `menu`, held by the walk, or nullptr.
  GMenuModel *link(GMenuModel *menu, gint64 i, const char *link) {
    GMenuModel *linked = g_menu_model_get_item_link(menu, static_cast<gint>(i), link);
    if (linked != nullptr) held.push_back(linked);
    return linked;
  }
};

template <class Look>
// `look` on `widget` and every widget below it until it answers true, or an answer of PHP's in it
// threw; popovers are children too.
bool any_below(GtkWidget *widget, Look &look) {
  if (look(widget) || EG(exception) != nullptr) return true;
  for (GtkWidget *child = gtk_widget_get_first_child(widget); child != nullptr;
       child = gtk_widget_get_next_sibling(child)) {
    if (any_below(child, look)) return true;
  }
  return false;
}

template <class Look>
// `look` on every widget of the process that may hold a menu tracker: those in a window, and those
// below a widget PHP has a handle on that is in none (a menu bar not added anywhere yet). Each top
// is referenced for the walk: PHP's answers run inside it.
bool any_widget(Look look) {
  std::vector<GtkWidget *> roots;
  const auto add = [&roots](GtkWidget *top) {
    if (std::ranges::find(roots, top) == roots.end())
      roots.push_back(GTK_WIDGET(g_object_ref(top)));
  };
  GList *toplevels = gtk_window_list_toplevels();
  for (GList *l = toplevels; l != nullptr; l = l->next) add(GTK_WIDGET(l->data));
  g_list_free(toplevels);
  for (const Object *handle : GTK4_G(widget_handles)) {
    GtkWidget *top = GTK_WIDGET(handle->obj);
    if (gtk_widget_get_root(top) != nullptr) continue;  // in a window: one of the toplevels
    while (gtk_widget_get_parent(top) != nullptr) top = gtk_widget_get_parent(top);
    add(top);
  }
  const bool found =
      std::ranges::any_of(roots, [&](GtkWidget *root) { return any_below(root, look); });
  for (GtkWidget *root : roots) g_object_unref(root);
  return found;
}

// Whether `menu` is below `at` through sections, `at` included; `twice` once it is reached a second
// way. `seen`: each menu walked, and whether `menu` is below it.
bool holds_section(GMenuModel *at, GMenuModel *menu, Walk *walk,
                   std::unordered_map<GMenuModel *, bool> *seen, bool *twice, std::size_t depth) {
  if (const auto met = seen->find(at); met != seen->end()) {
    *twice = *twice || met->second;
    return met->second;
  }
  (*seen)[at] = false;  // a loop is refused before GTK has it
  bool below = at == menu;
  const gint64 n_items = depth < max_depth ? model_count(at) : 0;
  for (gint64 i = 0; i < n_items && !*twice && EG(exception) == nullptr; i++) {
    GMenuModel *section = walk->link(at, i, G_MENU_LINK_SECTION);
    if (section == nullptr || EG(exception) != nullptr) continue;
    below = holds_section(section, menu, walk, seen, twice, depth + 1) || below;
  }
  (*seen)[at] = below;
  return below;
}

// The stack page a sliding popover names after the submenu's label, nullopt for none.
using Page = std::optional<std::string>;

// The label of item `i` of `menu`, nullopt for none.
Page label_of(GMenuModel *menu, gint64 i) {
  char *text = nullptr;
  if (g_menu_model_get_item_attribute(menu, static_cast<gint>(i), G_MENU_ATTRIBUTE_LABEL, "s",
                                      &text) == FALSE) {
    return std::nullopt;
  }
  Page label(text);
  g_free(text);
  return label;
}

// Whether removing items [`position`, `position` + `removed`) of `menu` removes a submenu labelled
// like the page it sits on, where `at`, below the page `page` through sections, is walked.
bool removes_own_page(GMenuModel *at, const Page &page, GMenuModel *menu, gint64 position,
                      gint64 removed, Walk *walk, std::set<std::pair<GMenuModel *, Page>> *seen,
                      std::size_t depth) {
  if (depth >= max_depth || !seen->emplace(at, page).second) return false;
  const gint64 n_items = model_count(at);
  for (gint64 i = 0; i < n_items && EG(exception) == nullptr; i++) {
    GMenuModel *section = walk->link(at, i, G_MENU_LINK_SECTION);
    if (section != nullptr && EG(exception) == nullptr &&
        removes_own_page(section, page, menu, position, removed, walk, seen, depth + 1)) {
      return true;
    }
    GMenuModel *submenu =
        EG(exception) == nullptr ? walk->link(at, i, G_MENU_LINK_SUBMENU) : nullptr;
    if (submenu == nullptr || EG(exception) != nullptr) continue;
    const Page label = label_of(at, i);
    if (at == menu && i >= position && i - position < removed && label.has_value() &&
        label == page) {
      return true;
    }
    if (EG(exception) == nullptr &&
        removes_own_page(submenu, label, menu, position, removed, walk, seen, depth + 1)) {
      return true;
    }
  }
  return false;
}

// Whether a view of any kind listens to `menu`: none, and no menu widget can have it.
bool viewed(GMenuModel *menu) {
  return g_signal_has_handler_pending(menu, g_signal_lookup("items-changed", G_TYPE_MENU_MODEL), 0,
                                      FALSE) == TRUE;
}

}  // namespace

// GTK bug (seen in 4.14 and 4.18): a GtkPopoverMenuBar's own tracker merges the sections of its
// menu, and looks the changed menu up by itself, so both of its handlers change the first copy and
// the remover runs off its list (gtk_menu_tracker_model_changed(), SIGSEGV). Its popovers, and
// GtkPopoverMenu, give each section a tracker of its own.
bool menu_twice_in_bar(GMenuModel *menu) {
  if (!viewed(menu)) return false;
  const OwnLook look(nullptr);
  const bool found = any_widget([&](GtkWidget *widget) {
    // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_POPOVER_MENU_BAR() macro expansion
    if (!GTK_IS_POPOVER_MENU_BAR(widget)) return false;
    GMenuModel *top = gtk_popover_menu_bar_get_menu_model(GTK_POPOVER_MENU_BAR(widget));
    Walk walk;
    std::unordered_map<GMenuModel *, bool> seen;
    bool twice = false;
    if (top != nullptr) holds_section(top, menu, &walk, &seen, &twice, 0);
    return twice;
  });
  return found || EG(exception) != nullptr;
}

// GTK bug (seen in 4.14 and 4.18): a sliding GtkPopoverMenu names each submenu's stack page after
// its label ("main": its own menu), and removing a submenu item removes the first page of that
// name: the one the item sits on, whose tracker is running, when the labels match (use after free
// in gtk_menu_section_box_remove_func(), SIGSEGV). A nested one has no pages.
bool menu_removes_own_page(GMenuModel *menu, gint64 position, gint64 removed) {
  if (removed <= 0 || !viewed(menu)) return false;
  const OwnLook look(nullptr);
  const bool found = any_widget([&](GtkWidget *widget) {
    // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_POPOVER_MENU() macro expansion
    if (!GTK_IS_POPOVER_MENU(widget)) return false;
    auto *popover = GTK_POPOVER_MENU(widget);
    GMenuModel *top = gtk_popover_menu_get_menu_model(popover);
    if (top == nullptr || (gtk_popover_menu_get_flags(popover) & GTK_POPOVER_MENU_NESTED) != 0) {
      return false;
    }
    Walk walk;
    std::set<std::pair<GMenuModel *, Page>> seen;
    return removes_own_page(top, std::string("main"), menu, position, removed, &walk, &seen, 0);
  });
  return found || EG(exception) != nullptr;
}

}  // namespace phpgtk
