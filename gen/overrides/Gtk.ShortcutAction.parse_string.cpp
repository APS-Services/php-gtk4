/**
 * public static function parse_string(string $string): ?GtkShortcutAction
 * Tries to parse the given string into an action: `nothing`, `activate`, `mnemonic-activate`,
 * `action(NAME)` or `signal(NAME)`; null when $string is none of them.
 *
 * An empty NAME is null too: GTK builds the named or signal action anyway, and its constructor
 * g_assert()s a non-empty name - a Gtk-ERROR that ends the process.
 */
ZEND_METHOD(Gtk4_GtkShortcutAction, parse_string) {
  zend_string *string;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(string)
  ZEND_PARSE_PARAMETERS_END();
  if (!phpgtk::check_utf8(string, 1)) RETURN_THROWS();
  for (const char *function : {"action()", "signal()"}) {
    if (strncmp(ZSTR_VAL(string), function, strlen(function)) == 0) RETURN_NULL();
  }
  GObject *obj = G_OBJECT(gtk_shortcut_action_parse_string(ZSTR_VAL(string)));
  wrap_new(obj, return_value);
  if (obj != nullptr) g_object_unref(obj);  // the handle took its own reference
}
