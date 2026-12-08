/**
 * public function update_property(GtkAccessibleProperty $property, mixed $value): void
 * Set the accessible $property to $value - a string, bool, int, float or enum case, as the case of
 * {@see GtkAccessibleProperty} documents; null resets it, like {@see reset_property()}.
 *
 * What a screen reader announces: `GtkAccessibleProperty::Label` names an icon-only button or a
 * table row's check box, `Description` adds the sentence after the name. A value of the wrong type
 * is a TypeError naming the type the property takes.
 */
ZEND_METHOD(Gtk4_GtkAccessible, update_property) {
  accessible_update<GtkAccessibleProperty>(
      execute_data, return_value, GTK_TYPE_ACCESSIBLE_PROPERTY, gtk_accessible_property_init_value,
      gtk_accessible_update_property_value, gtk_accessible_reset_property, false);
}
