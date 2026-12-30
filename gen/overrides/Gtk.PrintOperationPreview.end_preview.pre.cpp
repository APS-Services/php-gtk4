/**
 * Ends the preview: the operation emits `end-print` and `done`. Every preview a `preview` handler
 * took over ends with it, once (a LogicException when none is running).
 */
// stolen, not read: `done` is emitted after GTK freed the page ranges is_selected() reads
if (g_object_steal_qdata(G_OBJECT(self), g_quark_from_static_string("php-gtk4-print-previewing")) == nullptr) {
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "Gtk4\\GtkPrintOperationPreview::end_preview(): no preview is running - only between "
                          "the `ready` signal and end_preview()");
  RETURN_THROWS();
}
