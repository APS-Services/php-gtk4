/**
 * Retrieves the request mode of $manager.
 *
 * GTK reads the mode off the widget the manager was set on: without one it is a
 * `g_return_val_if_fail` that tells PHP nothing and answers with the first enum value.
 */
if (gtk_layout_manager_get_widget(self) == nullptr) {
  zend_throw_exception(spl_ce_LogicException,
                       "Gtk4\\GtkLayoutManager::get_request_mode(): the manager is not set on "
                       "a widget yet",
                       0);
  RETURN_THROWS();
}
