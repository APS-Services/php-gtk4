/**
 * Opens a display.
 *
 * Only once GTK is initialised: before Gtk::init() GDK ends the process ("gdk_display_open() was
 * called before gtk_init()"). After an init that returned false it may still open a display by name.
 */
if (gtk_is_initialized() == FALSE) {
  zend_throw_error(nullptr, "GdkDisplay::open(): GTK is not initialised - call Gtk4\\Gtk::init() first");
  RETURN_THROWS();
}
