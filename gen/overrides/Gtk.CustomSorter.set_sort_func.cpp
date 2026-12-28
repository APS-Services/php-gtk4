/**
 * public function set_sort_func(?callable $compare): void
 * Replace the callback `function (GObject $a, GObject $b): int` (null = keep original order) and
 * notify users. Any other answer than an int is reported as a TypeError and compares equal.
 */
ZEND_METHOD(Gtk4_GtkCustomSorter, set_sort_func) {
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_FUNC_OR_NULL(fci, fcc)
  ZEND_PARSE_PARAMETERS_END();
  GtkCustomSorter *sorter = PHPGTK_SELF(GtkCustomSorter, GTK_TYPE_CUSTOM_SORTER);
  if (!callback_allows_change(G_OBJECT(sorter))) RETURN_THROWS();
  callback_install<gtk_custom_sorter_set_sort_func>(sorter, compare_func, &fci,
                                                    "GtkCustomSorter::set_sort_func");
}
