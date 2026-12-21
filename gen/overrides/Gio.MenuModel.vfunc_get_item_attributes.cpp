/**
 * public function vfunc_get_item_attributes(int $item_index): array
 * Native `get_item_attributes`: the attributes GMenu stores for an item, by name, for
 * `parent::vfunc_get_item_attributes()` from an override in a PHP subclass of `GMenu`.
 * What GTK shows of an item is read from here, so a menu that claims items it does not
 * store (`vfunc_get_n_items()`) answers for them in an override; a value is converted as in
 * `GMenuItem::set_attribute_value()`, and one handed back as the parent answered it keeps its type
 * (an icon, an int64 target).
 *
 * @return array<string, mixed>
 */
ZEND_METHOD(Gtk4_GMenuModel, vfunc_get_item_attributes) {
  zend_long item_index;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_LONG(item_index)
  ZEND_PARSE_PARAMETERS_END();
  native_item_table(item_attributes, ZEND_THIS, item_index, return_value);
}
