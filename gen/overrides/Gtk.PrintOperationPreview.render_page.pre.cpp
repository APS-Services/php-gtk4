/**
 * Renders page $page_nr (from 0) into the cairo context the print context holds: the operation
 * emits `request-page-setup`, `got-page-size` and `draw-page` for it. Only while a preview a
 * `preview` handler took over runs, between the `ready` signal and end_preview(), and one page
 * at a time: not from a handler of those three signals, and not while a page waits for
 * draw_page_finish() (a LogicException otherwise).
 */
if (g_object_get_qdata(G_OBJECT(self), g_quark_from_static_string("php-gtk4-print-previewing")) == nullptr) {
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "Gtk4\\GtkPrintOperationPreview::render_page(): no preview is running - only between "
                          "the `ready` signal and end_preview()");
  RETURN_THROWS();
}
// GTK's own loops start a page only when the last one is finished; this method is the one way
// to start a second: finishing the first then drops the page setup of the second, which the
// print context still holds (a use after free).
{
  const GSignalInvocationHint *hint = g_signal_get_invocation_hint(self);
  const bool in_page =
      hint != nullptr && (hint->signal_id == g_signal_lookup("draw-page", GTK_TYPE_PRINT_OPERATION) ||
                          hint->signal_id == g_signal_lookup("request-page-setup", GTK_TYPE_PRINT_OPERATION) ||
                          hint->signal_id == g_signal_lookup("got-page-size", GTK_TYPE_PRINT_OPERATION_PREVIEW));
  if (in_page ||
      g_object_get_qdata(G_OBJECT(self), g_quark_from_static_string("php-gtk4-print-deferred")) != nullptr) {
    zend_throw_exception_ex(spl_ce_LogicException, 0,
                            "Gtk4\\GtkPrintOperationPreview::render_page(): the page before is not "
                            "finished - not from a handler of that page, nor before draw_page_finish()");
    RETURN_THROWS();
  }
}
