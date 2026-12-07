/**
 * public function draw_page_finish(): void
 * Signals that the page set_defer_drawing() held back is drawn; a LogicException when no page
 * is waiting.
 */
ZEND_METHOD(Gtk4_GtkPrintOperation, draw_page_finish) {
  ZEND_PARSE_PARAMETERS_NONE();
  GtkPrintOperation *self = PHPGTK_SELF(GtkPrintOperation, GTK_TYPE_PRINT_OPERATION);
  if (g_object_steal_qdata(G_OBJECT(self), deferred_quark()) == nullptr) {
    zend_throw_exception_ex(spl_ce_LogicException, 0,
                            "Gtk4\\GtkPrintOperation::draw_page_finish(): no page is waiting - call "
                            "set_defer_drawing() in draw-page first");
    RETURN_THROWS();
  }
  gtk_print_operation_draw_page_finish(self);
}
