// Menus that never end, and the counts GTK was told (model.h).
#include "model.h"

#include "globals.h"
#include "gsignal.h"
#include "subtype.h"

#include <string>
#include <unordered_map>

namespace phpgtk {

namespace {

// GTK draws a menu a thousand deep, and nobody writes one. The refusals name the number.
constexpr std::size_t max_menu_depth = 1000;

// The menus item `i` of `model` links to, each a reference: what GTK reads and the D-Bus exporter,
// a PHP override's answers to either link slot included (gen/overrides/Gio.MenuModel.cpp).
void collect_links(GMenuModel *model, gint i, std::vector<GMenuModel *> *links) {
  GMenuLinkIter *iter = g_menu_model_iterate_item_links(model, i);
  GMenuModel *link = nullptr;
  while (g_menu_link_iter_get_next(iter, nullptr, &link) == TRUE) links->push_back(link);
  g_object_unref(iter);
}

// ... and the links the native class (GMenu) stores below a PHP subclass, by its own count:
// whatever the subclass answers, a loop among them holds every menu in it for good.
void collect_stored_links(GMenuModel *model, std::vector<GMenuModel *> *links) {
  if (!is_php_type(G_OBJECT_TYPE(model))) return;
  const auto *native = G_MENU_MODEL_CLASS(subtype_native_class(G_OBJECT(model)));
  if (native->get_n_items == nullptr || native->get_item_links == nullptr) return;
  const gint n_items = native->get_n_items(model);
  for (gint i = 0; i < n_items; i++) {
    GHashTable *table = nullptr;
    native->get_item_links(model, i, &table);
    if (table == nullptr) continue;
    GHashTableIter iter;
    gpointer link = nullptr;
    g_hash_table_iter_init(&iter, table);
    while (g_hash_table_iter_next(&iter, nullptr, &link) == TRUE) {
      links->push_back(G_MENU_MODEL(g_object_ref(link)));
    }
    g_hash_table_unref(table);
  }
}

}  // namespace

// Depth first, so a chain that never ends reaches the limit before its siblings multiply. A PHP
// answer that threw and stays pending (Rethrow mode) leaves the walk unfinished: refused, and that
// exception is what the call throws. One parked inside a nested loop is not pending: the walk goes
// on with the slot's default answers, as in Log mode.
bool menu_is_endless(GMenuModel *menu, GMenuModel *inside) {
  std::unordered_map<GMenuModel *, bool> on_path;  // every menu met; false once walked to its end
  std::vector<GMenuModel *> held;                  // one reference to each until the walk is over
  struct Step {
    GMenuModel *menu;
    std::vector<GMenuModel *> links;  // still to walk
  };
  std::vector<Step> path;
  bool endless = false;
  // takes over the reference
  auto enter = [&](GMenuModel *next) {
    held.push_back(next);
    const auto [met, is_new] = on_path.try_emplace(next, true);
    if (!is_new) {
      endless = endless || met->second;
      return;
    }
    path.push_back({next, {}});
    endless = endless || path.size() > max_menu_depth;
    if (endless) return;
    const gint64 n_items = model_count(next);
    for (gint i = 0; i < n_items && EG(exception) == nullptr; i++) {
      collect_links(next, i, &path.back().links);
    }
    collect_stored_links(next, &path.back().links);
  };
  const OwnLook look(nullptr);
  if (inside != nullptr) on_path.emplace(inside, true);
  enter(static_cast<GMenuModel *>(g_object_ref(menu)));
  while (!path.empty() && !endless && EG(exception) == nullptr) {
    Step &step = path.back();
    if (step.links.empty()) {
      on_path[step.menu] = false;
      path.pop_back();
      continue;
    }
    GMenuModel *next = step.links.back();
    step.links.pop_back();
    enter(next);
  }
  for (const Step &step : path) held.insert(held.end(), step.links.begin(), step.links.end());
  for (GMenuModel *model : held) g_object_unref(model);
  return endless || EG(exception) != nullptr;
}

// A GMenuItem cannot list its links: a scratch menu with a copy of the item is walked.
bool menu_item_is_endless(GMenuItem *item, GMenuModel *inside) {
  GMenu *scratch = g_menu_new();
  g_menu_append_item(scratch, item);
  const bool endless = menu_is_endless(G_MENU_MODEL(scratch), inside);
  g_object_unref(scratch);
  return endless;
}

// Keyed by its own address, which is unique while it lives.
OwnLook::OwnLook(const void *model, LookFor what) {
  GTK4_G(own_looks).push_back(
      {.look = this, .model = model, .fiber = EG(active_fiber), .what = what});
}

// Not always the newest: another fiber's look may have begun since.
OwnLook::~OwnLook() {
  std::erase_if(GTK4_G(own_looks), [this](const OwnLookEntry &e) { return e.look == this; });
}

// Another fiber's question is not this one's.
bool OwnLook::at(const void *model, LookFor what) {
  return std::ranges::any_of(GTK4_G(own_looks), [&](const OwnLookEntry &e) {
    return (e.model == model || e.model == nullptr) && e.what == what &&
           e.fiber == EG(active_fiber);
  });
}

// What an answer inside the walk threw stands.
bool link_ends(GMenuModel *menu, GMenuModel *link, const char *origin) {
  // NOLINTNEXTLINE(readability-suspicious-call-argument) `link` is the one walked, `menu` its owner
  if (OwnLook::at(menu) || !menu_is_endless(link, menu)) return true;
  if (EG(exception) == nullptr) {
    zend_value_error(
        "%s(): Return value must not be this menu, contain it or itself, or nest more than 1000 "
        "deep",
        origin);
  }
  return false;
}

// A GMenuModel is no GListModel, and the other way round.
gint64 model_count(gpointer model) {
  const OwnLook look(model);
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_MENU_MODEL() macro expansion
  if (G_IS_MENU_MODEL(model)) return g_menu_model_get_n_items(G_MENU_MODEL(model));
  return g_list_model_get_n_items(G_LIST_MODEL(model));
}

namespace {

// What one view of a model was told: a handler of items-changed that PHP did not connect.
struct View {
  gulong handler;
  gint64 count;
};
struct Announced {
  std::vector<View> views;
  gint64 pending = -1;  // a menu's count that waits for the handler its tracker connects next
};

// qdata of a model whose count PHP answers.
GQuark announced_quark() {
  static const GQuark q = g_quark_from_static_string("php-gtk4-announced-count");
  return q;
}

// What is kept of `model`, nullptr before GTK counted it.
Announced *announced(gpointer model) {
  return static_cast<Announced *>(g_object_get_qdata(G_OBJECT(model), announced_quark()));
}

// The views of `model` that `told` does not know yet: handlers of items-changed that are not PHP's.
// GObject lists none: it finds one that is not blocked, so each is blocked until none is left. The
// known ones first, by their id: finding each of those again took a second with 300 views.
std::vector<gulong> new_views(gpointer model, const Announced *told) {
  const guint signal = g_signal_lookup("items-changed", G_OBJECT_TYPE(model));
  const auto of_php = static_cast<GSignalMatchType>(G_SIGNAL_MATCH_ID | G_SIGNAL_MATCH_DATA);
  const auto open = static_cast<GSignalMatchType>(G_SIGNAL_MATCH_ID | G_SIGNAL_MATCH_UNBLOCKED);
  g_signal_handlers_block_matched(model, of_php, signal, 0, nullptr, nullptr, php_closure_mark());
  for (const View &view : told->views) g_signal_handler_block(model, view.handler);
  std::vector<gulong> found;
  for (;;) {
    const gulong id = g_signal_handler_find(model, open, signal, 0, nullptr, nullptr, nullptr);
    if (id == 0) break;
    g_signal_handler_block(model, id);
    found.push_back(id);
  }
  for (const gulong id : found) g_signal_handler_unblock(model, id);
  for (const View &view : told->views) g_signal_handler_unblock(model, view.handler);
  g_signal_handlers_unblock_matched(model, of_php, signal, 0, nullptr, nullptr, php_closure_mark());
  return found;
}

// Drops the views that let go of `model`.
void drop_gone_views(gpointer model, Announced *told) {
  std::erase_if(told->views, [model](const View &view) {
    return g_signal_handler_is_connected(model, view.handler) == FALSE;
  });
}

// The id GObject gives out next: they count up over all signals.
gulong next_handler_id(gpointer model) {
  const gulong id = g_signal_connect(model, "items-changed", G_CALLBACK(+[] {}), nullptr);
  g_signal_handler_disconnect(model, id);
  return id;
}

// Drops the views that let go of `model` and takes in those new since. GTK's menu tracker counts
// and then connects: it was told the count that waits (`pending`). Its list models and a context
// menu connect and then count: that one is the newest handler there is, and told `count` (-1:
// nobody counts now).
void update_views(gpointer model, Announced *told, gint64 count) {
  drop_gone_views(model, told);
  if (told->pending < 0 && count < 0) return;
  const std::vector<gulong> found = new_views(model, told);
  if (found.empty()) return;
  const gulong counting = told->pending < 0 || count < 0 ? 0 : next_handler_id(model) - 1;
  for (const gulong id : found) {
    const bool waited = told->pending >= 0 && id != counting;
    told->views.push_back({.handler = id, .count = waited ? told->pending : count});
  }
  told->pending = -1;
}

// link_answered(): the last answer, held with the menu (the menu holds its sections anyway).
struct LastLink {
  gint item_index;
  std::string link;
  GMenuModel *answer;  // owned, nullptr for none
};

// The menu's quark for it.
GQuark last_link_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-last-link");
  return quark;
}

// Destroy notify of the menu's LastLink.
void free_last_link(gpointer data) {
  auto *last = static_cast<LastLink *>(data);
  if (last->answer != nullptr) g_object_unref(last->answer);
  delete last;
}

// Emission hook of items-changed, run before the handlers: moves the counts on.
gboolean on_items_changed(GSignalInvocationHint *, guint, const GValue *params, gpointer) {
  // a change moves the items: what GTK was told of one is not the item at that index any more
  g_object_set_qdata(static_cast<GObject *>(g_value_get_object(&params[0])), last_link_quark(),
                     nullptr);
  Announced *told = announced(g_value_get_object(&params[0]));
  if (told != nullptr) {
    const bool list = G_VALUE_HOLDS_UINT(&params[2]);  // a GMenuModel's counts are gint
    const auto count = [&](guint i) -> gint64 {
      return list ? gint64{g_value_get_uint(&params[i])} : gint64{g_value_get_int(&params[i])};
    };
    const gint64 more = count(3) - count(2);
    for (View &view : told->views) view.count += more;
    if (told->pending >= 0) told->pending = std::max<gint64>(told->pending + more, 0);
  }
  return TRUE;  // stay
}

// Hooks the signal of the interface or class `owner`, for the life of the process.
gulong hook_items_changed(GType owner) {
  return g_signal_add_emission_hook(g_signal_lookup("items-changed", owner), 0, on_items_changed,
                                    nullptr, nullptr);
}

// The hook on GMenuModel's items-changed, once: model_counted() and link_answered() both need it.
void hook_menu_items_changed() {
  static const gulong menu_hook = hook_items_changed(G_TYPE_MENU_MODEL);
  (void)menu_hook;
}

}  // namespace

