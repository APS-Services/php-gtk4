// php-gtk4 module header: everything a translation unit needs to talk to Zend.
#pragma once

#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include <php.h>
#include <zend_exceptions.h>
#include <zend_interfaces.h>
#include <zend_enum.h>
#include <zend_strtod.h>
// Neither header has BEGIN_EXTERN_C guards; without this MSVC looks the spl_ce_* class
// entries up C++-mangled and the DLL fails to link (Linux linkers get the same names
// from the .so by accident). php-src's intl extension does the same.
extern "C" {
#include <ext/standard/info.h>
#include <ext/spl/spl_exceptions.h>
#include <main/fopen_wrappers.h>
}

#include <gtk/gtk.h>
// graphene's GType macros (GRAPHENE_TYPE_RECT, ...) live in their own header, which gtk.h does
// not pull in; the geometry GtkSnapshot takes is bound as boxed records, so every namespace can
// need them. The include directory is already on the search path through pkg-config gtk4.
#include <graphene-gobject.h>

#if PHP_VERSION_ID < 80500
#error "php-gtk4 requires PHP >= 8.5"
#endif
// ZTS is supported (per-request state is in module globals, core/globals.h);
// GTK itself stays single-threaded - see assert_gui_thread().

#define PHP_GTK4_NAMESPACE "Gtk4"

// Gtk4\BUILD_INFO's @cvalue: "built <date>, git <commit>", defined in src/build_info.cpp alone
#define PHPGTK_BUILD_INFO phpgtk::build_info
#ifndef PHPGTK_BUILD_FEATURES
#define PHPGTK_BUILD_FEATURES "webkit=no"
#endif

#include <algorithm>
#include <array>
#include <atomic>
#include <cmath>
#include <cstring>
#include <type_traits>
#include <unordered_set>
#include <vector>

extern zend_module_entry gtk4_module_entry;
// NOLINTNEXTLINE(readability-identifier-naming) the name Zend's static-build glue expects
#define phpext_gtk4_ptr &gtk4_module_entry

// ---- build metadata (src/build_info.cpp) -----------------------------------------------
namespace phpgtk {
extern const char build_info[];
// Registers gtk4.build_info, whose default is build_info (MINIT).
void build_info_minit(int type, int module_number);
}  // namespace phpgtk

