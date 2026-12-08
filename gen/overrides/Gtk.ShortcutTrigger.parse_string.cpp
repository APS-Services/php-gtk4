/**
 * public static function parse_string(string $string): ?GtkShortcutTrigger
 * Tries to parse the given string into a trigger.
 *
 * More than 64 alternatives (`a|b|...`) are a ValueError: GTK parses each `|` one recursion level
 * deeper, and a long enough string overflowed the stack.
 */
ZEND_METHOD(Gtk4_GtkShortcutTrigger, parse_string) {
  zend_string *string;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(string)
  ZEND_PARSE_PARAMETERS_END();
  if (!phpgtk::check_utf8(string, 1)) RETURN_THROWS();
  constexpr std::ptrdiff_t max_alternatives = 64;
  if (std::count(ZSTR_VAL(string), ZSTR_VAL(string) + ZSTR_LEN(string), '|') >= max_alternatives) {
    zend_argument_value_error(1, "must not hold more than %d alternatives ('|')",
                              static_cast<int>(max_alternatives));
    RETURN_THROWS();
  }
  GObject *obj = G_OBJECT(gtk_shortcut_trigger_parse_string(ZSTR_VAL(string)));
  wrap_new(obj, return_value);
  if (obj != nullptr) g_object_unref(obj);  // the handle took its own reference
}
