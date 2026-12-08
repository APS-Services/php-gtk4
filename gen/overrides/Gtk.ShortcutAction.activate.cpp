/**
 * public function activate(int $flags, GtkWidget $widget, mixed $args = null): bool
 * Activates the action on the $widget with the given $args.
 *
 * A named action activates like GtkWidget::activate_action(): $args converts to the parameter
 * type the action declares (`list.activate-item` takes a `u`). A signal or named action that runs
 * a handler GTK only expects from a widget in the right state (`signal(insert-emoji)`,
 * `action(misc.insert-emoji)` on an unrealized GtkTextView) is a LogicException, as the same
 * signal is for emit() and the same action for activate_action(). A signal action takes no
 * $args: GTK would pass them to the signal unchecked (emit() checks them).
 */
ZEND_METHOD(Gtk4_GtkShortcutAction, activate) {
  zend_long flags;
  zval *widget;
  zval *args = nullptr;
  ZEND_PARSE_PARAMETERS_START(2, 3)
  Z_PARAM_LONG(flags)
  Z_PARAM_OBJECT_OF_CLASS(widget, class_for_gtype(GTK_TYPE_WIDGET))
  Z_PARAM_OPTIONAL
  Z_PARAM_ZVAL(args)
  ZEND_PARSE_PARAMETERS_END();
  GtkShortcutAction *self = PHPGTK_SELF(GtkShortcutAction, GTK_TYPE_SHORTCUT_ACTION);
  if (!phpgtk::check_flags(GTK_TYPE_SHORTCUT_ACTION_FLAGS, flags, 1)) RETURN_THROWS();
  GObject *widget_o = unwrap(widget, GTK_TYPE_WIDGET);
  if (widget_o == nullptr) RETURN_THROWS();
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_NAMED_ACTION() macro expansion
  if (GTK_IS_NAMED_ACTION(self)) {  // activate_action()'s conversion and guard, GTK's dispatch
    GVariant *parameter = nullptr;
    if (!widget_action_parameter(GTK_WIDGET(widget_o),
                                 gtk_named_action_get_action_name(GTK_NAMED_ACTION(self)), args, 3,
                                 "activate()", &parameter)) {
      RETURN_THROWS();
    }
    const gboolean handled = gtk_shortcut_action_activate(
        self, static_cast<GtkShortcutActionFlags>(flags), GTK_WIDGET(widget_o), parameter);
    if (parameter != nullptr) g_variant_unref(parameter);
    RETURN_BOOL(handled);
  }
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_SIGNAL_ACTION() macro expansion
  if (GTK_IS_SIGNAL_ACTION(self)) {
    const bool has_args = args != nullptr && Z_TYPE_P(args) != IS_NULL;
    if (!signal_action_without_arguments(self, has_args, "activate()")) RETURN_THROWS();
    const guint id = g_signal_lookup(gtk_signal_action_get_signal_name(GTK_SIGNAL_ACTION(self)),
                                     G_OBJECT_TYPE(widget_o));
    GSignalQuery query;
    g_signal_query(id, &query);  // id 0 leaves query.signal_id 0, which no rule matches
    if (id != 0 && !emit_allowed(widget_o, query, "activate()")) RETURN_THROWS();
  }
  GVariant *args_v = nullptr;
  if (args != nullptr && Z_TYPE_P(args) != IS_NULL) {
    args_v = php_to_variant(args, nullptr);
    if (args_v == nullptr) RETURN_THROWS();
    g_variant_ref_sink(args_v);
  }
  gboolean call_result = gtk_shortcut_action_activate(
      self, static_cast<GtkShortcutActionFlags>(flags), GTK_WIDGET(widget_o), args_v);
  if (args_v != nullptr) g_variant_unref(args_v);
  RETURN_BOOL(call_result);
}
