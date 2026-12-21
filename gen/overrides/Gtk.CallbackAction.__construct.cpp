/**
 * public function __construct(callable $callback)
 * An action that calls `function (GtkWidget $widget, mixed $args): bool` when its shortcut fires:
 * $widget is the controller's widget, $args the shortcut's arguments (null without), and true
 * says the key was handled - false, or no return value, lets the controller try its next shortcut.
 */
ZEND_METHOD(Gtk4_GtkCallbackAction, __construct) {
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_FUNC(fci, fcc)
  ZEND_PARSE_PARAMETERS_END();
  // Required: GTK calls a NULL GtkShortcutFunc unchecked when the shortcut fires.
  Callback *cb = callback_new(&fci.function_name, "GtkCallbackAction::__construct");
  GtkShortcutAction *action = gtk_callback_action_new(shortcut_func, cb, callback_notified_free);
  g_object_set_data(G_OBJECT(action), SHORTCUT_FUNC_KEY, cb);
  teardown_track_notified(cb, G_OBJECT(action), shortcut_func_clear);
  attach_new(object_from_zval(ZEND_THIS), G_OBJECT(action));
}
