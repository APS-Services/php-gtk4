/**
 * Marks $row as changed, causing any state that depends on this to be updated.
 *
 * Refused while a callback of its box runs (sort, filter, header, create, foreach): GTK sorts and
 * filters it again and updates its header at once, which called that callback again until the
 * stack ran out.
 */
GtkWidget *box = gtk_widget_get_parent(GTK_WIDGET(self));
if (box != nullptr && !callback_allows_change(G_OBJECT(box))) RETURN_THROWS();
