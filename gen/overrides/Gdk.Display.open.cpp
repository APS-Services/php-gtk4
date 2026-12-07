/**
 * public static function open(?string $display_name = null): ?GdkDisplay
 * Opens a display.
 *
 * Only once GTK is initialised: before Gtk::init() GDK ends the process ("gdk_display_open() was
 * called before gtk_init()"). After an init that returned false it may still open a display by name.
 */
ZEND_METHOD(Gtk4_GdkDisplay, open) {
  zend_string *display_name = nullptr;
  ZEND_PARSE_PARAMETERS_START(0, 1)
  Z_PARAM_OPTIONAL
  Z_PARAM_STR_OR_NULL(display_name)
  ZEND_PARSE_PARAMETERS_END();
  if (gtk_is_initialized() == FALSE) {
    zend_throw_error(nullptr, "GdkDisplay::open(): GTK is not initialised - call Gtk4\\Gtk::init() first");
    RETURN_THROWS();
  }
  if (display_name != nullptr && !phpgtk::check_utf8(display_name, 1)) RETURN_THROWS();
  GdkDisplay *phpgtk_ret =
      gdk_display_open(display_name != nullptr ? ZSTR_VAL(display_name) : nullptr);
  wrap(phpgtk_ret != nullptr ? G_OBJECT(phpgtk_ret) : nullptr, return_value);
}
