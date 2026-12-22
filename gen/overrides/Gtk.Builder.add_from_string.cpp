/**
 * public function add_from_string(string $buffer): bool
 * Parse $buffer and merge what it describes into $builder.
 *
 * GTK takes the length separately; a PHP string carries its own, and letting the script pass one
 * meant `add_from_string($xml, PHP_INT_MAX)` read past the end of the buffer.
 *
 * A document GTK would end the process on is a ValueError, before GTK reads it: a shortcut
 * trigger of more than 20 alternatives ('|'), a GtkShortcut pairing a signal action with
 * arguments, a GtkNamedAction or GtkSignalAction without its name, a <child> of an object that
 * takes none, a widget that ends up inside itself or a window inside a widget, an <object> of
 * a class GTK cannot instantiate - also inside a GtkBuilderListItemFactory's own document, where no
 * C symbol may be named either (no type-func, <signal> or <closure>). A type name resolves only
 * through the get-type function GIR names for it.
 */
ZEND_METHOD(Gtk4_GtkBuilder, add_from_string) {
  zend_string *buffer;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(buffer)
  ZEND_PARSE_PARAMETERS_END();
  if (!check_display("GtkBuilder::add_from_string()")) RETURN_THROWS();
  GtkBuilder *self = PHPGTK_SELF(GtkBuilder, GTK_TYPE_BUILDER);
  if (!check_utf8(buffer, 1)) RETURN_THROWS();
  if (!ui_acceptable(self, ZSTR_VAL(buffer), ZSTR_LEN(buffer), 1)) RETURN_THROWS();
  GError *error = nullptr;
  const gboolean ok = gtk_builder_add_from_string(self, ZSTR_VAL(buffer),
                                                  static_cast<gssize>(ZSTR_LEN(buffer)), &error);
  if (ok == FALSE) {
    throw_gerror(error);
    RETURN_THROWS();
  }
  RETURN_TRUE;
}
