/**
 * public function add_objects_from_string(string $buffer, array $object_ids): bool
 * Parse $buffer, merging only the objects $object_ids names and what they hold (an object they
 * name by id must be listed too, or be in the builder already).
 *
 * The length comes from the PHP string, as in {@see GtkBuilder::add_from_string()}. An empty
 * $object_ids is a ValueError (GTK would refuse it with a CRITICAL and build nothing).
 *
 * A document GTK would end the process on is a ValueError, before GTK reads it: a shortcut
 * trigger of more than 20 alternatives ('|'), a GtkShortcut pairing a signal action with
 * arguments, a GtkNamedAction or GtkSignalAction without its name, a <child> of an object that
 * takes none, a widget that ends up inside itself or a window inside a widget, an <object> of
 * a class GTK cannot instantiate - also inside a GtkBuilderListItemFactory's own document, where no
 * C symbol may be named either (no type-func, <signal> or <closure>). A type name resolves only
 * through the get-type function GIR names for it.
 */
ZEND_METHOD(Gtk4_GtkBuilder, add_objects_from_string) {
  zend_string *buffer;
  zval *object_ids;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_STR(buffer)
  Z_PARAM_ARRAY(object_ids)
  ZEND_PARSE_PARAMETERS_END();
  if (!check_display("GtkBuilder::add_objects_from_string()")) RETURN_THROWS();
  GtkBuilder *self = PHPGTK_SELF(GtkBuilder, GTK_TYPE_BUILDER);
  if (!check_utf8(buffer, 1)) RETURN_THROWS();
  if (zend_hash_num_elements(Z_ARRVAL_P(object_ids)) == 0) {
    zend_argument_value_error(2, "must name at least one object");
    RETURN_THROWS();
  }
  char **ids = strv_from_php(object_ids);
  if (ids == nullptr) RETURN_THROWS();
  if (!ui_acceptable(self, ZSTR_VAL(buffer), ZSTR_LEN(buffer), 1, ids)) {
    g_strfreev(ids);
    RETURN_THROWS();
  }
  GError *error = nullptr;
  const gboolean ok = gtk_builder_add_objects_from_string(self, ZSTR_VAL(buffer),
                                                          static_cast<gssize>(ZSTR_LEN(buffer)),
                                                          const_cast<const char **>(ids), &error);
  g_strfreev(ids);
  if (ok == FALSE) {
    throw_gerror(error);
    RETURN_THROWS();
  }
  RETURN_TRUE;
}
