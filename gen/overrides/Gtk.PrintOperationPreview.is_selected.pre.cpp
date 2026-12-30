/**
 * Whether page $page_nr (from 0) is among the pages the print settings select. Only while a
 * preview a `preview` handler took over runs, between the `ready` signal and end_preview() (a
 * LogicException otherwise).
 */
if (g_object_get_qdata(G_OBJECT(self), g_quark_from_static_string("php-gtk4-print-previewing")) == nullptr) {
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "Gtk4\\GtkPrintOperationPreview::is_selected(): no preview is running - only between "
                          "the `ready` signal and end_preview()");
  RETURN_THROWS();
}