// Whether a handler of `model`'s items-changed that is not PHP's and not blocked was connected
// after `handler`: found as new_views() finds them, the earlier ones blocked until the check is
// done. shortcut: an earlier one of connect_after() runs later too and is missed (model.h).
bool listened_after(gpointer model, gulong handler) {
  const guint signal = g_signal_lookup("items-changed", G_OBJECT_TYPE(model));
  const auto of_php = static_cast<GSignalMatchType>(G_SIGNAL_MATCH_ID | G_SIGNAL_MATCH_DATA);
  const auto open = static_cast<GSignalMatchType>(G_SIGNAL_MATCH_ID | G_SIGNAL_MATCH_UNBLOCKED);
  g_signal_handlers_block_matched(model, of_php, signal, 0, nullptr, nullptr, php_closure_mark());
  std::vector<gulong> earlier;
  gulong id = 0;
  while ((id = g_signal_handler_find(model, open, signal, 0, nullptr, nullptr, nullptr)) != 0 &&
         id < handler) {
    g_signal_handler_block(model, id);
    earlier.push_back(id);
  }
  for (const gulong blocked : earlier) g_signal_handler_unblock(model, blocked);
  g_signal_handlers_unblock_matched(model, of_php, signal, 0, nullptr, nullptr, php_closure_mark());
  return id != 0;
}

