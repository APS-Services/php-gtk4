/**
 * public function load_from_bytes(string $data): void
 * Loads $data into $css_provider.
 *
 * Checked like load_from_string(): CSS nested more than 256 blocks deep is a ValueError, and so
 * is data ending in an incomplete UTF-8 character, which GTK's tokenizer read past the end over.
 */
ZEND_METHOD(Gtk4_GtkCssProvider, load_from_bytes) {
  zend_string *data;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(data)
  ZEND_PARSE_PARAMETERS_END();
  GtkCssProvider *self = PHPGTK_SELF(GtkCssProvider, GTK_TYPE_CSS_PROVIDER);
  GBytes *bytes = css_bytes(data, 1);
  if (bytes == nullptr) RETURN_THROWS();
  gtk_css_provider_load_from_bytes(self, bytes);
  g_bytes_unref(bytes);
}
