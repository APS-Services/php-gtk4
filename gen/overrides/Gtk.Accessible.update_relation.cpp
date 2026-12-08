/**
 * public function update_relation(GtkAccessibleRelation $relation, mixed $value): void
 * Set the accessible $relation to $value - a GtkAccessible, a list of them, an int or a string, as
 * the case of {@see GtkAccessibleRelation} documents; null resets it, like {@see reset_relation()}.
 * Which one a relation takes is the running GTK's: `ErrorMessage` is one widget on GTK 4.14 and a
 * list from 4.16 on.
 *
 * `GtkAccessibleRelation::LabelledBy` takes the list of widgets whose text names this one (a table
 * row's check box labelled by the row's name cell). GTK keeps weak references: a widget that goes
 * away drops out of the relation.
 */
ZEND_METHOD(Gtk4_GtkAccessible, update_relation) {
  accessible_update<GtkAccessibleRelation>(
      execute_data, return_value, GTK_TYPE_ACCESSIBLE_RELATION, gtk_accessible_relation_init_value,
      gtk_accessible_update_relation_value, gtk_accessible_reset_relation, false);
}
