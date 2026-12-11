/**
 * Tries to parse the given string into a trigger.
 *
 * More than 64 alternatives (`a|b|...`) are a ValueError: GTK parses each `|` one recursion level
 * deeper, and a long enough string overflowed the stack.
 */
if (std::count(ZSTR_VAL(string), ZSTR_VAL(string) + ZSTR_LEN(string), '|') >= max_trigger_alternatives) {
  zend_argument_value_error(1, "must not hold more than %d alternatives ('|')",
                            static_cast<int>(max_trigger_alternatives));
  RETURN_THROWS();
}