// Only GTK's own questions: a look of ours or the override's parent:: call is no answer to GTK.
void link_answered(GMenuModel *menu, gint item_index, const char *link, GMenuModel *answer) {
  if (link == nullptr || OwnLook::at(menu) || OwnLook::at(menu, LookFor::OwnLinks)) return;
  hook_menu_items_changed();  // which drops it
  auto *last =
      new LastLink{.item_index = item_index,
                   .link = link,
                   .answer = answer != nullptr ? G_MENU_MODEL(g_object_ref(answer)) : nullptr};
  g_object_set_qdata_full(G_OBJECT(menu), last_link_quark(), last, free_last_link);
}

// A new reference, or nullptr.
GMenuModel *answered_link(GMenuModel *menu, gint item_index, const char *link) {
  const auto *last =
      static_cast<const LastLink *>(g_object_get_qdata(G_OBJECT(menu), last_link_quark()));
  if (last == nullptr || last->answer == nullptr || last->item_index != item_index ||
      last->link != link) {
    return nullptr;
  }
  return G_MENU_MODEL(g_object_ref(last->answer));
}

// What GTK is told when it counts `model`, kept for the view that asks (update_views()). A view
// that has its count keeps it: the model may have changed without a word since, and GTK does not
// know.
void model_counted(gpointer model, gint64 n_items) {
  Announced *told = announced(model);
  if (OwnLook::at(model)) {
    // no view is counting: one that is new was told what waits. The walk asks before GTK gets a
    // menu once more, so update_views() need not guess whose handler the newest is.
    if (told != nullptr) update_views(model, told, -1);
    return;
  }
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_MENU_MODEL() macro expansion
  const bool menu = G_IS_MENU_MODEL(model);
  if (menu) {
    hook_menu_items_changed();
  } else {
    static const gulong list_hook = hook_items_changed(G_TYPE_LIST_MODEL);
    (void)list_hook;
  }
  if (told == nullptr) {
    told = new Announced;
    g_object_set_qdata_full(G_OBJECT(model), announced_quark(), told,
                            [](gpointer p) { delete static_cast<Announced *>(p); });
  }
  update_views(model, told, n_items);
  if (menu) told->pending = n_items;
}

