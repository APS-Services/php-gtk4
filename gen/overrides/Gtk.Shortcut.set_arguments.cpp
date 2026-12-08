/**
 * public function set_arguments(mixed $args = null): void
 * Sets the arguments to pass when activating the shortcut.
 *
 * Arguments for a shortcut whose action is a signal action are a LogicException: GTK would pass
 * them to the signal unchecked.
 */
ZEND_METHOD(Gtk4_GtkShortcut, set_arguments) {
  zval *args = nullptr;
  ZEND_PARSE_PARAMETERS_START(0, 1)
  Z_PARAM_OPTIONAL
  Z_PARAM_ZVAL(args)
  ZEND_PARSE_PARAMETERS_END();
  GtkShortcut *self = PHPGTK_SELF(GtkShortcut, GTK_TYPE_SHORTCUT);
  const bool has_args = args != nullptr && Z_TYPE_P(args) != IS_NULL;
  if (!signal_action_without_arguments(gtk_shortcut_get_action(self), has_args, "set_arguments()")) {
    RETURN_THROWS();
  }
  GVariant *args_v = nullptr;
  if (has_args) {
    args_v = php_to_variant(args, nullptr);
    if (args_v == nullptr) RETURN_THROWS();
    g_variant_ref_sink(args_v);
  }
  gtk_shortcut_set_arguments(self, args_v);
  if (args_v != nullptr) g_variant_unref(args_v);
}
