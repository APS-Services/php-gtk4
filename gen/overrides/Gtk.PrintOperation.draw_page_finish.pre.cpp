/**
 * Signals that the page set_defer_drawing() held back is drawn; a LogicException when no page
 * is waiting.
 */
if (g_object_steal_qdata(G_OBJECT(self), deferred_quark()) == nullptr) {
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "Gtk4\\GtkPrintOperation::draw_page_finish(): no page is waiting - call "
                          "set_defer_drawing() in draw-page first");
  RETURN_THROWS();
}
