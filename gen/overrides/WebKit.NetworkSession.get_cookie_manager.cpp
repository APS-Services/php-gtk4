/**
 * public function get_cookie_manager(): WebKitCookieManager
 * Get the #WebKitCookieManager of $session.
 *
 * The manager keeps $session alive for as long as PHP holds it.
 */
ZEND_METHOD(Gtk4_WebKitNetworkSession, get_cookie_manager) {
  ZEND_PARSE_PARAMETERS_NONE();
  WebKitNetworkSession *self = PHPGTK_SELF(WebKitNetworkSession, WEBKIT_TYPE_NETWORK_SESSION);
  WebKitCookieManager *phpgtk_ret = webkit_network_session_get_cookie_manager(self);
  // A manager does not say which session it belongs to: mark it for set_persistent_storage()
  // (WebKit.CookieManager.set_persistent_storage.cpp reads the key), the only way PHP gets one.
  if (phpgtk_ret != nullptr && webkit_network_session_is_ephemeral(self)) {
    // NOLINTNEXTLINE(performance-no-int-to-ptr) GINT_TO_POINTER() is how GLib tags qdata
    gpointer mark = GINT_TO_POINTER(1);
    g_object_set_qdata(G_OBJECT(phpgtk_ret),
                       g_quark_from_static_string("php-gtk4-ephemeral-session"), mark);
  }
  wrap(phpgtk_ret != nullptr ? G_OBJECT(phpgtk_ret) : nullptr, return_value);
  object_borrow_from_owner(return_value, ZEND_THIS);  // the manager's dispose reads its session
}
