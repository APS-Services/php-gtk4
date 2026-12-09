#include "gerror.h"

#include <string>

namespace phpgtk {

zend_class_entry *ce_GError = nullptr;

// Exception object from a GError: message, GLib code, domain (dynamic-free: declared property).
void gerror_to_php(const GError *error, zval *rv) {
  object_init_ex(rv, ce_GError);
  zend_update_property_string(zend_ce_exception, Z_OBJ_P(rv), ZEND_STRL("message"),
                              error->message != nullptr ? error->message : "");
  zend_update_property_long(zend_ce_exception, Z_OBJ_P(rv), ZEND_STRL("code"), error->code);
  zend_update_property_string(ce_GError, Z_OBJ_P(rv), ZEND_STRL("domain"),
                              g_quark_to_string(error->domain));
}

// Gtk4\GError -> new GError (message, code, domain; see gerror.h for the domain fallback).
GError *gerror_from_php(zval *exception, uint32_t arg) {
  zend_object *obj = Z_OBJ_P(exception);
  zval rv;
  zval *message = zend_read_property(zend_ce_exception, obj, ZEND_STRL("message"), true, &rv);
  zend_string *msg = zval_get_string(message);
  zval rv2;
  zval *code = zend_read_property(zend_ce_exception, obj, ZEND_STRL("code"), true, &rv2);
  const zend_long code_l = zval_get_long(code);
  zval rv3;
  zval *domain = zend_read_property(ce_GError, obj, ZEND_STRL("domain"), true, &rv3);
  zend_string *dom = zval_get_string(domain);
  if (!check_utf8(msg, arg) || !check_utf8(dom, arg) || !check_range<gint>(code_l, arg)) {
    zend_string_release(msg);
    zend_string_release(dom);
    return nullptr;
  }
  const GQuark quark =
      g_quark_from_string(ZSTR_LEN(dom) > 0 ? ZSTR_VAL(dom) : "php-gtk4-error-quark");
  GError *error = g_error_new_literal(quark, static_cast<gint>(code_l), ZSTR_VAL(msg));
  zend_string_release(msg);
  zend_string_release(dom);
  return error;
}

namespace {
// The method PHP is in, as "Class::method" (or "method" for a function), for an Error's text.
std::string current_method() {
  const zend_execute_data *ex = EG(current_execute_data);
  if (ex == nullptr || ex->func == nullptr || ex->func->common.function_name == nullptr) return "";
  std::string name;
  if (ex->func->common.scope != nullptr) {
    name.append(ZSTR_VAL(ex->func->common.scope->name)).append("::");
  }
  return name.append(ZSTR_VAL(ex->func->common.function_name));
}
}  // namespace

// NULL without a GError from a constructor or factory (php_gtk4.h).
void throw_refused(const char *what) {
  zend_throw_error(nullptr,
                   "%s(): GTK refused to create the %s (GTK's own diagnostic, if it gave one, "
                   "says why)",
                   current_method().c_str(), what);
}

// Throw a GError as Gtk4\GError and free it. A NULL result *without* a GError is a failed
// GTK precondition (g_return_val_if_fail): an Error here instead of dereferencing nothing.
void throw_gerror(GError *error) {
  if (error == nullptr) {
    zend_throw_error(nullptr,
                     "%s(): GTK returned no result and no error (GTK's own diagnostic, if it gave "
                     "one, says why)",
                     current_method().c_str());
    return;
  }
  zval ex;
  gerror_to_php(error, &ex);
  g_error_free(error);
  zend_throw_exception_object(&ex);
}

}  // namespace phpgtk