// ---- argument checks shared by hand-written and generated methods --------------------
// GLib strings are NUL-terminated UTF-8. A PHP string is neither by definition, and passing
// one through unchecked meant an embedded NUL silently truncated what GTK stored (PHP saw
// "a\0b", the window title said "a") while invalid UTF-8 tripped a g_return_if_fail deep
// inside GLib, where the value was dropped with only a CRITICAL on stderr. Both are argument
// errors and are reported as such. `arg` is the 1-based argument number, 0 for a value that
// is not an argument (a property write, a signal argument).
namespace phpgtk {
inline bool check_utf8(const zend_string *s, uint32_t arg) {
  const char *val = ZSTR_VAL(s);
  const size_t len = ZSTR_LEN(s);
  if (memchr(val, '\0', len) != nullptr) {
    if (arg != 0) {
      zend_argument_value_error(arg, "must not contain a null byte (GTK strings end at one)");
    } else {
      zend_value_error("string must not contain a null byte (GTK strings end at one)");
    }
    return false;
  }
  if (!g_utf8_validate(val, static_cast<gssize>(len), nullptr)) {
    if (arg != 0) {
      zend_argument_value_error(arg, "must be valid UTF-8");
    } else {
      zend_value_error("string must be valid UTF-8");
    }
    return false;
  }
  return true;
}

// PHP integers are 64-bit and signed; most C parameters are neither. Without this a
// negative value became a huge unsigned one (`$store->remove(-1)` reached GTK as
// 4294967295) and a too-large one was truncated, in both cases silently.
template <typename T>
inline bool check_range(zend_long v, uint32_t arg) {
  static_assert(std::is_integral_v<T> && sizeof(T) <= sizeof(zend_long), "wider than zend_long");
  constexpr int bits = static_cast<int>(sizeof(T) * 8);
  constexpr bool is_signed = std::is_signed_v<T>;
  // Derived from the width rather than std::numeric_limits<T>, so a one-byte type does not put
  // a `char` through an integer conversion. An unsigned 64-bit parameter (gsize) keeps
  // ZEND_LONG_MAX as its ceiling: PHP cannot express more, so the real bound is the floor.
  // A 64-bit T takes the ZEND_LONG bounds and never uses `shift`, but both arms of a ?: are
  // still compiled, so the shift count has to stay in range for it too - MSVC diagnoses the
  // discarded `1 << 64` and `1 << 63` (C4293/C4307) and /W3 is a gate on Windows.
  constexpr int shift = bits >= 64 ? 1 : bits;
  constexpr zend_long widest = bits >= 64 ? ZEND_LONG_MAX : (zend_long{1} << shift) - 1;
  constexpr zend_long signed_max = bits >= 64 ? ZEND_LONG_MAX : (zend_long{1} << (shift - 1)) - 1;
  constexpr zend_long signed_min = bits >= 64 ? ZEND_LONG_MIN : -(zend_long{1} << (shift - 1));
  constexpr zend_long lo = is_signed ? signed_min : 0;
  constexpr zend_long hi = is_signed ? signed_max : widest;
  if (v < lo || v > hi) {
    if (arg != 0) {
      zend_argument_value_error(arg, "must be between " ZEND_LONG_FMT " and " ZEND_LONG_FMT, lo,
                                hi);
    } else {
      zend_value_error("value must be between " ZEND_LONG_FMT " and " ZEND_LONG_FMT, lo, hi);
    }
    return false;
  }
  return true;
}

// The reverse direction for an unsigned 64-bit C value where PHP declares an int (a guint64,
// gulong or gsize return, property or signal argument). PHP ints are signed: one above
// PHP_INT_MAX used to arrive negative - a wrong number, and one check_range() refuses on the way
// back. An OverflowException instead (rv null), so both directions carry 0 .. PHP_INT_MAX. A
// GVariant `t`, which crosses as `mixed`, becomes a float instead (core/variant).
inline void unsigned_to_php(guint64 value, zval *rv) {
  if (value <= static_cast<guint64>(ZEND_LONG_MAX)) {
    ZVAL_LONG(rv, static_cast<zend_long>(value));
    return;
  }
  ZVAL_NULL(rv);
  zend_throw_exception_ex(spl_ce_OverflowException, 0,
                          "%" G_GUINT64_FORMAT
                          " does not fit a PHP int (PHP_INT_MAX is " ZEND_LONG_FMT ")",
                          value, ZEND_LONG_MAX);
}

// Zend's weak (coercive) conversion of a non-long / non-double / non-bool zval, as a non-strict
// caller's argument gets it. null is refused here, before Zend sees it: Zend accepts null for an
// internal function's scalar parameter with a deprecation, and looks up the argument info of
// parameter `arg_num` of whatever function is running - with 0 that is a NULL pointer in one
// without parameters (a script's top level, a zero-argument closure) and a bogus "parameter #0"
// notice in any other. The long one is only that null filter.
inline bool parse_long_weak(const zval *v, zend_long *out) {
  if (Z_TYPE_P(v) == IS_NULL) return false;
  return zend_parse_arg_long_weak(v, out, 0);
}
// The double and bool ones also keep one shape on both sides of PHP 8.6, which returns the value
// instead of filling an out parameter: NAN for a double that does not convert (no numeric string
// yields NAN), a status for a bool.
inline bool parse_double_weak(const zval *v, double *out) {
  if (Z_TYPE_P(v) == IS_NULL) return false;
#if PHP_VERSION_ID >= 80600
  const double d = zend_parse_arg_double_weak(v, 0);
  if (zend_isnan(d)) return false;
  *out = d;
  return true;
#else
  return zend_parse_arg_double_weak(v, out, 0);
#endif
}
// See parse_double_weak().
inline bool parse_bool_weak(const zval *v, bool *out) {
  if (Z_TYPE_P(v) == IS_NULL) return false;
#if PHP_VERSION_ID >= 80600
  const zpp_parse_bool_status status = zend_parse_arg_bool_weak(v, 0);
  if (status == ZPP_PARSE_BOOL_STATUS_ERROR) return false;
  *out = status == ZPP_PARSE_BOOL_STATUS_TRUE;
  return true;
#else
  return zend_parse_arg_bool_weak(v, out, 0);
#endif
}

// A parameter whose C function documents a domain narrower than its type: gtk_calendar_set_month()
// takes an int and accepts 0..11, gtk_grid_attach() a positive span. GTK states these as
// g_return_if_fail(), which means a CRITICAL and the call silently not happening - the property
// keeps its old value and PHP hears nothing. The bounds come from the assertion GTK itself
// prints, and are listed per parameter in PARAM_DOMAINS (gen/gir/config.php). Pass
// ZEND_LONG_MIN / ZEND_LONG_MAX for an open end.
inline bool check_domain(zend_long v, zend_long lo, zend_long hi, uint32_t arg) {
  if (v >= lo && v <= hi) return true;
  if (lo == ZEND_LONG_MIN) {
    zend_argument_value_error(
        arg, "must be less than or equal to " ZEND_LONG_FMT ", " ZEND_LONG_FMT " given", hi, v);
  } else if (hi == ZEND_LONG_MAX) {
    zend_argument_value_error(
        arg, "must be greater than or equal to " ZEND_LONG_FMT ", " ZEND_LONG_FMT " given", lo, v);
  } else {
    zend_argument_value_error(
        arg, "must be between " ZEND_LONG_FMT " and " ZEND_LONG_FMT ", " ZEND_LONG_FMT " given", lo,
        hi, v);
  }
  return false;
}

// A double as PHP itself renders one: through zend_gcvt with an explicit '.', because printf's
// %G follows the C locale and a German one turned "0.5" in an error message into "0,5".
struct DoubleText {
  std::array<char, ZEND_DOUBLE_MAX_LENGTH> buf{};
  explicit DoubleText(double v) { zend_gcvt(v, 17, '.', 'E', buf.data()); }
  [[nodiscard]] const char *c_str() const { return buf.data(); }
};

// The same for a floating-point parameter (gtk_gesture_long_press_set_delay_factor: 0.5 .. 2.0).
// An open end is an infinity - HUGE_VAL, not INFINITY, which is a float and would narrow.
inline bool check_domain_double(double v, double lo, double hi, uint32_t arg) {
  if (v >= lo && v <= hi) return true;
  const DoubleText got(v);
  if (lo == -HUGE_VAL) {
    zend_argument_value_error(arg, "must be less than or equal to %s, %s given",
                              DoubleText(hi).c_str(), got.c_str());
  } else if (hi == HUGE_VAL) {
    zend_argument_value_error(arg, "must be greater than or equal to %s, %s given",
                              DoubleText(lo).c_str(), got.c_str());
  } else {
    zend_argument_value_error(arg, "must be between %s and %s, %s given", DoubleText(lo).c_str(),
                              DoubleText(hi).c_str(), got.c_str());
  }
  return false;
}

// An exclusive lower bound (gsk_path_builder_conic_to: `weight > 0`), where the inclusive
// check_domain_double() would let the boundary through to GTK's assertion.
inline bool check_domain_above(double v, double lo, uint32_t arg) {
  if (v > lo) return true;
  zend_argument_value_error(arg, "must be greater than %s, %s given", DoubleText(lo).c_str(),
                            DoubleText(v).c_str());
  return false;
}

// A filename crossing PHP -> C is made absolute against PHP's *own* working directory first.
// `chdir()` moves a per-thread virtual cwd under ZTS, while GTK, GLib and cairo are C libraries
// that read the process cwd - so a relative path would resolve somewhere else entirely there
// (NTS never notices: the two are the same directory). Answers a zend_string the caller
// releases, or nullptr with a ValueError thrown.
inline zend_string *absolute_filename(zend_string *path, uint32_t arg) {
  std::array<char, MAXPATHLEN> resolved{};
  if (expand_filepath(ZSTR_VAL(path), resolved.data()) == nullptr) {
    if (arg != 0) {
      zend_argument_value_error(arg, "cannot be resolved against the current directory");
    } else {
      zend_value_error("path cannot be resolved against the current directory");
    }
    return nullptr;
  }
  return zend_string_init(resolved.data(), strlen(resolved.data()), false);
}

// The enum counterpart of check_flags(), for a GIR `enumeration` that is not bound as a PHP enum
// (it is not in gen/allowlist.txt, so it crosses as an int): the value has to be one the type
// actually declares. These used to go through check_flags(), which casts the class to
// GFlagsClass and reads `mask` - on a GEnumClass that field is `minimum`, 0 for every one of
// them, so *every* non-zero value was refused with a nonsense message about a mask of 0x0. It
// was also a read of the wrong type. Found on a ZTS run where GTK happened to deliver
// GTK_SYSTEM_SETTING_ICON_THEME to a PHP vfunc_system_setting_changed().
inline bool check_enum_member(GType type, zend_long value, uint32_t arg) {
  // peek first: the class exists once anything of the type was touched, and a ref/unref pair
  // per argument is a GLib lock round trip on every call
  gpointer peeked = g_type_class_peek(type);
  auto *klass = static_cast<GEnumClass *>(peeked != nullptr ? peeked : g_type_class_ref(type));
  const bool known = value >= klass->minimum && value <= klass->maximum &&
                     g_enum_get_value(klass, static_cast<gint>(value)) != nullptr;
  if (peeked == nullptr) g_type_class_unref(klass);
  if (known) return true;
  if (arg != 0) {
    zend_argument_value_error(arg, "must be a valid %s value, " ZEND_LONG_FMT " given",
                              g_type_name(type), value);
  } else {
    zend_value_error("%s: invalid value " ZEND_LONG_FMT, g_type_name(type), value);
  }
  return false;
}

// GMenu's rule for an attribute or link name (gmenu.c valid_attribute_name(), which it asserts
// with g_return_if_fail): a letter, then letters, digits and dashes.
inline bool valid_menu_attribute_name(const char *name) {
  if (name == nullptr || !g_ascii_isalpha(name[0])) return false;
  for (const char *c = name + 1; *c != '\0'; c++) {
    if (!g_ascii_isalnum(*c) && *c != '-') return false;
  }
  return true;
}

// A name g_action_parse_detailed_name() accepts (`name`, `name::target`, `name(gvariant)`):
// GtkActionable and GMenuItem call g_error(), which ends the process, on one it refuses.
inline bool is_detailed_action(const char *name) {
  gchar *action = nullptr;
  GVariant *target = nullptr;
  GError *error = nullptr;
  const bool ok = g_action_parse_detailed_name(name, &action, &target, &error) == TRUE;
  g_free(action);
  if (target != nullptr) g_variant_unref(target);
  g_clear_error(&error);
  return ok;
}

// The deepest nesting of blocks - `(`, a function's `name(`, `[`, `{` - that CSS-syntax text may
// have before GTK parses it: a stylesheet (GtkCssProvider) or a serialized render node
// (GskRenderNode::deserialize()). GTK's parser recurses once per level and has no limit of its own,
// so text nested deeply enough ran it off the C stack. Measured with GTK 4.18 on Linux: calc()
// crashed between 10 000 and 20 000 levels on the main thread's 8 MB stack and between 2 000 and
// 5 000 inside a Fiber's default 2 MB one (`fiber.stack_size`; a smaller one crashes sooner),
// nested render nodes between 20 000 and 40 000, and 5 000 and 10 000. Stylesheets nest a handful
// of levels and a window's node tree, by estimate, well under a hundred, so 256 should refuse no
// real input and leaves at least an eightfold margin inside a default Fiber. The ValueError's
// wording repeats the number (gen/gir/config.php ARG_PRECONDITIONS; CssTest pins it).
inline constexpr std::size_t max_css_nesting = 256;

// `text` as the bytes GTK's CSS parser (a stylesheet, a render node) is handed, or nullptr with a
// ValueError naming argument `arg` (core/css.cpp). Refused: text nested deeper than
// max_css_nesting, read the way GTK's tokenizer reads it (a bracket inside a string, a comment, an
// escape or an unquoted url() is none), and text ending in a cut-off UTF-8 sequence, which GTK's
// tokenizer steps past the end of its buffer over and then never finds the end again. A NUL
// follows the bytes in memory: the tokenizer peeks at the byte after the last in three places.
// GdkRGBA::parse() and GskTransform::parse() use the same parser but did not crash on text nested
// 100 000 deep (bare brackets and calc(), GTK 4.18), so they are not checked.
GBytes *css_bytes(const zend_string *text, uint32_t arg);

// A widget needs GTK's default display: GTK computes its initial style from the default
// GtkSettings, which is NULL without one - a SIGSEGV, not a CRITICAL. There is none before
// Gtk::init(), nor after one that returned false (gtk_is_initialized() is true even then);
// a GtkApplication opens it in `startup`. Throws \Error and returns false without one.
inline bool check_display(const char *what) {
  if (gdk_display_get_default() != nullptr) return true;
  zend_throw_error(nullptr,
                   "%s: no display - build widgets once Gtk4\\Gtk::init() returned true, or from a "
                   "GtkApplication's startup or activate",
                   what);
  return false;
}

// Whether `anchor` sits in `buffer`. GTK names no anchor's buffer and its lookups take the
// anchor's own B-tree line on trust: one in no buffer is a CRITICAL that leaves the iterator unset
// (and add_child_at_anchor() crashes on a never-inserted one), one in another buffer yields an
// iterator that writes into that buffer. So: the anchor has to be in a buffer at all (its segment,
// a field of the public struct GTK marks private - get_deleted() warns on a never-inserted one),
// and looking it up in `buffer` and back by offset has to find it again.
inline bool anchor_in_buffer(GtkTextChildAnchor *anchor, GtkTextBuffer *buffer) {
  if (anchor->segment == nullptr || gtk_text_child_anchor_get_deleted(anchor) == TRUE) return false;
  GtkTextIter at{};
  gtk_text_buffer_get_iter_at_child_anchor(buffer, &at, anchor);
  GtkTextIter back{};
  gtk_text_buffer_get_iter_at_offset(buffer, &back, gtk_text_iter_get_offset(&at));
  return gtk_text_iter_get_child_anchor(&back) == anchor;
}

// Whether `accessible` is `self` or has it as an accessible ancestor: as `self`'s accessible
// parent, GTK walked the cycle forever. An object with a parent set by set_accessible_parent() has
// two: that one, and its own (a widget's container), which GTK goes back to when the other is
// cleared or finalized. Both count, or the cycle closes then, with nobody left to ask.
inline bool accessible_reaches(GtkAccessible *accessible, GtkAccessible *self) {
  std::vector<GtkAccessible *> todo;  // each holds a reference
  std::unordered_set<GtkAccessible *> seen;
  auto visit = [&](GtkAccessible *reffed) {
    if (reffed == nullptr) return;
    if (seen.insert(reffed).second) {
      todo.push_back(reffed);
    } else {
      g_object_unref(reffed);
    }
  };
  if (accessible != nullptr) visit(GTK_ACCESSIBLE(g_object_ref(accessible)));
  bool found = false;
  while (!todo.empty()) {
    GtkAccessible *at = todo.back();
    todo.pop_back();
    found = found || at == self;
    if (!found) {
      visit(gtk_accessible_get_accessible_parent(at));                 // transfer full
      visit(GTK_ACCESSIBLE_GET_IFACE(at)->get_accessible_parent(at));  // transfer full
    }
    g_object_unref(at);
  }
  return found;
}

// Whether set_accessible_parent() was ever called with a parent (refused or not); never reset. A
// process-wide flag: only a shortcut for would_contain_itself(), and it holds no Zend resources.
inline std::atomic<bool> accessible_parent_overridden = false;

// Whether `parent` may become `self`'s accessible parent without closing such a cycle. Notes the
// override for would_contain_itself() on the way.
inline bool accessible_parent_allowed(GtkAccessible *self, GtkAccessible *parent) {
  accessible_parent_overridden = true;
  return !accessible_reaches(parent, self);
}

// Whether `n_chars` is a count of `text`'s characters, or GTK's -1 for all of them.
inline bool char_count_fits(const zend_string *text, zend_long n_chars) {
  return n_chars == -1 || (n_chars >= 0 && n_chars <= g_utf8_strlen(ZSTR_VAL(text), -1));
}

// Whether `child` put inside `parent` would sit inside itself: it is `parent` or one of its
// ancestors. GTK walks the widget tree without a cycle check, so that hung or ended the process.
// The accessible tree follows the widget tree, so with an override in it (`$box` below `$child`,
// then `$box->append($child)`) the accessible ancestors count too; asked only then, because it
// makes GTK create an accessibility context for every widget on the way.
inline bool would_contain_itself(GtkWidget *parent, GtkWidget *child) {
  return child == parent || gtk_widget_is_ancestor(parent, child) == TRUE ||
         (accessible_parent_overridden &&
          accessible_reaches(GTK_ACCESSIBLE(parent), GTK_ACCESSIBLE(child)));
}

// Whether `widget` is a window (any GtkRoot) or has one somewhere below it. Every placing method
// and property, a GtkBuilder document and a bind_model() create function refuse a window as well:
// below them this only catches what places one past the binding.
inline bool holds_window(GtkWidget *widget) {
  if (GTK_IS_ROOT(widget)) return true;
  for (GtkWidget *at = gtk_widget_get_first_child(widget); at != nullptr;
       at = gtk_widget_get_next_sibling(at)) {
    if (holds_window(at)) return true;
  }
  return false;
}

// Whether a property puts the widget it is set to inside its owner (`child`, `titlebar`, a stack
// page's `child`, ...): every widget-typed one but those that only name a widget elsewhere or pick
// one it already holds (`visible-child`). The method side, NOT_PLACED_PARAMS in
// gen/gir/config.php, is wider: it refuses every widget parameter not listed there.
inline bool property_places_widget(const GParamSpec *spec) {
  if (g_type_is_a(spec->value_type, GTK_TYPE_WIDGET) == FALSE) return false;
  // a picture of its `widget`; GtkTreeViewColumn's `widget` does go inside
  if (spec->owner_type == GTK_TYPE_WIDGET_PAINTABLE) return false;
  static constexpr std::array elsewhere{
      "child-widget",    "default-widget", "focus-widget", "group",         "key-capture-widget",
      "mnemonic-widget", "parent",         "stack",        "transient-for", "visible-child"};
  return std::ranges::none_of(
      elsewhere, [spec](const char *name) { return std::strcmp(name, spec->name) == 0; });
}

// g_application_bind_busy_property() asserts the property exists and is a boolean.
inline bool has_boolean_property(GObject *object, const char *property) {
  GParamSpec *spec = g_object_class_find_property(G_OBJECT_GET_CLASS(object), property);
  return spec != nullptr && spec->value_type == G_TYPE_BOOLEAN;
}

// Whether `model` is `self` or is built on it: through the `model` of the list models that wrap
// another (a filter, sort or selection model) and the child models a GtkTreeListModel made for its
// expanded rows, which GTK listens to as well. As `self`'s own model, GTK followed the cycle
// forever (a hang, or a SIGSEGV through a tree's rows). Each model is looked at once.
inline bool model_reaches(GObject *model, GObject *self) {
  std::vector<GObject *> todo;  // each holds a reference
  std::unordered_set<GObject *> seen;
  auto visit = [&](GObject *reffed) {
    if (seen.insert(reffed).second) {
      todo.push_back(reffed);
    } else {
      g_object_unref(reffed);
    }
  };
  if (model != nullptr) visit(G_OBJECT(g_object_ref(model)));
  bool found = false;
  while (!todo.empty()) {
    GObject *at = todo.back();
    todo.pop_back();
    found = found || at == self;
    if (!found) {
      GParamSpec *spec = g_object_class_find_property(G_OBJECT_GET_CLASS(at), "model");
      if (spec != nullptr && (spec->flags & G_PARAM_READABLE) != 0 &&
          g_type_is_a(spec->value_type, G_TYPE_LIST_MODEL) == TRUE) {
        GObject *inner = nullptr;
        g_object_get(at, "model", &inner, nullptr);  // transfer full
        if (inner != nullptr) visit(inner);
      }
      // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_TREE_LIST_MODEL() expansion
      if (GTK_IS_TREE_LIST_MODEL(at)) {
        const guint n = g_list_model_get_n_items(G_LIST_MODEL(at));
        for (guint i = 0; i < n; i++) {
          GtkTreeListRow *row = gtk_tree_list_model_get_row(GTK_TREE_LIST_MODEL(at), i);  // full
          if (row == nullptr) continue;
          GListModel *children = gtk_tree_list_row_get_children(row);  // transfer none
          if (children != nullptr) visit(G_OBJECT(g_object_ref(children)));
          g_object_unref(row);
        }
      }
    }
    g_object_unref(at);
  }
  return found;
}

// Whether a GListStore takes `item`: GLib asserts each is of the store's item type.
inline bool store_takes(GListStore *store, gpointer item) {
  return g_type_is_a(G_OBJECT_TYPE(item), g_list_model_get_item_type(G_LIST_MODEL(store))) != FALSE;
}

// The same of each of `items` (handle_array_from_php()).
inline bool store_takes_all(GListStore *store, gpointer *items, gsize n) {
  for (gsize i = 0; i < n; i++) {
    if (!store_takes(store, items[i])) return false;
  }
  return true;
}

// Whether g_test_dbus_up() finds the dbus-daemon it spawns (G_TEST_DBUS_DAEMON, else the one on
// PATH): it asserts the spawn worked and ended the process where there is none (Windows).
inline bool test_dbus_daemon_found() {
  const char *daemon = g_getenv("G_TEST_DBUS_DAEMON");
  gchar *path = g_find_program_in_path(daemon != nullptr ? daemon : "dbus-daemon");
  const bool found = path != nullptr;
  g_free(path);
  return found;
}

// A flags value must be a combination of the type's own bits: GLib otherwise rejects the
// whole assignment with a CRITICAL and carries on with the default, telling PHP nothing.
inline bool check_flags(GType type, zend_long bits, uint32_t arg) {
  gpointer peeked = g_type_class_peek(type);  // as in check_enum_member()
  auto *klass = static_cast<GFlagsClass *>(peeked != nullptr ? peeked : g_type_class_ref(type));
  const guint mask = klass->mask;
  if (peeked == nullptr) g_type_class_unref(klass);
  if (bits >= 0 && (static_cast<guint64>(bits) & ~static_cast<guint64>(mask)) == 0) {
    return true;
  }
  if (arg != 0) {
    zend_argument_value_error(arg,
                              "must be a combination of %s (mask 0x%x), " ZEND_LONG_FMT " given",
                              g_type_name(type), mask, bits);
  } else {
    zend_value_error("%s: invalid flags value " ZEND_LONG_FMT " (mask 0x%x)", g_type_name(type),
                     bits, mask);
  }
  return false;
}
// A constructor or factory that got NULL without a GError (usually a g_return_val_if_fail()
// inside GTK): an Error naming the method and `what` it could not create. GTK's own diagnostic,
// when it gave one, takes its own way (core/diagnostics); defined in core/gerror.cpp.
void throw_refused(const char *what);

}  // namespace phpgtk

// `const char *` that may be NULL (transfer none) -> ?string.
#define PHPGTK_RETURN_STRING_OR_NULL(expr)   \
  do {                                       \
    const char *phpgtk_s_ = (expr);          \
    if (phpgtk_s_ == nullptr) RETURN_NULL(); \
    RETURN_STRING(phpgtk_s_);                \
  } while (0)
