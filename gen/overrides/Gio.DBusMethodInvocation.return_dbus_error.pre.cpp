/**
 * Finishes handling a D-Bus method call by returning an error.
 *
 * `$error_name` is a valid D-Bus error name, `org.example.Failed`. An invocation answers once:
 * a second reply of any kind is a `LogicException`.
 */
if (!g_dbus_is_name(ZSTR_VAL(error_name))) {
  zend_argument_value_error(1, "must be a D-Bus error name, \"%s\" given", ZSTR_VAL(error_name));
  RETURN_THROWS();
}
if (!invocation_open(self, "return_dbus_error")) RETURN_THROWS();
invocation_answered(self);
