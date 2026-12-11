/**
 * Queries the item at position $item_index in $model for the attribute specified by $attribute.
 *
 * Generated but for the index check: GLib reads the item array unguarded, so an index outside the
 * items the answering implementation stores ends the process instead of raising. See the prelude.
 */
if (!menu_item_index_is_valid(self, item_index, &GMenuModelClass::get_item_attribute_value))
  RETURN_THROWS();
