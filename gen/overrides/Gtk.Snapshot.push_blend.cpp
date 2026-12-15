/**
 * public function push_blend(GskBlendMode $blend_mode): void
 * Blends together two images with the given blend mode: what is drawn until the first pop() is the
 * bottom image, what is drawn until the second pop() the top one.
 *
 * The bottom image starts with an empty container node: GTK aborts on a blend whose two images are
 * both empty, and whoever closes it - PHP, GTK after a vfunc_snapshot() threw, to_node() or the
 * snapshot's own disposal - cannot tell beforehand.
 */
ZEND_METHOD(Gtk4_GtkSnapshot, push_blend) {
  zval *blend_mode;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS(blend_mode, enum_class_for_type(GSK_TYPE_BLEND_MODE))
  ZEND_PARSE_PARAMETERS_END();
  GtkSnapshot *self = PHPGTK_SELF(GtkSnapshot, GTK_TYPE_SNAPSHOT);
  gint blend_mode_v = 0;
  if (!enum_from_php(blend_mode, GSK_TYPE_BLEND_MODE, &blend_mode_v)) RETURN_THROWS();
  if (!snapshot_step(self, "push_blend")) RETURN_THROWS();
  gtk_snapshot_push_blend(self, static_cast<GskBlendMode>(blend_mode_v));
  // shortcut: the empty node's 0x0 bounds at the origin join the bottom image's bounds; nothing is
  // drawn there. Drop it once GTK (4.14 and 4.18 both assert) handles a blend of two empty images.
  GskRenderNode *empty = gsk_container_node_new(nullptr, 0);
  gtk_snapshot_append_node(self, empty);
  gsk_render_node_unref(empty);
}
