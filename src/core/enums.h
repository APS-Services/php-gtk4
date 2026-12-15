// GEnum <-> PHP enum, GFlags <-> int.
//
// A GEnum type with a registered PHP enum (int-backed, cases declared in the
// stub) converts to the enum case and accepts either a case or a plain int.
// Unregistered enum types stay plain ints. GFlags are always ints (bitmasks
// cannot be PHP enums); their values live in constant classes.
#pragma once
#include "php_gtk4.h"

namespace phpgtk {

// MINIT: bind a PHP enum class to a GEnum GType.
void register_enum(GType type, zend_class_entry *ce);
// MINIT: bind a constant class to a GFlags GType (verified like enums: every
// `const int` must be a flag value of the type, or 0).
void register_flags(GType type, zend_class_entry *ce);
// MINIT, after the registrations: every PHP case must exist in the GEnumClass with
// the same value (nick is not checked) and every flags constant in the GFlagsClass;
// a mismatch is a fatal error - the stub drifted from the GTK headers. Reads the
// cases' values from the backed-enum table, not from the case objects (which do
// not exist before the first request) or the constant AST.
void enums_verify();
// MINIT of a dl()-loaded module: take the reference on every case name that the engine's
// backed-enum table drops at unload but never took. zend_enum_add_case() assumes the name is
// interned; under OPcache a name created at runtime is not (accel_init_interned_string_for_php
// only finds strings already in shared memory), so the table's ZVAL_PTR_DTOR efree()d a
// persistent string at request shutdown: "zend_mm_heap corrupted".
// shortcut: compensates a php-src bug (Zend/zend_enum.c, still in master), drop when PHP takes
// the reference itself.
void enums_hold_case_names(int module_number);
// Registry lookup by GType: the PHP enum (or flags constant class) bound to it, nullptr if none.
zend_class_entry *enum_class_for_type(GType type);

// gint -> case object (or long if the type is not registered / value unknown).
void enum_to_php(GType type, gint value, zval *rv);
// case object of the matching class, or an int the type declares -> gint. Returns false otherwise
// (TypeError for another type, ValueError for an int that is no member).
bool enum_from_php(zval *value, GType type, gint *out);

}  // namespace phpgtk
