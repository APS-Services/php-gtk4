/**
 * public function remove(int $types, array $website_data, ?GCancellable $cancellable, ?callable $callback): void
 * Asynchronously removes the website data of the given $types for the websites in $website_data.
 *
 * GIR's `GList` is a PHP list of {@see WebKitWebsiteData}, as fetch_finish() answers with. An
 * empty list is a ValueError: WebKit refuses it and would never call $callback. {@see clear()}
 * removes the data of every site.
 *
 * @param list<WebKitWebsiteData> $website_data
 */
ZEND_METHOD(Gtk4_WebKitWebsiteDataManager, remove) {
  zend_long types;
  HashTable *website_data;
  zval *cancellable = nullptr;
  zend_fcall_info fci_callback = empty_fcall_info;
  zend_fcall_info_cache fcc_callback = empty_fcall_info_cache;
  ZEND_PARSE_PARAMETERS_START(4, 4)
  Z_PARAM_LONG(types)
  Z_PARAM_ARRAY_HT(website_data)
  Z_PARAM_OBJECT_OF_CLASS_OR_NULL(cancellable, class_for_gtype(G_TYPE_CANCELLABLE))
  Z_PARAM_FUNC_OR_NULL(fci_callback, fcc_callback)
  ZEND_PARSE_PARAMETERS_END();
  WebKitWebsiteDataManager *self =
      PHPGTK_SELF(WebKitWebsiteDataManager, WEBKIT_TYPE_WEBSITE_DATA_MANAGER);
  if (!phpgtk::check_flags(WEBKIT_TYPE_WEBSITE_DATA_TYPES, types, 1)) RETURN_THROWS();
  if (zend_hash_num_elements(website_data) == 0) {
    zend_argument_value_error(2, "must not be empty");
    RETURN_THROWS();
  }
  GObject *cancellable_o = nullptr;
  if (cancellable != nullptr) {
    cancellable_o = unwrap(cancellable, G_TYPE_CANCELLABLE);
    if (cancellable_o == nullptr) RETURN_THROWS();
  }
  // Transfer none: WebKit reads the list during the call, so it borrows the handles' boxes.
  GList *list = nullptr;
  zval *item = nullptr;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_FOREACH_VAL(website_data, item) {
    ZVAL_DEREF(item);
    gpointer data = unwrap_boxed(item, WEBKIT_TYPE_WEBSITE_DATA);
    if (data == nullptr) {
      g_list_free(list);
      if (EG(exception) != nullptr) zend_clear_exception();
      zend_argument_type_error(2, "must be a list of WebKitWebsiteData, %s found in it",
                               zend_zval_value_name(item));
      RETURN_THROWS();
    }
    list = g_list_prepend(list, data);
  }
  ZEND_HASH_FOREACH_END();
  list = g_list_reverse(list);
  Callback *cb_callback =
      ZEND_FCI_INITIALIZED(fci_callback)
          ? callback_new(&fci_callback.function_name, "WebKitWebsiteDataManager::remove")
          : nullptr;
  webkit_website_data_manager_remove(
      self, static_cast<WebKitWebsiteDataTypes>(types), list,
      cancellable_o != nullptr ? G_CANCELLABLE(cancellable_o) : nullptr,
      cb_callback != nullptr ? cb_remove_callback : nullptr, cb_callback);
  g_list_free(list);
}
