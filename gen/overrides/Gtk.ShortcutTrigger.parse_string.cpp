/**
 * public static function parse_string(string $string): ?GtkShortcutTrigger
 * Tries to parse the given string into a trigger.
 *
 * More than 20 alternatives (`a|b|...`) are a ValueError: up to GTK 4.22 GTK parses each `|` one
 * recursion level deeper, and a long enough string overflowed the stack; GTK 4.24 drops the rest.
 *
 * A string with no key in it (`''`, `'<Control>'`) answers null like any other string that names
 * no trigger: GTK parses it as an accelerator without a key, a trigger that can never fire.
 */
ZEND_METHOD(Gtk4_GtkShortcutTrigger, parse_string) {
  zend_string *string;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(string)
  ZEND_PARSE_PARAMETERS_END();
  if (!phpgtk::check_utf8(string, 1)) RETURN_THROWS();
  if (std::count(ZSTR_VAL(string), ZSTR_VAL(string) + ZSTR_LEN(string), '|') >=
      max_trigger_alternatives) {
    zend_argument_value_error(1, "must not hold more than %d alternatives ('|')",
                              static_cast<int>(max_trigger_alternatives));
    RETURN_THROWS();
  }
  GObject *obj = G_OBJECT(gtk_shortcut_trigger_parse_string(ZSTR_VAL(string)));
  if (obj != nullptr && GTK_IS_KEYVAL_TRIGGER(obj) &&
      gtk_keyval_trigger_get_keyval(GTK_KEYVAL_TRIGGER(obj)) == 0) {
    g_object_unref(obj);
    RETURN_NULL();
  }
  wrap_new(obj, return_value);
  if (obj != nullptr) g_object_unref(obj);  // the handle took its own reference
}
