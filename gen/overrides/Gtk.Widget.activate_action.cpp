/**
 * public function activate_action(string $name, mixed $args = null): bool
 * Looks up the action in the action groups associated with $widget and its ancestors, and
 * activates it.
 *
 * $args is converted to the parameter type the action declares - a class action's
 * (`list.activate-item` takes a `u`, `list.select-item` a `(ubb)` tuple from a list), or the
 * type the group inserted under the name's prefix, the application window (`win.`) or the
 * application (`app.`) declares for it - and inferred from the value only when nothing answers
 * to the name. A value that does not fit is a TypeError, a missing required parameter a
 * ValueError. An action that runs a handler GTK only expects from a widget in the right state
 * (`misc.insert-emoji` on an unrealized GtkTextView) is a LogicException.
 */
ZEND_METHOD(Gtk4_GtkWidget, activate_action) {
  zend_string *name;
  zval *args = nullptr;
  ZEND_PARSE_PARAMETERS_START(1, 2)
  Z_PARAM_STR(name)
  Z_PARAM_OPTIONAL
  Z_PARAM_ZVAL(args)
  ZEND_PARSE_PARAMETERS_END();
  GtkWidget *self = PHPGTK_SELF(GtkWidget, GTK_TYPE_WIDGET);
  if (!phpgtk::check_utf8(name, 1)) RETURN_THROWS();
  GVariant *parameter = nullptr;
  if (!widget_action_parameter(self, ZSTR_VAL(name), args, 2, "activate_action()", &parameter)) {
    RETURN_THROWS();
  }
  const gboolean found = gtk_widget_activate_action_variant(self, ZSTR_VAL(name), parameter);
  if (parameter != nullptr) g_variant_unref(parameter);
  RETURN_BOOL(found);
}
