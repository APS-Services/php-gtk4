// Gtk4\Gtk: static entry points (init, exception handler / mode).
#include "php_gtk4.h"
#include "core/error.h"
#include "core/globals.h"
#include "core/mainloop.h"
#include "core/object.h"

#include <cstring>
#include <string>

using namespace phpgtk;

/**
 * static Gtk4\Gtk::init(): bool
 *
 * Initialise GTK (gtk_init_check). Returns false if no display is available; building a widget
 * then throws \Error.
 */
ZEND_METHOD(Gtk4_Gtk, init) {
  ZEND_PARSE_PARAMETERS_NONE();
  if (!assert_gui_thread("Gtk::init()")) RETURN_THROWS();
  const bool ok = gtk_init_check();
  if (ok) record_gui_thread();
  RETURN_BOOL(ok);
}

/**
 * static Gtk4\Gtk::get_major_version(): int
 *
 * The major version of the GTK library in use - 4 here (gtk_get_major_version).
 */
ZEND_METHOD(Gtk4_Gtk, get_major_version) {
  ZEND_PARSE_PARAMETERS_NONE();
  RETURN_LONG(gtk_get_major_version());
}

/**
 * static Gtk4\Gtk::get_minor_version(): int
 *
 * The minor version of the GTK library in use (gtk_get_minor_version).
 */
ZEND_METHOD(Gtk4_Gtk, get_minor_version) {
  ZEND_PARSE_PARAMETERS_NONE();
  RETURN_LONG(gtk_get_minor_version());
}

/**
 * static Gtk4\Gtk::get_micro_version(): int
 *
 * The micro version of the GTK library in use (gtk_get_micro_version).
 */
ZEND_METHOD(Gtk4_Gtk, get_micro_version) {
  ZEND_PARSE_PARAMETERS_NONE();
  RETURN_LONG(gtk_get_micro_version());
}

/**
 * static Gtk4\Gtk::check_version(int $required_major, int $required_minor, int $required_micro):
 * ?string
 *
 * Null when the GTK in use is compatible with the given version, otherwise a string saying how it
 * is not (gtk_check_version): older than what was asked for, or a different major version, which
 * is not binary compatible either way.
 */
ZEND_METHOD(Gtk4_Gtk, check_version) {
  zend_long required_major;
  zend_long required_minor;
  zend_long required_micro;
  ZEND_PARSE_PARAMETERS_START(3, 3)
  Z_PARAM_LONG(required_major)
  Z_PARAM_LONG(required_minor)
  Z_PARAM_LONG(required_micro)
  ZEND_PARSE_PARAMETERS_END();
  if (!check_range<guint>(required_major, 1)) RETURN_THROWS();
  if (!check_range<guint>(required_minor, 2)) RETURN_THROWS();
  if (!check_range<guint>(required_micro, 3)) RETURN_THROWS();
  const char *mismatch =
      gtk_check_version(static_cast<guint>(required_major), static_cast<guint>(required_minor),
                        static_cast<guint>(required_micro));
  PHPGTK_RETURN_STRING_OR_NULL(mismatch);
}

/**
 * static Gtk4\Gtk::set_exception_handler(?callable $handler): void
 *
 * Install (or with null, remove) the callable that receives exceptions thrown inside signal
 * handlers and other callbacks. Signature: `function (\Throwable $exception, string $origin):
 * void`; $origin is the signal name, or the installing method for non-signal callbacks. Called in
 * both exception modes, before a rethrow.
 */
ZEND_METHOD(Gtk4_Gtk, set_exception_handler) {
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_FUNC_OR_NULL(fci, fcc)
  ZEND_PARSE_PARAMETERS_END();
  set_exception_handler(ZEND_FCI_INITIALIZED(fci) ? &fci.function_name : nullptr);
}

/**
 * static Gtk4\Gtk::set_exception_mode(ExceptionMode $mode): void
 *
 * What a Throwable escaping a handler does: `Log` (report, GTK continues) or `Rethrow` (stop
 * loops, propagate).
 */
ZEND_METHOD(Gtk4_Gtk, set_exception_mode) {
  zval *mode;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS(mode, ce_ExceptionMode)
  ZEND_PARSE_PARAMETERS_END();
  const zval *value = zend_enum_fetch_case_value(Z_OBJ_P(mode));
  set_exception_mode(static_cast<ExceptionMode>(Z_LVAL_P(value)));
}

/**
 * static Gtk4\Gtk::get_exception_mode(): ExceptionMode
 *
 * The current mode; `Log` by default.
 */
ZEND_METHOD(Gtk4_Gtk, get_exception_mode) {
  ZEND_PARSE_PARAMETERS_NONE();
  const char *name = exception_mode() == ExceptionMode::Rethrow ? "Rethrow" : "Log";
  zend_object *c = zend_enum_get_case_cstr(ce_ExceptionMode, name);
  RETURN_OBJ_COPY(c);
}

