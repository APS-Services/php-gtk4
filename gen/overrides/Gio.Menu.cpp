// Prelude for Gtk4\GMenu: the cycle check its submenu, section and item insertions share.
#include <unordered_set>
#include <vector>

namespace {

// Whether `target` is `from` or a menu `from` links to at any depth. A menu that contains itself
// sends GTK's menu tracker into endless recursion (SIGSEGV) or its `submenu != model` assertion
// (an abort) once a GtkPopoverMenu shows it, so ARG_PRECONDITIONS refuses the link that would
// close the loop. Each model is walked once, and held (once) while the walk runs.
bool menu_reaches(GMenuModel *from, GMenuModel *target) {
  std::unordered_set<GMenuModel *> seen{from};
  std::vector<GMenuModel *> todo{from};
  std::vector<GMenuModel *> held;
  bool found = false;
  while (!todo.empty() && EG(exception) == nullptr) {
    GMenuModel *model = todo.back();
    todo.pop_back();
    if (model == target) {
      found = true;
      break;
    }
    // A PHP subclass of GMenu may answer get_n_items() and get_item_link() itself, and GTK's menu
    // tracker asks get_item_link(): its answers are walked then. Otherwise every link is read
    // from GMenu's own array, which it indexes without a bound - so by GMenu's own count, not
    // by one an override of get_n_items() claims.
    const GMenuModelClass *own = G_MENU_MODEL_GET_CLASS(model);
    const auto *native = static_cast<const GMenuModelClass *>(subtype_native_class(G_OBJECT(model)));
    const bool php_links = own->get_item_link != native->get_item_link;
    const gint n_items = php_links ? g_menu_model_get_n_items(model) : native->get_n_items(model);
    for (gint i = 0; i < n_items; i++) {
      std::vector<GMenuModel *> linked;
      if (php_links) {
        for (const char *name : {G_MENU_LINK_SECTION, G_MENU_LINK_SUBMENU}) {
          if (EG(exception) != nullptr) break;
          GMenuModel *link = g_menu_model_get_item_link(model, i, name);
          if (link != nullptr) linked.push_back(link);
        }
      } else {
        GMenuLinkIter *links = g_menu_model_iterate_item_links(model, i);
        GMenuModel *link = nullptr;
        while (g_menu_link_iter_get_next(links, nullptr, &link) == TRUE) linked.push_back(link);
        g_object_unref(links);
      }
      for (GMenuModel *link : linked) {
        if (seen.insert(link).second) {
          held.push_back(link);
          todo.push_back(link);
        } else {
          g_object_unref(link);  // its first reference keeps it until the walk ends
        }
      }
    }
  }
  for (GMenuModel *model : held) g_object_unref(model);
  // A PHP answer that threw and stays pending (Rethrow mode) leaves the walk unfinished: refused,
  // so nothing is inserted and that exception is what the call throws. One parked inside a nested
  // loop is not pending: the walk goes on with the slot's default answers, as in Log mode.
  return found || EG(exception) != nullptr;
}

// Whether a link `item` carries reaches `target`. A GMenuItem cannot list its links, so a scratch
// menu holding a copy of the item is walked instead.
bool item_reaches(GMenuItem *item, GMenuModel *target) {
  GMenu *scratch = g_menu_new();
  g_menu_append_item(scratch, item);
  const bool found = menu_reaches(G_MENU_MODEL(scratch), target);
  g_object_unref(scratch);
  return found;
}

}  // namespace
