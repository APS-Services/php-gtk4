// The item type comes in as a PHP class name (PhpValue::class), not a GType.
#include "core/marshal.h"

namespace {
// Resolve "Gtk4\PhpValue" / "PhpValue" / any registered class name to a GObject GType.
GType item_type_from_string(zend_string *name) {
  const GType t = gtype_for_class_name(name);
  if (t == 0 || g_type_is_a(t, G_TYPE_OBJECT) == FALSE) {
    zend_argument_value_error(1, "must name a registered GObject class, \"%s\" given",
                              ZSTR_VAL(name));
    return 0;
  }
  return t;
}
}  // namespace
