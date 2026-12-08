// Prelude for Gtk4\GtkAccessible: what update_property(), update_relation() and update_state()
// share. GIR only has the variadic gtk_accessible_update_*() and the GValue-array
// update_*_value(); a PHP value has to become the GValue GTK's collector reads for the attribute.
#include <cmath>
#include <string>

namespace {

// The value of an attribute as a GValue for gtk_accessible_update_*_value(). `init` is what
// gtk_accessible_*_init_value() says the attribute holds - GTK's own table, so a value type is
// never guessed here. GTK reads a boolean-or-undefined state, a tristate and an enum token with
// g_value_get_int(), so those arrive as G_TYPE_INT from a bool (`int_is_bool`) or a case of the
// enum `init` names; a reference list is the GList* GTK's list value takes over. Everything GTK
// would refuse with a CRITICAL (a NaN, an int beyond `int`, a non-accessible reference) is an
// exception on $value (argument 2) here, before GTK sees it.
bool accessible_value(zval *pv, const char *attribute, const GValue *init, bool int_is_bool,
                      GValue *out) {
  const GType t = G_VALUE_TYPE(init);
  zend_class_entry *accessible_ce = class_for_gtype(GTK_TYPE_ACCESSIBLE);
  const auto refuse = [pv, attribute](const char *expected) {
    zend_argument_type_error(2, "must be of type %s for %s, %s given", expected, attribute,
                             zend_zval_value_name(pv));
    return false;
  };
  const auto reference = [accessible_ce](zval *item) -> GObject * {
    if (Z_TYPE_P(item) != IS_OBJECT || !instanceof_function(Z_OBJCE_P(item), accessible_ce)) {
      return nullptr;
    }
    return unwrap(item, GTK_TYPE_ACCESSIBLE);
  };
  if (G_TYPE_IS_ENUM(t)) {
    zend_class_entry *ce = enum_class_for_type(t);
    if (Z_TYPE_P(pv) != IS_OBJECT || Z_OBJCE_P(pv) != ce) return refuse(ZSTR_VAL(ce->name));
    g_value_init(out, G_TYPE_INT);
    g_value_set_int(out, static_cast<gint>(Z_LVAL_P(zend_enum_fetch_case_value(Z_OBJ_P(pv)))));
    return true;
  }
  switch (t) {
    case G_TYPE_STRING:
      if (Z_TYPE_P(pv) != IS_STRING) return refuse("string");
      if (!check_utf8(Z_STR_P(pv), 2)) return false;
      g_value_init(out, G_TYPE_STRING);
      g_value_set_string(out, Z_STRVAL_P(pv));
      return true;
    case G_TYPE_BOOLEAN:
      if (Z_TYPE_P(pv) != IS_TRUE && Z_TYPE_P(pv) != IS_FALSE) return refuse("bool");
      g_value_init(out, G_TYPE_BOOLEAN);
      g_value_set_boolean(out, static_cast<gboolean>(Z_TYPE_P(pv) == IS_TRUE));
      return true;
    case G_TYPE_INT:
      g_value_init(out, G_TYPE_INT);
      if (int_is_bool) {
        if (Z_TYPE_P(pv) != IS_TRUE && Z_TYPE_P(pv) != IS_FALSE) return refuse("bool");
        g_value_set_int(out, Z_TYPE_P(pv) == IS_TRUE ? 1 : 0);
        return true;
      }
      if (Z_TYPE_P(pv) != IS_LONG) return refuse("int");
      if (!check_range<gint>(Z_LVAL_P(pv), 2)) return false;
      g_value_set_int(out, static_cast<gint>(Z_LVAL_P(pv)));
      return true;
    case G_TYPE_DOUBLE: {
      if (Z_TYPE_P(pv) != IS_DOUBLE && Z_TYPE_P(pv) != IS_LONG) return refuse("float");
      const double d = zval_get_double(pv);
      if (!std::isfinite(d)) {
        zend_argument_value_error(2, "must be a finite number for %s", attribute);
        return false;
      }
      g_value_init(out, G_TYPE_DOUBLE);
      g_value_set_double(out, d);
      return true;
    }
    case G_TYPE_POINTER: {  // a reference list
      if (Z_TYPE_P(pv) != IS_ARRAY) return refuse("list<GtkAccessible>");
      GList *refs = nullptr;
      zval *item;
      // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
      ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(pv), item) {
        ZVAL_DEREF(item);
        GObject *o = reference(item);
        if (o == nullptr) {
          g_list_free(refs);
          if (EG(exception) == nullptr) refuse("list<GtkAccessible>");
          return false;
        }
        refs = g_list_prepend(refs, o);
      }
      ZEND_HASH_FOREACH_END();
      g_value_init(out, G_TYPE_POINTER);
      g_value_set_pointer(out, g_list_reverse(refs));
      return true;
    }
    default:  // GTK_TYPE_ACCESSIBLE: a single reference
      if (t != GTK_TYPE_ACCESSIBLE) {
        zend_throw_error(nullptr, "%s: GTK declares a value of type %s, which php-gtk4 cannot build",
                         attribute, g_type_name(t));
        return false;
      }
      GObject *o = reference(pv);
      if (o == nullptr) {
        if (EG(exception) == nullptr) refuse("GtkAccessible");
        return false;
      }
      g_value_init(out, GTK_TYPE_ACCESSIBLE);
      g_value_set_object(out, o);
      return true;
  }
}

