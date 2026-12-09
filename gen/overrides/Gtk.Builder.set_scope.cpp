/**
 * public function set_scope(?GtkBuilderScope $scope): void
 * Sets the scope the builder should operate in.
 *
 * Only a scope a GtkBuilder handed out ({@see GtkBuilder::get_scope()}) is taken, and null gives
 * the builder a fresh one without handlers: GTK's own C scope resolves whatever C symbol a
 * document names (`type-func="abort"`, `<signal handler="abort">`), so any other scope is a
 * ValueError.
 */
ZEND_METHOD(Gtk4_GtkBuilder, set_scope) {
  zval *scope = nullptr;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS_OR_NULL(scope, class_for_gtype(GTK_TYPE_BUILDER_SCOPE))
  ZEND_PARSE_PARAMETERS_END();
  GtkBuilder *self = PHPGTK_SELF(GtkBuilder, GTK_TYPE_BUILDER);
  GObject *scope_o = nullptr;
  if (scope != nullptr) {
    scope_o = unwrap(scope, GTK_TYPE_BUILDER_SCOPE);
    if (scope_o == nullptr) RETURN_THROWS();
    if (G_OBJECT_TYPE(scope_o) != php_builder_scope_type()) {
      zend_argument_value_error(1,
                                "must be a scope a GtkBuilder handed out, or null (another "
                                "scope would resolve any C symbol a document names)");
      RETURN_THROWS();
    }
    gtk_builder_set_scope(self, GTK_BUILDER_SCOPE(scope_o));
    return;
  }
  // a fresh one: the current scope may be another builder's too, with handlers of its own
  GObject *fresh = G_OBJECT(g_object_new(php_builder_scope_type(), nullptr));
  gtk_builder_set_scope(self, GTK_BUILDER_SCOPE(fresh));
  g_object_unref(fresh);  // the builder holds it now
}
