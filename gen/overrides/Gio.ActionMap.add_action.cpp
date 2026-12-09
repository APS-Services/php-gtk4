/**
 * public function add_action(GAction $action): void
 * Adds an action to the $action_map.
 *
 * An action whose parameter type has no D-Bus form (a maybe type, `mi`) is a ValueError on a map
 * that exports its actions over D-Bus, an application or an application window: GLib ended the
 * process describing it.
 */
ZEND_METHOD(Gtk4_GActionMap, add_action) {
  zval *action;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS(action, class_for_gtype(G_TYPE_ACTION))
  ZEND_PARSE_PARAMETERS_END();
  GActionMap *self = PHPGTK_SELF(GActionMap, G_TYPE_ACTION_MAP);
  GObject *action_o = unwrap(action, G_TYPE_ACTION);
  if (action_o == nullptr) RETURN_THROWS();
  if (!action_fits_map(G_OBJECT(self), G_ACTION(action_o), 1)) RETURN_THROWS();
  g_action_map_add_action(self, G_ACTION(action_o));
}
