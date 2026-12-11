/**
 * Queries the item at position $item_index in $model for the attribute specified by $attribute.
 *
 * Generated but for the index check: GLib reads the item array unguarded, so an index outside
 * the model ends the process instead of raising. See the prelude.
 */
if (!menu_item_index_is_valid(self, item_index)) RETURN_THROWS();
