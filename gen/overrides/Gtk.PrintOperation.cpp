// run() remembers its result so get_error() can tell whether there is one to hand out,
// set_defer_drawing() that a page waits for draw_page_finish(), and the `ready` signal that a
// preview runs (the GtkPrintOperationPreview methods ask).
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

// Set from GTK's `ready` until end_preview() while a PHP handler runs the preview (any non-null
// pointer: the operation itself). GTK keeps a preview's state private and its three
// GtkPrintOperationPreview slots check none of it: on an operation that has not run render_page()
// calls a NULL start_page, and after end_preview() is_selected() reads through the page ranges
// GTK freed and set to NULL (GtkPrintPages::Ranges). Their .pre hooks ask for this instead (the
// same quark, by its name).
GQuark previewing_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-previewing");
  return quark;
}

// Set once GTK's own preview took the operation (any non-null pointer): it renders the pages and
// ends the preview itself, and stays connected to `got-page-size` with data it frees at the end,
// so the three methods are refused for good.
GQuark gtk_preview_quark() {
  static const GQuark quark = g_quark_from_static_string("php-gtk4-print-gtk-preview");
  return quark;
}

// The class handler of `preview`, in place of GTK's and chaining up to it: it runs only when no
// handler took the preview over (the signal stops at the first true), which is how on_ready()
// tells whose preview it is.
gboolean on_class_preview(GtkPrintOperation *op, GtkPrintOperationPreview *preview,
                          GtkPrintContext *context, GtkWindow *parent) {
  g_object_set_qdata(G_OBJECT(op), gtk_preview_quark(), op);
  gboolean handled = FALSE;
  g_signal_chain_from_overridden_handler(op, preview, context, parent, &handled);
  return handled;
}

// Emission hook on `preview`, before any handler. A handler that takes the preview over (returns
// true) has to give the print context a cairo context, else GTK ends the process (g_error): so
// the context starts with one nobody sees, which the handler - or GTK's own preview - replaces.
gboolean on_preview(GSignalInvocationHint * /*hint*/, guint n_values, const GValue *values,
                    gpointer /*data*/) {
  auto *context = n_values > 2 ? GTK_PRINT_CONTEXT(g_value_get_object(&values[2])) : nullptr;
  if (context != nullptr && gtk_print_context_get_cairo_context(context) == nullptr) {
    cairo_surface_t *nowhere = cairo_recording_surface_create(CAIRO_CONTENT_COLOR_ALPHA, nullptr);
    cairo_t *cr = cairo_create(nowhere);
    gtk_print_context_set_cairo_context(context, cr, 72.0, 72.0);
    cairo_destroy(cr);
    cairo_surface_destroy(nowhere);
  }
  return TRUE;  // stay installed
}

// Emission hook on `ready`: GTK emits it once a preview can render pages. Marks the preview as
// running unless it is GTK's own (see previewing_quark()).
gboolean on_ready(GSignalInvocationHint * /*hint*/, guint /*n_values*/, const GValue *values,
                  gpointer /*data*/) {
  GObject *op = G_OBJECT(g_value_get_object(&values[0]));
  // only GTK emits it: emit() refuses the signal (EMIT_GUARDS)
  if (g_object_get_qdata(op, gtk_preview_quark()) == nullptr) g_object_set_qdata(op, previewing_quark(), op);
  return TRUE;  // stay installed
}

// Installs the emission hooks and the `preview` class handler once per process, before the first
// run() can draw a page or start a preview.
void watch_signals() {
  static const bool installed = [] {
    g_signal_override_class_handler("preview", GTK_TYPE_PRINT_OPERATION, G_CALLBACK(on_class_preview));
    g_signal_add_emission_hook(g_signal_lookup("draw-page", GTK_TYPE_PRINT_OPERATION), 0, on_draw_page,
                               nullptr, nullptr);
    g_signal_add_emission_hook(g_signal_lookup("preview", GTK_TYPE_PRINT_OPERATION), 0, on_preview, nullptr,
                               nullptr);
    g_signal_add_emission_hook(g_signal_lookup("ready", GTK_TYPE_PRINT_OPERATION_PREVIEW), 0, on_ready,
                               nullptr, nullptr);
    return true;
  }();
  (void)installed;
}

}  // namespace
