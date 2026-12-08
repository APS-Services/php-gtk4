// GtkShortcutFunc (notified scope): the PHP callable lives in a Callback owned by GTK. A callback
// action has no setter to take it back, so the Callback is also kept as qdata on the action:
// request teardown looks it up there and parks the callable (as Gtk.TreeListModel does).
#include "core/callback.h"
#include "core/teardown.h"
#include "core/variant.h"

namespace {

// Where the action keeps its Callback for the teardown hook below.
const char *const SHORTCUT_FUNC_KEY = "php-gtk4-shortcut-func";

// GtkShortcutFunc trampoline: (GtkWidget $widget, mixed $args) -> bool. True means the shortcut
// was handled; anything falsy (a missing return, a failed call) lets the controller try the next.
gboolean shortcut_func(GtkWidget *widget, GVariant *args, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  if (Z_ISUNDEF(cb->callable)) return FALSE;  // disarmed by request teardown
  zval argv[2];
  wrap(G_OBJECT(widget), &argv[0]);
  variant_to_php(args, &argv[1]);  // NULL (no arguments) is null
  zval retval;
  const bool ok = callback_invoke(cb, 2, argv, &retval);
  const gboolean handled = ok && !Z_ISUNDEF(retval) && zend_is_true(&retval) ? TRUE : FALSE;
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&argv[1]);
  zval_ptr_dtor(&argv[0]);
  return handled;
}

// GDestroyNotify: GTK dropped the callback (the action was finalized).
void shortcut_func_free(gpointer data) {
  teardown_untrack_notified(data);
  callback_free(data);
}

// teardown clear hook: the action keeps its callback to the grave, so release the callable while
// Zend is up and leave an inert Callback behind for GTK's notify.
void shortcut_func_clear(GObject *owner) {
  auto *cb = static_cast<Callback *>(g_object_get_data(owner, SHORTCUT_FUNC_KEY));
  if (cb == nullptr || Z_ISUNDEF(cb->callable)) return;
  zval callable = cb->callable;
  ZVAL_UNDEF(&cb->callable);
  callback_park(&callable);
}

}  // namespace
