#include "variant.h"

#include "marshal.h"

#include <string>
#include <vector>

namespace phpgtk {

// GVariant -> PHP value (see variant.h for the mapping); never fails.
void variant_to_php(GVariant *v, zval *rv) {
  if (v == nullptr) {
    ZVAL_NULL(rv);
    return;
  }
  switch (g_variant_classify(v)) {
    case G_VARIANT_CLASS_BOOLEAN:
      ZVAL_BOOL(rv, g_variant_get_boolean(v));
      return;
    case G_VARIANT_CLASS_BYTE:
      ZVAL_LONG(rv, g_variant_get_byte(v));
      return;
    case G_VARIANT_CLASS_INT16:
      ZVAL_LONG(rv, g_variant_get_int16(v));
      return;
    case G_VARIANT_CLASS_UINT16:
      ZVAL_LONG(rv, g_variant_get_uint16(v));
      return;
    case G_VARIANT_CLASS_INT32:
      ZVAL_LONG(rv, g_variant_get_int32(v));
      return;
    case G_VARIANT_CLASS_UINT32:
      ZVAL_LONG(rv, g_variant_get_uint32(v));
      return;
    case G_VARIANT_CLASS_INT64:
      ZVAL_LONG(rv, g_variant_get_int64(v));
      return;
    case G_VARIANT_CLASS_UINT64: {
      // above PHP_INT_MAX a float, as PHP itself (and json_decode()) turns an int that overflows:
      // D-Bus services use UINT64_MAX for "unlimited" (systemd's MemoryMax), and a throw would
      // lose the whole reply around it - a `t` value is `mixed` on the PHP side, never an `int`
      const guint64 u = g_variant_get_uint64(v);
      if (u <= static_cast<guint64>(ZEND_LONG_MAX)) {
        ZVAL_LONG(rv, static_cast<zend_long>(u));
      } else {
        ZVAL_DOUBLE(rv, static_cast<double>(u));
      }
      return;
    }
    case G_VARIANT_CLASS_HANDLE:
      ZVAL_LONG(rv, g_variant_get_handle(v));
      return;
    case G_VARIANT_CLASS_DOUBLE:
      ZVAL_DOUBLE(rv, g_variant_get_double(v));
      return;
    case G_VARIANT_CLASS_STRING:
    case G_VARIANT_CLASS_OBJECT_PATH:
    case G_VARIANT_CLASS_SIGNATURE:
      ZVAL_STRING(rv, g_variant_get_string(v, nullptr));
      return;
    case G_VARIANT_CLASS_VARIANT: {
      GVariant *inner = g_variant_get_variant(v);
      variant_to_php(inner, rv);
      g_variant_unref(inner);
      return;
    }
    case G_VARIANT_CLASS_MAYBE: {
      GVariant *inner = g_variant_get_maybe(v);
      if (inner == nullptr) {
        ZVAL_NULL(rv);
      } else {
        variant_to_php(inner, rv);
        g_variant_unref(inner);
      }
      return;
    }
    case G_VARIANT_CLASS_ARRAY: {
      const GVariantType *elem = g_variant_type_element(g_variant_get_type(v));
      array_init(rv);
      GVariantIter iter;
      g_variant_iter_init(&iter, v);
      GVariant *child;
      if (g_variant_type_is_dict_entry(elem)) {
        while ((child = g_variant_iter_next_value(&iter)) != nullptr) {
          GVariant *key = g_variant_get_child_value(child, 0);
          GVariant *val = g_variant_get_child_value(child, 1);
          zval zv;
          variant_to_php(val, &zv);
          const GVariantClass key_class = g_variant_classify(key);
          if (key_class == G_VARIANT_CLASS_STRING || key_class == G_VARIANT_CLASS_OBJECT_PATH ||
              key_class == G_VARIANT_CLASS_SIGNATURE) {
            // PHP's own key rule: "1" is the int key 1, as in ['1' => ...], or $a['1'] misses it.
            gsize len = 0;
            const char *str = g_variant_get_string(key, &len);
            zend_symtable_str_update(Z_ARRVAL_P(rv), str, len, &zv);
          } else if (key_class == G_VARIANT_CLASS_UINT64 &&
                     g_variant_get_uint64(key) > static_cast<guint64>(ZEND_LONG_MAX)) {
            // no int key holds it, and a float key would truncate: its digits, as PHP keeps a
            // numeric string beyond PHP_INT_MAX
            gchar *digits = g_strdup_printf("%" G_GUINT64_FORMAT, g_variant_get_uint64(key));
            zend_symtable_str_update(Z_ARRVAL_P(rv), digits, strlen(digits), &zv);
            g_free(digits);
          } else {
            zval zk;
            variant_to_php(key, &zk);
            zend_hash_index_update(Z_ARRVAL_P(rv), zval_get_long(&zk), &zv);
            zval_ptr_dtor(&zk);
          }
          g_variant_unref(key);
          g_variant_unref(val);
          g_variant_unref(child);
        }
      } else {
        while ((child = g_variant_iter_next_value(&iter)) != nullptr) {
          zval zv;
          variant_to_php(child, &zv);
          zend_hash_next_index_insert(Z_ARRVAL_P(rv), &zv);
          g_variant_unref(child);
        }
      }
      return;
    }
    case G_VARIANT_CLASS_TUPLE:
    case G_VARIANT_CLASS_DICT_ENTRY: {
      array_init(rv);
      const gsize n = g_variant_n_children(v);
      for (gsize i = 0; i < n; i++) {
        GVariant *child = g_variant_get_child_value(v, i);
        zval zv;
        variant_to_php(child, &zv);
        zend_hash_next_index_insert(Z_ARRVAL_P(rv), &zv);
        g_variant_unref(child);
      }
      return;
    }
  }
  ZVAL_NULL(rv);
}

namespace {

// True for a list (0..n-1 keys) whose values are all strings -> inferred as "as".
bool array_is_string_list(HashTable *ht) {
  if (!zend_array_is_list(ht)) return false;
  zval *item;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_FOREACH_VAL(ht, item) {
    ZVAL_DEREF(item);
    if (Z_TYPE_P(item) != IS_STRING) return false;
  }
  ZEND_HASH_FOREACH_END();
  return true;
}

// Levels of *nesting in the PHP value* - resolving a type for the same value (inference, the
// v/m wrappers) is not one. Deeper than any GVariant can be (its own type strings stop at 64)
// and shallow enough that the C stack is never the thing that gives way first.
constexpr int max_depth = 64;

// Marks an array as "being converted" for as long as it is on the stack, so a value that
// contains itself is rejected instead of recursed into. Zend's own array-walking code
// (var_dump, json_encode) does the same with these macros.
class RecursionGuard {
 public:
  explicit RecursionGuard(HashTable *table) : ht(table) { GC_TRY_PROTECT_RECURSION(ht); }
  ~RecursionGuard() { GC_TRY_UNPROTECT_RECURSION(ht); }
  RecursionGuard(const RecursionGuard &) = delete;
  RecursionGuard &operator=(const RecursionGuard &) = delete;
  RecursionGuard(RecursionGuard &&) = delete;
  RecursionGuard &operator=(RecursionGuard &&) = delete;

