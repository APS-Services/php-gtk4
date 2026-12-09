/**
 * public function export_action_group(string $object_path, GActionGroup $action_group): int
 * Exports $action_group on $connection at $object_path.
 *
 * A group holding an action whose parameter type has no D-Bus form (a maybe type, `mi`) is a
 * ValueError: GLib ended the process describing it to the first client that asked. A PHP group
 * that names such a type later, from get_action_parameter_type(), has the answer refused (a
 * ValueError for the exception handler) and its action described without a parameter.
 */
ZEND_METHOD(Gtk4_GDBusConnection, export_action_group) {
  zend_string *object_path;
  zval *action_group;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_STR(object_path)
  Z_PARAM_OBJECT_OF_CLASS(action_group, class_for_gtype(G_TYPE_ACTION_GROUP))
  ZEND_PARSE_PARAMETERS_END();
  GDBusConnection *self = PHPGTK_SELF(GDBusConnection, G_TYPE_DBUS_CONNECTION);
  if (!phpgtk::check_utf8(object_path, 1)) RETURN_THROWS();
  if (!(g_variant_is_object_path(ZSTR_VAL(object_path)))) {
    zend_argument_value_error(1, "must be a D-Bus object path");
    RETURN_THROWS();
  }
  GObject *action_group_o = unwrap(action_group, G_TYPE_ACTION_GROUP);
  if (action_group_o == nullptr) RETURN_THROWS();
  if (!group_exportable(G_ACTION_GROUP(action_group_o), 2)) RETURN_THROWS();
  GError *error = nullptr;
  const auto value = static_cast<zend_long>(g_dbus_connection_export_action_group(
      self, ZSTR_VAL(object_path), G_ACTION_GROUP(action_group_o), &error));
  if (error != nullptr) {
    throw_gerror(error);
    RETURN_THROWS();
  }
  mark_exported(action_group_o);
  RETURN_LONG(value);
}
