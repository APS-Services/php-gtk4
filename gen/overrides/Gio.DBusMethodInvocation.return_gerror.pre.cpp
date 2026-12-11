/**
 * Like g_dbus_method_invocation_return_error() but takes a #GError instead of the error domain,
 * error code and message.
 *
 * The exception's domain, code and message become the D-Bus error. An invocation answers once:
 * a second reply of any kind is a `LogicException`.
 */
if (!invocation_open(self, "return_gerror")) RETURN_THROWS();
invocation_answered(self);