// A list view asks as it goes, and aborts when the rows it holds are more than the answer.
gint64 model_last_count(gpointer model) {
  const Announced *told = announced(model);
  if (told == nullptr) return 0;
  gint64 most = 0;
  for (const View &view : told->views) {
    if (g_signal_handler_is_connected(model, view.handler) == FALSE) continue;
    most = std::max<gint64>(most, view.count);
  }
  return most;
}

// A view PHP answered no count yet goes by nothing: only the ones that were told are asked.
bool model_announced(gpointer model, gint64 position, gint64 removed) {
  Announced *told = announced(model);
  if (told == nullptr) return true;
  update_views(model, told, -1);
  return std::ranges::all_of(told->views,
                             [&](const View &view) { return position + removed <= view.count; });
}

// A list view aborted when its count after the change was not the model's (issue 166): announced
// before the change was made, or two changes announced one by one. Every view hears it, and any of
// them may be a list view: views told different counts (a change made without a word) fit no
// announcement - refused until the views left were told one count.
bool list_change_made(gpointer model, gint64 removed, gint64 added, gint64 n_items) {
  Announced *told = announced(model);
  if (told == nullptr) return true;
  update_views(model, told, -1);
  return std::ranges::all_of(
      told->views, [&](const View &view) { return view.count - removed + added == n_items; });
}

// GMenu counts what it stores, whatever an override of get_n_items() says.
bool stored_change_announced(GMenu *menu, gint64 position, gint64 removed) {
  const auto *native = static_cast<const GMenuModelClass *>(subtype_native_class(G_OBJECT(menu)));
  const gint64 stored = native->get_n_items(G_MENU_MODEL(menu));
  if (position < 0 || position > stored) position = stored;
  return model_announced(menu, position, removed);
}

}  // namespace phpgtk
