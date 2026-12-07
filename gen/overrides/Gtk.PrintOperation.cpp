// run() remembers its result so get_error() can tell whether there is one to hand out, and
// set_defer_drawing() that a page waits for draw_page_finish().
#include "core/gsignal.h"

namespace {

// The GtkPrintOperationResult of the last run(), kept as qdata on the operation (a heap gint,
// freed with the operation).
GQuark last_result_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-last-result");
  return quark;
}

// GTK keeps a page's drawing state private, and draw_page_finish() checks none of it: without a
// deferred page it ends a page of a print context that is not there (SIGSEGV). The binding
// follows the state itself. Every draw-page emission passes on_draw_page() before any handler:
// one GTK started is recorded as `drawing` and clears `emitted`, one GObject::emit() started is
// recorded as `emitted`. Both are invocation hints, compared and never dereferenced (they live on
// their emission's stack): set_defer_drawing() takes effect only in a draw-page emission that is
// `drawing` and not `emitted`, and turns it into `deferred`, which draw_page_finish() takes. A
// stale hint cannot pass: the current emission's own hook wrote one of the two after it.
GQuark drawing_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-drawing");
  return quark;
}

// The last draw-page emission GObject::emit() started (see drawing_quark()).
GQuark emitted_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-emitted");
  return quark;
}

// Set while a page waits for draw_page_finish() (any non-null pointer: the operation itself).
GQuark deferred_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-deferred");
  return quark;
}

// Emission hook on draw-page: runs before every handler and the class closure (RUN_LAST), and
// records who started the emission (see drawing_quark()).
gboolean on_draw_page(GSignalInvocationHint *hint, guint /*n_values*/, const GValue *values,
                      gpointer /*data*/) {
  GObject *op = G_OBJECT(g_value_get_object(&values[0]));
  if (emission_from_php(op, hint->signal_id)) {
    g_object_set_qdata(op, emitted_quark(), hint);
  } else {
    g_object_set_qdata(op, drawing_quark(), hint);
    g_object_set_qdata(op, emitted_quark(), nullptr);
  }
  return TRUE;  // stay installed
}

// Installs on_draw_page() once per process, before the first run() can draw a page.
void watch_draw_page() {
  static const gulong hook = g_signal_add_emission_hook(
      g_signal_lookup("draw-page", GTK_TYPE_PRINT_OPERATION), 0, on_draw_page, nullptr, nullptr);
  (void)hook;
}

}  // namespace
