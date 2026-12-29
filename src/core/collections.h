// GLib collections -> PHP arrays with GIR transfer semantics.
//
//   Transfer::None       the callee still owns list and elements: copy, free nothing
//   Transfer::Container  we own the list, not the elements: free the list
//   Transfer::Full       we own both: unref/free the elements, free the list
//
// Elements are converted by their GType: GObject-derived -> wrap() (handles,
// identity preserved), G_TYPE_STRING -> string, registered boxed -> wrap_boxed().
#pragma once
#include "php_gtk4.h"

namespace phpgtk {

enum class Transfer { None, Container, Full };

// GList -> list, elements converted by `element_type`, the list released per `transfer`.
void glist_to_php(GList *list, GType element_type, Transfer transfer, zval *rv);
// GSList -> list, likewise.
void gslist_to_php(GSList *list, GType element_type, Transfer transfer, zval *rv);
// GPtrArray -> list, likewise.
void gptrarray_to_php(GPtrArray *array, GType element_type, Transfer transfer, zval *rv);
// A char** of exactly `length` items (GLib's "array plus its length" shape, where the array is
// not necessarily NULL-terminated); Full frees the strings and the array.
void strv_to_php(char **strv, gsize length, Transfer transfer, zval *rv);
// NULL-terminated char**; Full frees it with g_strfreev().
void strv_to_php(char **strv, Transfer transfer, zval *rv);
// A borrowed `const char * const *` (GTK getters): never freed.
void strv_to_php(const char *const *strv, zval *rv);

// PHP list of strings -> NULL-terminated char** (g_strfreev() it). Throws
// TypeError and returns nullptr if the value is not an array of scalars.
char **strv_from_php(zval *value);

// PHP list -> a freshly allocated C array of gint (g_free() it), for the GLib members that take
// "an array and its length" (g_key_file_set_integer_list()); `n` receives the count. An element
// of the wrong type is a TypeError naming argument `arg`, and the result is nullptr.
gint *int_array_from_php(zval *value, gsize *n, uint32_t arg);
// The same for a list of type names, spelled as gtype_from_php_name() (core/marshal) takes them.
GType *gtype_array_from_php(zval *value, gsize *n, uint32_t arg);
// PHP list of handles of `type` (a GObject class or interface, or a fundamental such as
// GskRenderNode) -> the borrowed C instances, NULL-terminated (g_free() the array); `n` receives
// the count. An element of another kind is a TypeError naming argument `arg`; a finalized or
// disposed GObject keeps unwrap()'s Error. nullptr on either.
gpointer *handle_array_from_php(zval *value, GType type, gsize *n, uint32_t arg);
// The same for a list of floats.
gdouble *double_array_from_php(zval *value, gsize *n, uint32_t arg);
// The same for a list of booleans; anything but an array or object converts, as PHP does.
gboolean *bool_array_from_php(zval *value, gsize *n, uint32_t arg);

}  // namespace phpgtk
