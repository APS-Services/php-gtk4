/**
 * public function vfunc_get_item_links(int $item_index): array
 * Native `get_item_links`: the links GMenu stores for an item, by name, for
 * `parent::vfunc_get_item_links()` from an override in a PHP subclass of `GMenu`.
 * An item with a `section` or `submenu` shows that menu.
 *
 * @return array<string, GMenuModel>
 */
ZEND_METHOD(Gtk4_GMenuModel, vfunc_get_item_links) {
  zend_long item_index;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_LONG(item_index)
  ZEND_PARSE_PARAMETERS_END();
  native_item_table(item_links, ZEND_THIS, item_index, return_value);
}
