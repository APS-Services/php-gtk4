/**
 * public function load_from_string(string $string): void
 * Loads $string into $css_provider.
 *
 * CSS nested more than 256 blocks deep (`(`, `name(`, `[`, `{`; not counting those in strings,
 * comments or `url()`) is a ValueError: GTK's parser recurses once per level and deep enough text
 * ran it off the stack. What GTK reads itself is not checked - load_from_path(), an `@import`.
 */
ZEND_METHOD(Gtk4_GtkCssProvider, load_from_string) {
  zend_string *string;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(string)
  ZEND_PARSE_PARAMETERS_END();
  GtkCssProvider *self = PHPGTK_SELF(GtkCssProvider, GTK_TYPE_CSS_PROVIDER);
  if (!check_utf8(string, 1)) RETURN_THROWS();
  // what gtk_css_provider_load_from_string() does, with the bytes css_bytes() checked
  GBytes *bytes = css_bytes(string, 1);
  if (bytes == nullptr) RETURN_THROWS();
  gtk_css_provider_load_from_bytes(self, bytes);
  g_bytes_unref(bytes);
}