// gtk_accessible_state_init_value() for every state: GTK 4.14's own stops at SELECTED (its
// g_return_if_fail() predates VISITED) and leaves the GValue empty after a CRITICAL. VISITED is a
// boolean-or-undefined state like SELECTED.
void state_init_value(GtkAccessibleState state, GValue *value) {
  if (state == GTK_ACCESSIBLE_STATE_VISITED) {
    g_value_init(value, G_TYPE_INT);
    return;
  }
  gtk_accessible_state_init_value(state, value);
}

template <typename Attr>
// The body of update_property/relation/state(): null resets the attribute, anything else is
// converted (accessible_value()) and handed to GTK as a one-element update.
void accessible_update(zend_execute_data *execute_data, zval *return_value, GType enum_type,
                       void (*init)(Attr, GValue *),
                       void (*update)(GtkAccessible *, int, Attr[], const GValue[]),
                       void (*reset)(GtkAccessible *, Attr), bool int_is_bool) {
  zval *attr;
  zval *value;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_OBJECT_OF_CLASS(attr, enum_class_for_type(enum_type))
  Z_PARAM_ZVAL(value)
  ZEND_PARSE_PARAMETERS_END();
  GtkAccessible *self = PHPGTK_SELF(GtkAccessible, GTK_TYPE_ACCESSIBLE);
  gint v = 0;
  if (!enum_from_php(attr, enum_type, &v)) RETURN_THROWS();
  std::array<Attr, 1> attrs = {static_cast<Attr>(v)};
  if (Z_TYPE_P(value) == IS_NULL) {
    reset(self, attrs[0]);
    return;
  }
  GValue declared = G_VALUE_INIT;
  init(attrs[0], &declared);
  std::string name = std::string(ZSTR_VAL(Z_OBJCE_P(attr)->name)) + "::" +
                     ZSTR_VAL(Z_STR_P(zend_enum_fetch_case_name(Z_OBJ_P(attr))));
  std::array<GValue, 1> values = {G_VALUE_INIT};
  const bool ok = accessible_value(value, name.c_str(), &declared, int_is_bool, values.data());
  g_value_unset(&declared);
  if (!ok) RETURN_THROWS();
  // Without a context (GTK_A11Y=none, a widget in destruction) GTK returns before it takes the
  // reference list over, so the list is ours to free; the value is dropped either way.
  GtkATContext *context = gtk_accessible_get_at_context(self);
  if (context != nullptr) {
    g_object_unref(context);
    update(self, 1, attrs.data(), values.data());
  } else if (G_VALUE_TYPE(values.data()) == G_TYPE_POINTER) {
    g_list_free(static_cast<GList *>(g_value_get_pointer(values.data())));
  }
  g_value_unset(values.data());
}

}  // namespace
