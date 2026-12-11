/**
 * Sets up the operation to wait for draw_page_finish() before it goes on to the next page; only
 * from a `draw-page` handler while GTK draws that page, once (a LogicException otherwise).
 */
const GSignalInvocationHint *hint = g_signal_get_invocation_hint(self);
if (hint == nullptr ||
    hint->signal_id != g_signal_lookup("draw-page", GTK_TYPE_PRINT_OPERATION) ||
    g_object_get_qdata(G_OBJECT(self), drawing_quark()) != hint ||
    g_object_get_qdata(G_OBJECT(self), emitted_quark()) == hint) {
  zend_throw_exception_ex(
      spl_ce_LogicException, 0,
      "Gtk4\\GtkPrintOperation::set_defer_drawing(): only from a draw-page handler while "
      "GTK draws the page, and once");
  RETURN_THROWS();
}
