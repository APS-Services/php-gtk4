/**
 * public function update_state(GtkAccessibleState $state, mixed $value): void
 * Set the accessible $state to $value - a bool, a {@see GtkAccessibleTristate} or a
 * {@see GtkAccessibleInvalidState}, as the case of {@see GtkAccessibleState} documents; null resets
 * it to its default ("undefined" where the state has one), like {@see reset_state()}.
 */
ZEND_METHOD(Gtk4_GtkAccessible, update_state) {
  accessible_update<GtkAccessibleState>(execute_data, return_value, GTK_TYPE_ACCESSIBLE_STATE,
                                        state_init_value, gtk_accessible_update_state_value,
                                        gtk_accessible_reset_state, true);
}
