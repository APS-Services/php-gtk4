/**
 * public function set_action(?GtkShortcutAction $action): void
 * Sets the new action for $self to be $action.
 *
 * A signal action on a shortcut that has arguments is a LogicException: GTK would pass them to
 * the signal unchecked.
 */
ZEND_METHOD(Gtk4_GtkShortcut, set_action) {
  zval *action = nullptr;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS_OR_NULL(action, class_for_gtype(GTK_TYPE_SHORTCUT_ACTION))
  ZEND_PARSE_PARAMETERS_END();
  GtkShortcut *self = PHPGTK_SELF(GtkShortcut, GTK_TYPE_SHORTCUT);
  GObject *action_o = nullptr;
  if (action != nullptr) {
    action_o = unwrap(action, GTK_TYPE_SHORTCUT_ACTION);
    if (action_o == nullptr) RETURN_THROWS();
  }
  auto *shortcut_action = action_o != nullptr ? GTK_SHORTCUT_ACTION(action_o) : nullptr;
  if (!signal_action_without_arguments(shortcut_action, gtk_shortcut_get_arguments(self) != nullptr,
                                       "set_action()")) {
    RETURN_THROWS();
  }
  if (action_o != nullptr) g_object_ref(action_o);  // transfer full
  gtk_shortcut_set_action(self, shortcut_action);
}
