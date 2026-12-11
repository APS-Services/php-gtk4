/**
 * public function set_persistent_storage(string $filename, WebKitCookiePersistentStorage $storage): void
 * Set non-session cookies.
 *
 * A LogicException on the manager of an ephemeral session, which keeps its cookies in memory
 * and has no persistent storage to set.
 *
 * Security: the file keeps the cookies unencrypted, login sessions included; put it where
 * only the user can read it. See "Loading untrusted content in a web view" in php-gtk4's
 * SECURITY.md.
 */
ZEND_METHOD(Gtk4_WebKitCookieManager, set_persistent_storage) {
  zend_string *filename;
  zval *storage;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_STR(filename)
  Z_PARAM_OBJECT_OF_CLASS(storage, enum_class_for_type(WEBKIT_TYPE_COOKIE_PERSISTENT_STORAGE))
  ZEND_PARSE_PARAMETERS_END();
  WebKitCookieManager *self = PHPGTK_SELF(WebKitCookieManager, WEBKIT_TYPE_COOKIE_MANAGER);
  // marked by WebKit.NetworkSession.get_cookie_manager.post.cpp, the only way PHP gets a manager
  if (g_object_get_qdata(G_OBJECT(self), g_quark_from_static_string("php-gtk4-ephemeral-session")) !=
      nullptr) {
    zend_throw_exception_ex(spl_ce_LogicException, 0,
                            "%s(): the cookie manager of an ephemeral session has no persistent storage",
                            ZSTR_VAL(EX(func)->common.function_name));
    RETURN_THROWS();
  }
  if (!phpgtk::check_utf8(filename, 1)) RETURN_THROWS();
  gint storage_v = 0;
  if (!enum_from_php(storage, WEBKIT_TYPE_COOKIE_PERSISTENT_STORAGE, &storage_v)) RETURN_THROWS();
  webkit_cookie_manager_set_persistent_storage(
      self, ZSTR_VAL(filename), static_cast<WebKitCookiePersistentStorage>(storage_v));
}