 private:
  HashTable *ht = nullptr;
};

// A Gtk4\GVariant handle where a value is expected: accepted under its own type (or under
// inference), wrapped under `v`, a TypeError under any other. Like every other arm this returns
// a floating reference the caller sinks - a fresh instance over the handle's serialised bytes,
// which it shares - so the handle keeps the one reference it owns.
GVariant *from_handle(GVariant *given, const GVariantType *type) {
  if (type != nullptr && !g_variant_is_of_type(given, type)) {
    if (g_variant_type_is_variant(type)) return g_variant_new_variant(given);
    gchar *ts = g_variant_type_dup_string(type);
    zend_type_error("cannot convert a GVariant of type %s to GVariant type %s",
                    g_variant_get_type_string(given), ts);
    g_free(ts);
    return nullptr;
  }
  GBytes *bytes = g_variant_get_data_as_bytes(given);
  GVariant *copy = g_variant_new_from_bytes(g_variant_get_type(given), bytes, TRUE);
  g_bytes_unref(bytes);
  return copy;
}

// Throw the TypeError for a value that does not fit `type` and return nullptr.
GVariant *fail(zval *value, const GVariantType *type) {
  gchar *ts = type != nullptr ? g_variant_type_dup_string(type) : g_strdup("(inferred)");
  zend_type_error("cannot convert %s to GVariant type %s", zend_zval_value_name(value), ts);
  g_free(ts);
  return nullptr;
}
}  // namespace

// PHP value -> GVariant of `type` (inferred when nullptr or `*`), `depth` levels into the value.
static GVariant *php_to_variant_at(zval *value, const GVariantType *type, int depth) {
  ZVAL_DEREF(value);
  // A GVariant cannot be deeper than this either (GVariant's own limit is 64 for a type
  // string), and without the cap a deeply nested array recursed until the C stack ran out:
  // 20 000 levels was a SIGSEGV, not an exception.
  if (depth > max_depth) {
    zend_value_error("array is nested too deeply for a GVariant (limit %d)", max_depth);
    return nullptr;
  }
  if (GVariant *given = variant_of_handle(value); given != nullptr) return from_handle(given, type);
  // `*` is any type: what inference picks (GtkActionable's `action-target` property declares it)
  if (type != nullptr && g_variant_type_equal(type, G_VARIANT_TYPE_ANY)) type = nullptr;
  if (type == nullptr) {
    // Inference
    switch (Z_TYPE_P(value)) {
      case IS_TRUE:
        return g_variant_new_boolean(TRUE);
      case IS_FALSE:
        return g_variant_new_boolean(FALSE);
      case IS_LONG:
        return (Z_LVAL_P(value) >= G_MININT32 && Z_LVAL_P(value) <= G_MAXINT32)
                   ? g_variant_new_int32(static_cast<gint32>(Z_LVAL_P(value)))
                   : g_variant_new_int64(Z_LVAL_P(value));
      case IS_DOUBLE:
        return g_variant_new_double(Z_DVAL_P(value));
      case IS_STRING:
        if (!check_utf8(Z_STR_P(value), 0)) return nullptr;
        return g_variant_new_string(Z_STRVAL_P(value));
      case IS_NULL:
        return g_variant_new_maybe(G_VARIANT_TYPE_VARIANT, nullptr);
      case IS_ARRAY: {
        HashTable *ht = Z_ARRVAL_P(value);
        if (GC_IS_RECURSIVE(ht)) {
          zend_value_error("array contains itself and cannot be converted to a GVariant");
          return nullptr;
        }
        if (array_is_string_list(ht))
          return php_to_variant_at(value, G_VARIANT_TYPE_STRING_ARRAY, depth);
        if (zend_array_is_list(ht)) return php_to_variant_at(value, G_VARIANT_TYPE("av"), depth);
        return php_to_variant_at(value, G_VARIANT_TYPE_VARDICT, depth);
      }
      default:
        return fail(value, nullptr);
    }
  }

  if (g_variant_type_is_variant(type)) {
    GVariant *inner = php_to_variant_at(value, nullptr, depth);
    return inner != nullptr ? g_variant_new_variant(inner) : nullptr;
  }
  if (g_variant_type_is_maybe(type)) {
    if (Z_TYPE_P(value) == IS_NULL)
      return g_variant_new_maybe(g_variant_type_element(type), nullptr);
    GVariant *inner = php_to_variant_at(value, g_variant_type_element(type), depth);
    return inner != nullptr ? g_variant_new_maybe(nullptr, inner) : nullptr;
  }
  if (g_variant_type_is_basic(type)) {
    if (Z_TYPE_P(value) == IS_ARRAY || Z_TYPE_P(value) == IS_OBJECT) return fail(value, type);
    const gchar c = g_variant_type_peek_string(type)[0];
    // Scalars convert exactly like a typed parameter - strict_types honoured where the value was
    // written, weak coercion otherwise - and then have to fit the C width (check_range): -1 for
    // a `u` used to reach GLib as 4294967295, 'abc' for an `i` as 0, silently.
    zend_long l = 0;
    const auto integer = [&](auto width) -> bool {
      using T = decltype(width);
      if (Z_TYPE_P(value) == IS_LONG) {
        l = Z_LVAL_P(value);
      } else if (caller_is_strict() || !parse_long_weak(value, &l)) {
        fail(value, type);
        return false;
      }
      return check_range<T>(l, 0);
    };
    switch (c) {
      case 'b': {
        bool b = false;
        if (Z_TYPE_P(value) == IS_TRUE || Z_TYPE_P(value) == IS_FALSE) {
          b = Z_TYPE_P(value) == IS_TRUE;
        } else if (caller_is_strict() || !parse_bool_weak(value, &b)) {
          return fail(value, type);
        }
        return g_variant_new_boolean(b ? TRUE : FALSE);
      }
      case 'y':
        return integer(guint8{}) ? g_variant_new_byte(static_cast<guint8>(l)) : nullptr;
      case 'n':
        return integer(gint16{}) ? g_variant_new_int16(static_cast<gint16>(l)) : nullptr;
      case 'q':
        return integer(guint16{}) ? g_variant_new_uint16(static_cast<guint16>(l)) : nullptr;
      case 'i':
        return integer(gint32{}) ? g_variant_new_int32(static_cast<gint32>(l)) : nullptr;
      case 'u':
        return integer(guint32{}) ? g_variant_new_uint32(static_cast<guint32>(l)) : nullptr;
      case 'x':
        return integer(gint64{}) ? g_variant_new_int64(l) : nullptr;
      case 't':
        return integer(guint64{}) ? g_variant_new_uint64(static_cast<guint64>(l)) : nullptr;
      case 'h':
        return integer(gint32{}) ? g_variant_new_handle(static_cast<gint32>(l)) : nullptr;
      case 'd': {
        double d = 0;
        if (Z_TYPE_P(value) == IS_DOUBLE) {
          d = Z_DVAL_P(value);
        } else if (Z_TYPE_P(value) == IS_LONG) {  // widening: allowed under strict_types too
          d = static_cast<double>(Z_LVAL_P(value));
        } else if (caller_is_strict() || !parse_double_weak(value, &d)) {
          return fail(value, type);
        }
        return g_variant_new_double(d);
      }
      case 's':
      case 'o':
      case 'g': {
        if (Z_TYPE_P(value) != IS_STRING && (caller_is_strict() || !weak_to_string_ok(value))) {
          return fail(value, type);
        }
        zend_string *s = zval_get_string(value);
        if (!check_utf8(s, 0)) {
          zend_string_release(s);
          return nullptr;
        }
        GVariant *v = nullptr;
        if (c == 's') {
          v = g_variant_new_string(ZSTR_VAL(s));
        } else if (c == 'o' && g_variant_is_object_path(ZSTR_VAL(s))) {
          v = g_variant_new_object_path(ZSTR_VAL(s));
        } else if (c == 'g' && g_variant_is_signature(ZSTR_VAL(s))) {
          v = g_variant_new_signature(ZSTR_VAL(s));
        }
        zend_string_release(s);
        return v != nullptr ? v : fail(value, type);
      }
      default:
        return fail(value, type);
    }
  }
  // A byte array from a PHP string: `ay` is how D-Bus carries binary data (an icon pixmap, a
  // file's contents), and a PHP string is bytes already. A list of ints still converts too.
  if (Z_TYPE_P(value) == IS_STRING && g_variant_type_equal(type, G_VARIANT_TYPE_BYTESTRING)) {
    return g_variant_new_fixed_array(G_VARIANT_TYPE_BYTE, Z_STRVAL_P(value), Z_STRLEN_P(value), 1);
  }
  if (Z_TYPE_P(value) != IS_ARRAY) return fail(value, type);
  HashTable *ht = Z_ARRVAL_P(value);
  // `$a = [1]; $a[] = &$a;` used to recurse until the stack was gone.
  if (GC_IS_RECURSIVE(ht)) {
    zend_value_error("array contains itself and cannot be converted to a GVariant");
    return nullptr;
  }
  const RecursionGuard guard(ht);

  if (g_variant_type_is_array(type)) {
    const GVariantType *elem = g_variant_type_element(type);
    GVariantBuilder builder;
    g_variant_builder_init(&builder, type);
    if (g_variant_type_is_dict_entry(elem)) {
      const GVariantType *kt = g_variant_type_key(elem);
      const GVariantType *vt = g_variant_type_value(elem);
      zend_string *key;
      zend_ulong idx;
      zval *item;
      // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
      ZEND_HASH_FOREACH_KEY_VAL(ht, idx, key, item) {
        zval zk;
        if (key != nullptr)
          ZVAL_STR_COPY(&zk, key);
        else if (g_variant_type_equal(kt, G_VARIANT_TYPE_STRING))
          // PHP made "1" an int key; no object path or signature is a number, so o/g refuse it
          ZVAL_STR(&zk, zend_long_to_str(static_cast<zend_long>(idx)));
        else
          ZVAL_LONG(&zk, static_cast<zend_long>(idx));
        GVariant *vk = php_to_variant_at(&zk, kt, depth + 1);
        zval_ptr_dtor(&zk);
        GVariant *vv = vk != nullptr ? php_to_variant_at(item, vt, depth + 1) : nullptr;
        if (vk == nullptr || vv == nullptr) {
          if (vk != nullptr) g_variant_unref(g_variant_ref_sink(vk));
          g_variant_builder_clear(&builder);
          return nullptr;
        }
        g_variant_builder_add_value(&builder, g_variant_new_dict_entry(vk, vv));
      }
      ZEND_HASH_FOREACH_END();
    } else {
      zval *item;
      // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
      ZEND_HASH_FOREACH_VAL(ht, item) {
        GVariant *vv = php_to_variant_at(item, elem, depth + 1);
        if (vv == nullptr) {
          g_variant_builder_clear(&builder);
          return nullptr;
        }
        g_variant_builder_add_value(&builder, vv);
      }
      ZEND_HASH_FOREACH_END();
    }
    return g_variant_builder_end(&builder);
  }
  if (g_variant_type_is_tuple(type)) {
    GVariantBuilder builder;
    g_variant_builder_init(&builder, type);
    const GVariantType *elem = g_variant_type_first(type);
    zval *item;
    // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
    ZEND_HASH_FOREACH_VAL(ht, item) {
      if (elem == nullptr) {
        g_variant_builder_clear(&builder);
        return fail(value, type);
      }
      GVariant *vv = php_to_variant_at(item, elem, depth + 1);
      if (vv == nullptr) {
        g_variant_builder_clear(&builder);
        return nullptr;
      }
      g_variant_builder_add_value(&builder, vv);
      elem = g_variant_type_next(elem);
    }
    ZEND_HASH_FOREACH_END();
    if (elem != nullptr) {
      g_variant_builder_clear(&builder);
      return fail(value, type);
    }
    return g_variant_builder_end(&builder);
  }
  return fail(value, type);
}

// PHP value -> GVariant of `type` (inferred when nullptr or `*`); see variant.h.
GVariant *php_to_variant(zval *value, const GVariantType *type) {
  return php_to_variant_at(value, type, 0);
}

// A D-Bus body: the tuple `type` asks for, or one inferred member by member; see variant.h.
GVariant *php_to_variant_tuple(zval *value, const GVariantType *type, uint32_t arg_num) {
  if (type != nullptr && !g_variant_type_is_tuple(type)) {
    gchar *ts = g_variant_type_dup_string(type);
    zend_argument_value_error(arg_num, "must be a tuple type, \"%s\" given", ts);
    g_free(ts);
    return nullptr;
  }
  if (value == nullptr || Z_TYPE_P(value) == IS_NULL) {
    if (type != nullptr && !g_variant_type_equal(type, G_VARIANT_TYPE_UNIT)) {
      zend_argument_type_error(arg_num, "must be a list for a %s body, null given",
                               g_variant_type_peek_string(type));
      return nullptr;
    }
    return g_variant_new_tuple(nullptr, 0);
  }
  if (Z_TYPE_P(value) != IS_ARRAY || !zend_array_is_list(Z_ARRVAL_P(value))) {
    zend_argument_type_error(arg_num, "must be a list (a D-Bus body is a tuple), %s given",
                             zend_zval_value_name(value));
    return nullptr;
  }
  if (type != nullptr) return php_to_variant_at(value, type, 0);
  std::vector<GVariant *> children;
  children.reserve(zend_hash_num_elements(Z_ARRVAL_P(value)));
  zval *entry = nullptr;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(value), entry) {
    GVariant *child = php_to_variant_at(entry, nullptr, 1);
    if (child == nullptr) {
      for (GVariant *c : children) g_variant_unref(g_variant_ref_sink(c));
      return nullptr;
    }
    children.push_back(child);
  }
  ZEND_HASH_FOREACH_END();
  return g_variant_new_tuple(children.data(), static_cast<gsize>(children.size()));
}

}  // namespace phpgtk
