// GCompareDataFunc (notified scope) hands over bare pointers GIR gives no type, so this trampoline is
// hand-written where Gtk.CustomFilter's is generated.
#include "core/callback.h"

namespace {

// GCompareDataFunc trampoline: (GObject $a, GObject $b) -> int. A failed call, or any other
// answer than an int, compares equal (callback_answer_order()).
gint compare_func(gconstpointer a, gconstpointer b, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  const BusyRun busy_run(cb);  // until GTK has its answer (core/callback.h)
  const char *origin = cb->origin;  // the call may free cb
  zval args[2];
  // NOLINTNEXTLINE(cppcoreguidelines-pro-type-const-cast) GLib's gconstpointer, items are GObjects
  wrap(G_OBJECT(const_cast<gpointer>(a)), &args[0]);
  // NOLINTNEXTLINE(cppcoreguidelines-pro-type-const-cast) GLib's gconstpointer, items are GObjects
  wrap(G_OBJECT(const_cast<gpointer>(b)), &args[1]);
  zval retval;
  callback_invoke(cb, 2, args, &retval);
  const gint result = callback_answer_order(&retval, origin);
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&args[0]);
  zval_ptr_dtor(&args[1]);
  return result;
}

}  // namespace
