/**
 * Take the keyboard focus without selecting the text, or false when the widget cannot.
 *
 * Focus belongs to a toplevel: GTK hands it to the widget's root, and a widget that is not in a
 * window yet has none - `gtk_root_set_focus(NULL)` CRITICALs and the call answers false anyway.
 * `grab_focus()` itself checks first and simply returns false, so this matches it.
 */
if (gtk_widget_get_root(GTK_WIDGET(self)) == nullptr) RETURN_FALSE;
