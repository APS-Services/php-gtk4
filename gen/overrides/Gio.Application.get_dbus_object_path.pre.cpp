/**
 * The D-Bus object path the application exports its actions on, or null when it has none.
 *
 * GLib fills it in while registering, and CRITICALs when asked before that. Registration
 * happens on `run()` / `register()`, so "not registered yet" is a state, not an absence.
 */
if (g_application_get_is_registered(self) == FALSE) {
  zend_throw_exception(spl_ce_LogicException,
                       "Gtk4\\GApplication::get_dbus_object_path(): the application is not registered "
                       "yet",
                       0);
  RETURN_THROWS();
}
