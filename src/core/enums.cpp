#include "enums.h"

#include <atomic>
#include <unordered_map>

namespace phpgtk {

namespace {
// GEnum GType -> the PHP enum class.
std::unordered_map<GType, zend_class_entry *> &registry() {
  static std::unordered_map<GType, zend_class_entry *> map;
  return map;
}
// GFlags GType -> the PHP constants class.
std::unordered_map<GType, zend_class_entry *> &flags_registry() {
  static std::unordered_map<GType, zend_class_entry *> map;
  return map;
}
}  // namespace

// MINIT: bind (verification happens in enums_verify()).
void register_enum(GType type, zend_class_entry *ce) {
  if (type == 0 || !G_TYPE_IS_ENUM(type)) {
    php_error_docref(nullptr, E_CORE_ERROR, "php-gtk4: %s is not a GEnum type", g_type_name(type));
    return;
  }
  registry()[type] = ce;
}

// MINIT: bind a flags constant class (verification happens in enums_verify()).
void register_flags(GType type, zend_class_entry *ce) {
  if (type == 0 || !G_TYPE_IS_FLAGS(type)) {
    php_error_docref(nullptr, E_CORE_ERROR, "php-gtk4: %s is not a GFlags type", g_type_name(type));
    return;
  }
  flags_registry()[type] = ce;
}

// RINIT, once: compare every PHP case / constant value with the C enum / flags (see enums.h).
void enums_verify() {
  // Process-wide: internal class entries are shared by every ZTS thread, so one check serves
  // all of them; atomic so two RINITs racing do not both run it.
  static std::atomic<bool> done = false;
  if (done.exchange(true)) return;
  for (const auto &[type, ce] : flags_registry()) {
    auto *klass = static_cast<GFlagsClass *>(g_type_class_ref(type));
    zend_string *key;
    zval *const_zv;
    // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
    ZEND_HASH_FOREACH_STR_KEY_VAL(CE_CONSTANTS_TABLE(ce), key, const_zv) {
      auto *c = static_cast<zend_class_constant *>(Z_PTR_P(const_zv));
      if (Z_TYPE(c->value) != IS_LONG) continue;
      const zend_long v = Z_LVAL(c->value);
      // only bits the C type declares: g_flags_get_first_value() found a value as soon as
      // one declared value's bits were all in it, whatever other bits came along, and the
      // cast dropped everything above bit 31
      if (v < 0 || (static_cast<guint64>(v) & ~static_cast<guint64>(klass->mask)) != 0) {
        php_error_docref(nullptr, E_ERROR,
                         "php-gtk4: %s::%s = " ZEND_LONG_FMT " is not a value of the C flags %s",
                         ZSTR_VAL(ce->name), ZSTR_VAL(key), v, g_type_name(type));
      }
    }
    ZEND_HASH_FOREACH_END();
    g_type_class_unref(klass);
  }
  for (const auto &[type, ce] : registry()) {
    auto *klass = static_cast<GEnumClass *>(g_type_class_ref(type));
    zend_string *key;
    zval *case_zv;
    // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
    ZEND_HASH_FOREACH_STR_KEY_VAL(CE_CONSTANTS_TABLE(ce), key, case_zv) {
      auto *c = static_cast<zend_class_constant *>(Z_PTR_P(case_zv));
      if (!(ZEND_CLASS_CONST_FLAGS(c) & ZEND_CLASS_CONST_IS_CASE)) continue;
      // Read the backing value from the constant AST instead of materialising the
      // case object (which would consume object handles before user code runs).
      zval *value = nullptr;
      if (Z_TYPE(c->value) == IS_CONSTANT_AST) {
        // The backing value is the last child: [class, name, value] up to PHP 8.5, [class,
        // case id, name, value] from 8.6. The node kind carries its child count.
        constexpr int value_child = (ZEND_AST_CONST_ENUM_INIT >> ZEND_AST_NUM_CHILDREN_SHIFT) - 1;
        zend_ast *ast = Z_ASTVAL(c->value);
        if (ast->kind == ZEND_AST_CONST_ENUM_INIT && ast->child[value_child] != nullptr) {
          value = zend_ast_get_zval(ast->child[value_child]);
        }
      } else if (Z_TYPE(c->value) == IS_OBJECT) {
        value = zend_enum_fetch_case_value(Z_OBJ(c->value));
      }
      // Every bound enum is int-backed. Anything else is an engine layout this code does not
      // know (8.6 moved the value, and the old index read the case name's pointer as a number):
      // stop rather than verify nothing.
      if (value == nullptr || Z_TYPE_P(value) != IS_LONG) {
        php_error_docref(nullptr, E_ERROR,
                         "php-gtk4: cannot read the value of %s::%s - unknown enum case layout",
                         ZSTR_VAL(ce->name), ZSTR_VAL(key));
        continue;
      }
      const zend_long v = Z_LVAL_P(value);
      if (v < klass->minimum || v > klass->maximum ||
          g_enum_get_value(klass, static_cast<gint>(v)) == nullptr) {
        php_error_docref(nullptr, E_ERROR,
                         "php-gtk4: %s::%s = " ZEND_LONG_FMT " does not exist in the C enum %s",
                         ZSTR_VAL(ce->name), ZSTR_VAL(key), v, g_type_name(type));
      }
    }
    ZEND_HASH_FOREACH_END();
    g_type_class_unref(klass);
  }
}

// dl() MINIT: see enums.h. Interned names are not refcounted, so only the runtime ones change.
void enums_hold_case_names(int module_number) {
  zval *entry = nullptr;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_MAP_FOREACH_VAL(CG(class_table), entry) {
    if (Z_TYPE_P(entry) != IS_PTR) continue;  // a class_alias() names a class a second time
    auto *ce = static_cast<zend_class_entry *>(Z_PTR_P(entry));
    if (ce->type != ZEND_INTERNAL_CLASS || ce->backed_enum_table == nullptr ||
        ce->info.internal.module->module_number != module_number) {
      continue;
    }
    zval *name = nullptr;
    // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
    ZEND_HASH_FOREACH_VAL(ce->backed_enum_table, name) {
      Z_TRY_ADDREF_P(name);
    }
    ZEND_HASH_FOREACH_END();
  }
  ZEND_HASH_FOREACH_END();
}

// Registry lookup by GType.
zend_class_entry *enum_class_for_type(GType type) {
  auto it = registry().find(type);
  return it == registry().end() ? nullptr : it->second;
}

// gint -> PHP enum case if registered and known, else a plain int.
void enum_to_php(GType type, gint value, zval *rv) {
  zend_class_entry *ce = enum_class_for_type(type);
  if (ce != nullptr) {
    zend_object *c = nullptr;
    if (zend_enum_get_case_by_value(&c, ce, value, nullptr, /* try */ true) == SUCCESS &&
        c != nullptr) {
      ZVAL_OBJ_COPY(rv, c);
      return;
    }
  }
  ZVAL_LONG(rv, value);
}

// PHP enum case (of the registered class) or int -> gint.
bool enum_from_php(zval *value, GType type, gint *out) {
  ZVAL_DEREF(value);
  if (Z_TYPE_P(value) == IS_OBJECT) {
    zend_class_entry *ce = enum_class_for_type(type);
    if (ce == nullptr || Z_OBJCE_P(value) != ce) {
      zend_type_error("expected %s%s, %s given", ce != nullptr ? ZSTR_VAL(ce->name) : "int",
                      ce != nullptr ? " or int" : "", ZSTR_VAL(Z_OBJCE_P(value)->name));
      return false;
    }
    *out = static_cast<gint>(Z_LVAL_P(zend_enum_fetch_case_value(Z_OBJ_P(value))));
    return true;
  }
  if (Z_TYPE_P(value) != IS_LONG) {
    zend_type_error("expected an enum case or int for %s, %s given", g_type_name(type),
                    zend_zval_value_name(value));
    return false;
  }
  // a value the type declares, not one truncated to 32 bits: 2**32 + 3 was GTK_ALIGN_CENTER
  if (!check_enum_member(type, Z_LVAL_P(value), 0)) return false;
  *out = static_cast<gint>(Z_LVAL_P(value));
  return true;
}

}  // namespace phpgtk
