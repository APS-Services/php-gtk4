/**
 * public function select_region(int $start_offset, int $end_offset): void
 * Selects a range of characters in the label, if the label is selectable.
 *
 * The selection is the display's primary selection while the label has it; the label gives it
 * up when it goes, also one that was never shown.
 */
ZEND_METHOD(Gtk4_GtkLabel, select_region) {
  zend_long start_offset;
  zend_long end_offset;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_LONG(start_offset)
  Z_PARAM_LONG(end_offset)
  ZEND_PARSE_PARAMETERS_END();
  GtkLabel *self = PHPGTK_SELF(GtkLabel, GTK_TYPE_LABEL);
  if (!phpgtk::check_range<int>(start_offset, 1)) RETURN_THROWS();
  if (!phpgtk::check_range<int>(end_offset, 2)) RETURN_THROWS();
  gtk_label_select_region(self, static_cast<int>(start_offset), static_cast<int>(end_offset));
  watch_primary_claim(self);
}