/**
 * static Gtk4\Gtk::add_provider_for_display(GdkDisplay $display, GtkStyleProvider $provider, int
 * $priority = GtkStyleProviderPriority::APPLICATION): void
 *
 * Add a style provider (a {@see GtkCssProvider}) to every widget on $display
 * (gtk_style_context_add_provider_for_display - the function outlived the GtkStyleContext class it
 * is named after).
 */
ZEND_METHOD(Gtk4_Gtk, add_provider_for_display) {
  zval *display = nullptr;
  zval *provider = nullptr;
  zend_long priority = GTK_STYLE_PROVIDER_PRIORITY_APPLICATION;
  ZEND_PARSE_PARAMETERS_START(2, 3)
  Z_PARAM_OBJECT_OF_CLASS(display, class_for_gtype(GDK_TYPE_DISPLAY))
  Z_PARAM_OBJECT_OF_CLASS(provider, class_for_gtype(GTK_TYPE_STYLE_PROVIDER))
  Z_PARAM_OPTIONAL
  Z_PARAM_LONG(priority)
  ZEND_PARSE_PARAMETERS_END();
  if (priority < 0) {
    zend_argument_value_error(3, "must be greater than or equal to 0");
    RETURN_THROWS();
  }
  GObject *display_o = unwrap(display, GDK_TYPE_DISPLAY);
  if (display_o == nullptr) RETURN_THROWS();
  GObject *provider_o = unwrap(provider, GTK_TYPE_STYLE_PROVIDER);
  if (provider_o == nullptr) RETURN_THROWS();
  gtk_style_context_add_provider_for_display(GDK_DISPLAY(display_o), GTK_STYLE_PROVIDER(provider_o),
                                             static_cast<guint>(priority));
}

/**
 * static Gtk4\Gtk::remove_provider_for_display(GdkDisplay $display, GtkStyleProvider $provider):
 * void
 *
 * Detach a provider added with {@see add_provider_for_display()}; unknown providers are ignored.
 */
ZEND_METHOD(Gtk4_Gtk, remove_provider_for_display) {
  zval *display = nullptr;
  zval *provider = nullptr;
  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_OBJECT_OF_CLASS(display, class_for_gtype(GDK_TYPE_DISPLAY))
  Z_PARAM_OBJECT_OF_CLASS(provider, class_for_gtype(GTK_TYPE_STYLE_PROVIDER))
  ZEND_PARSE_PARAMETERS_END();
  GObject *display_o = unwrap(display, GDK_TYPE_DISPLAY);
  if (display_o == nullptr) RETURN_THROWS();
  GObject *provider_o = unwrap(provider, GTK_TYPE_STYLE_PROVIDER);
  if (provider_o == nullptr) RETURN_THROWS();
  gtk_style_context_remove_provider_for_display(GDK_DISPLAY(display_o),
                                                GTK_STYLE_PROVIDER(provider_o));
}

/**
 * static Gtk4\Gtk::testing_iterate_nested(int $iterations): void
 *
 * A test hook, not part of the supported surface: iterate the default context $iterations times
 * from C, blocking each time, the way GTK does inside DnD or a portal call. Deliberately *not* a
 * rethrow boundary - a Throwable parked in {@see ExceptionMode::Rethrow} surfaces from the
 * enclosing run(), as it would then.
 */
ZEND_METHOD(Gtk4_Gtk, testing_iterate_nested) {
  zend_long iterations;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_LONG(iterations)
  ZEND_PARSE_PARAMETERS_END();
  if (iterations < 0) {
    zend_argument_value_error(1, "must be greater than or equal to 0");
    RETURN_THROWS();
  }
  // C-driven nesting: no PHP boundary in between, so a parked Throwable stays parked and
  // a pending one (no registered loop) simply propagates when this call returns.
  for (zend_long i = 0; i < iterations && EG(exception) == nullptr; i++) {
    g_main_context_iteration(nullptr, TRUE);
  }
}

/**
 * static Gtk4\Gtk::testing_run_dispose(GtkWidget $object): void
 *
 * A test hook, not part of the supported surface: run `g_object_run_dispose()` on $object from C
 * while PHP still holds it, the way GTK guts a widget that a C owner destroys. The handle turns
 * *disposed*: method calls and passing it as an argument throw an `Error` from then on.
 */
ZEND_METHOD(Gtk4_Gtk, testing_run_dispose) {
  zval *object;
  ZEND_PARSE_PARAMETERS_START(1, 1)
  Z_PARAM_OBJECT_OF_CLASS(object, class_for_gtype(GTK_TYPE_WIDGET))
  ZEND_PARSE_PARAMETERS_END();
  // Widgets only: disposing a GdkDisplay, GtkSettings or GtkApplication from here gutted a
  // singleton GTK goes on using, and the next `new GtkWindow()` was a SIGSEGV.
  GObject *obj = unwrap(object, GTK_TYPE_WIDGET);
  if (obj == nullptr) RETURN_THROWS();
  g_object_run_dispose(obj);
}
