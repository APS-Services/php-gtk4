// What GTK takes on trust from a model PHP answers for: that a menu's links end somewhere, and that
// an items-changed removes no more items than GTK was told of. Neither can be asked of GTK, and
// both ended the process when wrong.
#pragma once
#include "php_gtk4.h"

#include <cstdint>

namespace phpgtk {

// Whether the links of `menu` lead back to a menu they came through, or to `inside`, the menu it is
// about to be put into: GTK's menu tracker recursed into that until SIGSEGV, or aborted on its
// `submenu != model` assertion. Menus nested more than a thousand deep count as well: an override
// that answers a new menu each time never ends either. True, too, when a PHP answer threw and that
// exception is pending.
bool menu_is_endless(GMenuModel *menu, GMenuModel *inside = nullptr);
// The same for a menu holding (a copy of) `item`.
bool menu_item_is_endless(GMenuItem *item, GMenuModel *inside);
// Whether GTK may follow `link`, what PHP answered a link of `menu` with: not when it is endless or
// leads back to `menu`, a ValueError naming `origin` then. An override may change its answer while
// GTK shows the menu. True while the binding or a script asks (OwnLook).
bool link_ends(GMenuModel *menu, GMenuModel *link, const char *origin);
// GTK's menu tracker asks get_item_link() whether an item is a section, and later takes it from
// get_item_links(): an override that answers the second time otherwise (null, a throw) left it a
// NULL section (issue 167). So the link slot keeps its last answer to GTK per menu (none while the
// binding or a script asks, OwnLook).
void link_answered(GMenuModel *menu, gint item_index, const char *link, GMenuModel *answer);
// A new reference to what `menu` answered GTK last for `item_index`'s `link`, or nullptr.
GMenuModel *answered_link(GMenuModel *menu, gint item_index, const char *link);

// What an OwnLook asks: a count or a link, or a menu's own links behind the ones an override of
// get_item_link() answers (its parent:: call).
enum class LookFor : std::uint8_t { Answer, OwnLinks };

// Held while the binding itself or a PHP script asks `model` (nullptr: any model) for its count or
// a link: PHP asks between a change and its announcement, when GTK does not know the new count yet
// (model_counted()), and may have any answer of its own (link_ends()). PHP answers meanwhile and
// may suspend its fiber, so the look holds for that fiber alone (module globals,
// GTK4_G(own_looks)).
class OwnLook {
 public:
  explicit OwnLook(const void *model, LookFor what = LookFor::Answer);
  ~OwnLook();
  OwnLook(const OwnLook &) = delete;
  OwnLook &operator=(const OwnLook &) = delete;
  OwnLook(OwnLook &&) = delete;
  OwnLook &operator=(OwnLook &&) = delete;
  static bool at(const void *model, LookFor what = LookFor::Answer);
};

// The count of a GMenuModel or GListModel now, asked as an OwnLook.
gint64 model_count(gpointer model);
// Whether a handler of `model`'s items-changed that is not PHP's and not blocked was connected
// after `handler`, so is still to come in the emission that runs it (callback_allows_change()).
// shortcut: one connected with G_CONNECT_AFTER before `handler` also runs later and is missed; no
// GTK view connects so, upgrade when one does (GObject would have to tell the phase of each).
bool listened_after(gpointer model, gulong handler);
// Called by the thunks of get_n_items (COUNTING_VFUNCS, gen/gir/config.php): GTK counts a model
// when it connects to items-changed, and goes by the announcements from there on. That answer is
// kept with the object, and every items-changed, GMenu's own included, moves it on.
void model_counted(gpointer model, gint64 n_items);
// Whether every view of `model`, as far as it was told, has `removed` items at `position`. True for
// a model GTK has not counted or lets go of; handlers PHP connected were told nothing.
bool model_announced(gpointer model, gint64 position, gint64 removed);
// Whether the count every view of the list model `model` was told, less `removed` and plus `added`,
// is `n_items`, the model's count now: a list view counts again after an items-changed. True for a
// model GTK has not counted or that no view has.
bool list_change_made(gpointer model, gint64 removed, gint64 added, gint64 n_items);
// The count the views of `model` go by: what it answers once PHP can't (the request is over).
gint64 model_last_count(gpointer model);
// The same for a change GMenu makes to the items it stores and announces itself: `position` as
// GMenu::insert() takes it (-1: at the end).
bool stored_change_announced(GMenu *menu, gint64 position, gint64 removed);

// Two shapes GTK's menu widgets crash on when the menu changes (menuview.cpp, issue 172), looked
// for in every GtkPopoverMenuBar and GtkPopoverMenu in a window or below a widget PHP holds.
// Whether `menu` is a section twice, through sections, in a GtkPopoverMenuBar's own menu: any
// change to it ends the process there.
bool menu_twice_in_bar(GMenuModel *menu);
// Whether removing `removed` items of `menu` from `position` on removes a submenu labelled like the
// submenu it sits in ("main": a popover's own menu), directly or through sections, in a sliding
// GtkPopoverMenu.
bool menu_removes_own_page(GMenuModel *menu, gint64 position, gint64 removed);

}  // namespace phpgtk
