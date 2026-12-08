/**
 * public function __construct(?WebKitNetworkSession $network_session = null)
 * Creates a new #WebKitWebView with the default #WebKitWebContext, on $network_session or, when
 * it is `null`, on the default network session.
 *
 * The session is a construct-only property and WebKitGTK 6.0 has no `webkit_web_view_new_*()`
 * that takes one, so GIR offers nothing to generate this from: a view on an ephemeral session
 * (`WebKitNetworkSession::new_ephemeral()`) stores nothing in the user's profile.
 */
ZEND_METHOD(Gtk4_WebKitWebView, __construct) {
  zval *network_session = nullptr;
  ZEND_PARSE_PARAMETERS_START(0, 1)
  Z_PARAM_OPTIONAL
  Z_PARAM_OBJECT_OF_CLASS_OR_NULL(network_session, class_for_gtype(WEBKIT_TYPE_NETWORK_SESSION))
  ZEND_PARSE_PARAMETERS_END();
  if (!check_display("WebKitWebView::__construct()")) RETURN_THROWS();
  GObject *session = nullptr;
  if (network_session != nullptr) {
    session = unwrap(network_session, WEBKIT_TYPE_NETWORK_SESSION);
    if (session == nullptr) RETURN_THROWS();
  }
  GObject *obj = session != nullptr ? subtype_new(ZEND_THIS, "network-session", session, nullptr)
                                    : subtype_new(ZEND_THIS, nullptr);
  if (obj == nullptr) {
    if (EG(exception) != nullptr) RETURN_THROWS();
    obj = session != nullptr
              ? G_OBJECT(g_object_new(WEBKIT_TYPE_WEB_VIEW, "network-session", session, nullptr))
              : G_OBJECT(webkit_web_view_new());
  }
  if (obj == nullptr) {
    zend_throw_error(nullptr,
                     "%s(): GTK refused to create the object (see the "
                     "CRITICAL above)",
                     ZSTR_VAL(EX(func)->common.function_name));
    RETURN_THROWS();
  }
  attach_new(object_from_zval(ZEND_THIS), obj);
}
