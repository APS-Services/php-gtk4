/**
 * Get the #WebKitCookieManager of $session.
 *
 * The manager keeps $session alive for as long as PHP holds it.
 */
// A manager does not say which session it belongs to: mark it for set_persistent_storage()
// (WebKit.CookieManager.set_persistent_storage.cpp reads the key), the only way PHP gets one.
if (call_result != nullptr && webkit_network_session_is_ephemeral(self)) {
  // NOLINTNEXTLINE(performance-no-int-to-ptr) GINT_TO_POINTER() is how GLib tags qdata
  gpointer mark = GINT_TO_POINTER(1);
  g_object_set_qdata(G_OBJECT(call_result), g_quark_from_static_string("php-gtk4-ephemeral-session"), mark);
}
