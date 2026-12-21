// GCompareDataFunc (notified scope) hands over bare pointers GIR gives no type, so this trampoline is
// hand-written where Gtk.CustomFilter's is generated.
#include "core/callback.h"

namespace {

// GCompareDataFunc trampoline: (GObject $a, GObject $b) -> int. A failed call compares equal.
gint compare_func(gconstpointer a, gconstpointer b, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  const BusyRun busy_run(cb);  // until GTK has its answer (core/callback.h)
  zval args[2];
  // NOLINTNEXTLINE(cppcoreguidelines-pro-type-const-cast) GLib's gconstpointer, items are GObjects
  wrap(G_OBJECT(const_cast<gpointer>(a)), &args[0]);
  // NOLINTNEXTLINE(cppcoreguidelines-pro-type-const-cast) GLib's gconstpointer, items are GObjects
  wrap(G_OBJECT(const_cast<gpointer>(b)), &args[1]);
  zval retval;
  const bool ok = callback_invoke(cb, 2, args, &retval);
  gint result = 0;
  if (ok && !Z_ISUNDEF(retval)) {
    const zend_long v = zval_get_long(&retval);
    if (v < 0) result = -1;
    if (v > 0) result = 1;
  }
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&args[0]);
  zval_ptr_dtor(&args[1]);
  return result;
}

}  // namespace
