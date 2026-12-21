// GtkCustomFilterFunc (notified scope): the PHP callable lives in a Callback owned by GTK.
#include "core/callback.h"
#include "core/teardown.h"

namespace {

// GtkCustomFilterFunc trampoline: (GObject $item) -> bool. A failed call hides the item.
gboolean match_func(gpointer item, gpointer data) {
  auto *cb = static_cast<Callback *>(data);
  const BusyRun busy_run(cb);  // until GTK has its answer (core/callback.h)
  zval arg;
  wrap(static_cast<GObject *>(item), &arg);
  zval retval;
  const bool ok = callback_invoke(cb, 1, &arg, &retval);
  const gboolean match = ok && !Z_ISUNDEF(retval) && zend_is_true(&retval) ? TRUE : FALSE;
  zval_ptr_dtor(&retval);
  zval_ptr_dtor(&arg);
  return match;
}

// GDestroyNotify for the match func.
void match_func_free(gpointer data) {
  teardown_untrack_notified(data);
  callback_free(data);
}

// teardown clear hook: drop the PHP callable from the filter.
void match_func_clear(GObject *owner) {
  gtk_custom_filter_set_filter_func(GTK_CUSTOM_FILTER(owner), nullptr, nullptr, nullptr);
}

// Install (or with null, remove) a PHP match func on `filter`.
void install_match_func(GtkCustomFilter *filter, zend_fcall_info *fci, const char *origin) {
  if (!ZEND_FCI_INITIALIZED(*fci)) {
    gtk_custom_filter_set_filter_func(filter, nullptr, nullptr, nullptr);
  } else {
    Callback *cb = callback_new(&fci->function_name, origin, G_OBJECT(filter));
    teardown_track_notified(cb, G_OBJECT(filter), match_func_clear);
    gtk_custom_filter_set_filter_func(filter, match_func, cb, match_func_free);
  }
  callback_drain();  // the previous func's notify ran inside the setter
}

}  // namespace
