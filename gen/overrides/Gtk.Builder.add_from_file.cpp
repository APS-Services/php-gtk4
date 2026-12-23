/**
 * public function add_from_file(string $filename): bool
 * Parses a file containing a UI definition and merges it with the current contents of
 * $builder.
 *
 * A document GTK would end the process on is a ValueError, before GTK reads it: a shortcut
 * trigger of more than 20 alternatives ('|'), a GtkShortcut pairing a signal action with
 * arguments, a GtkNamedAction or GtkSignalAction without its name, a <child> of an object that
 * takes none, a widget that ends up inside itself or a window inside a widget, an <object> of
 * a class GTK cannot instantiate - also inside a GtkBuilderListItemFactory's own document, where no
 * C symbol may be named either (no type-func, <signal> or <closure>). A type name resolves only
 * through the get-type function GIR names for it. A file must be a regular file in markup form, not
 * GTK's precompiled one.
 */
ZEND_METHOD(Gtk4_GtkBuilder, add_from_file) {
  zend_string *filename;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_PATH_STR(filename)
  ZEND_PARSE_PARAMETERS_END();
  if (!check_display("GtkBuilder::add_from_file()")) RETURN_THROWS();
  GtkBuilder *self = PHPGTK_SELF(GtkBuilder, GTK_TYPE_BUILDER);
  zend_string *filename_abs = phpgtk::absolute_filename(filename, 1);
  if (filename_abs == nullptr) RETURN_THROWS();
  if (!ui_file_acceptable(self, ZSTR_VAL(filename_abs), 1)) {
    zend_string_release(filename_abs);
    RETURN_THROWS();
  }
  GError *error = nullptr;
  const gboolean ok = gtk_builder_add_from_file(self, ZSTR_VAL(filename_abs), &error);
  if (filename_abs != nullptr) zend_string_release(filename_abs);
  if (error != nullptr) {
    throw_gerror(error);
    RETURN_THROWS();
  }
  RETURN_BOOL(ok);
}
