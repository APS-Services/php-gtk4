/**
 * The rectangle the popover points at, or null when it points at its parent as a whole.
 *
 * GTK falls back to the bounds of the popover's parent widget when no rectangle was set, so
 * without a parent it computes the bounds of NULL and CRITICALs before answering. A popover
 * with no parent has nothing to point at, which is the same precondition `popup()` already
 * refuses.
 */
if (gtk_widget_get_parent(GTK_WIDGET(self)) == nullptr) {
  zend_throw_exception(spl_ce_LogicException,
                       "Gtk4\\GtkPopover::get_pointing_to(): the popover has no parent widget "
                       "to point at yet",
                       0);
  RETURN_THROWS();
}
