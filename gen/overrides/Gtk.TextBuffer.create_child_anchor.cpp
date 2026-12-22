/**
 * public function create_child_anchor(GtkTextIter $iter): GtkTextChildAnchor
 * Creates and inserts a child anchor.
 *
 * It is in no buffer when a handler of `insert-child-anchor` stopped the signal.
 */
ZEND_METHOD(Gtk4_GtkTextBuffer, create_child_anchor) {
  zval *iter;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS(iter, boxed_class_for_type(GTK_TYPE_TEXT_ITER)->ce)
  ZEND_PARSE_PARAMETERS_END();
  GtkTextBuffer *self = PHPGTK_SELF(GtkTextBuffer, GTK_TYPE_TEXT_BUFFER);
  gpointer iter_b = unwrap_boxed(iter, GTK_TYPE_TEXT_ITER);
  if (iter_b == nullptr) RETURN_THROWS();
  if (!phpgtk::check_text_iter(iter_b, self, "this GtkTextBuffer", 1)) RETURN_THROWS();
  // not gtk_text_buffer_create_child_anchor(): only the buffer keeps the anchor that one answers,
  // so it is freed memory when a handler stopped the insertion
  GtkTextChildAnchor *anchor = gtk_text_child_anchor_new();
  gtk_text_buffer_insert_child_anchor(self, static_cast<GtkTextIter *>(iter_b), anchor);
  wrap(G_OBJECT(anchor), return_value);
  g_object_unref(anchor);
}
