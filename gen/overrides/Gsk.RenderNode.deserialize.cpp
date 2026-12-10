/**
 * public static function deserialize(string $bytes): GskRenderNode
 * The node tree serialize() wrote, read back; text that is not one is a ValueError.
 *
 * GIR takes an error callback next to the bytes; the first error it reports (line, column,
 * message) is what the ValueError says, so nothing has to be wired up to find out why a
 * `.node` file did not load.
 *
 * Text that nests blocks (`{`, `(`, `[`) more than 256 deep is a ValueError before GSK reads it:
 * its parser recurses once per level and deep enough nesting ran it off the C stack. So is text
 * ending in an incomplete UTF-8 character, which the parser read past the end over. A texture or
 * font the text names by any URL but `data:` is read by GSK itself, with no such check.
 */
ZEND_METHOD(Gtk4_GskRenderNode, deserialize) {
  zend_string *text;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_STR(text)
  ZEND_PARSE_PARAMETERS_END();
  GBytes *bytes = css_bytes(text, 1);
  if (bytes == nullptr) RETURN_THROWS();
  std::string first;
  GskRenderNode *node = gsk_render_node_deserialize(bytes, parse_error, &first);
  g_bytes_unref(bytes);
  // GSK's parser is lenient - it reports what it could not read and answers with the rest -
  // but a node file that provoked an error is not the file that was written, so it is refused.
  if (node == nullptr || !first.empty()) {
    if (node != nullptr) gsk_render_node_unref(node);
    zend_argument_value_error(1, "is not a serialized render node (%s)",
                              first.empty() ? "empty" : first.c_str());
    RETURN_THROWS();
  }
  wrap_fundamental(GSK_TYPE_RENDER_NODE, node, return_value);
  gsk_render_node_unref(node);
}
