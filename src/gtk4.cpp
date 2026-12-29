// Module entry for the gtk4 extension.
#include "php_gtk4.h"
#include "classes.h"
#include "core/boxed.h"
#include "core/diagnostics.h"
#include "core/enums.h"
#include "core/fundamental.h"
#include "core/gerror.h"
#include "core/error.h"
#include "core/globals.h"
#include "core/mainloop.h"
#include "core/object.h"
#include "core/phpvalue.h"
#include "core/subtype.h"
#include "core/teardown.h"
#include <Zend/zend_modules.h>
#include <main/SAPI.h>

#ifdef _WIN32
#include <windows.h>
#else
#include <dlfcn.h>
#endif

#include <new>
#include <string>

// Generated from src/gtk4.stub.php by gen/gen_stub.php. Included exactly
// once with the method tables; other TUs only need the ZEND_METHOD prototypes
// (the header is guarded for that).
#include "gtk4_arginfo.h"
// Generated classes: interface-method prototypes first (the MALIAS entries need them), then
// the per-namespace arginfo of src/<Ns>/<Ns>.stub.php.
#include "gen_prototypes.h"
#include "gen_arginfo.h"
// ...and the MINIT block of every conditional namespace, one function per feature: a build
// without the feature compiles none of it, and MINIT keeps its size.
#include "gen_minit_defs.inc"

ZEND_DECLARE_MODULE_GLOBALS(gtk4)

// Per-thread globals. ZTS hands us zeroed storage per thread: construct the C++ members in
// place. NTS: the struct is a real C++ global, already constructed (and destroyed at exit).
static PHP_GINIT_FUNCTION(gtk4) {
#ifdef ZTS
  new (gtk4_globals) zend_gtk4_globals{};
#endif
  ZVAL_UNDEF(&gtk4_globals->exception_handler);
  ZVAL_UNDEF(&gtk4_globals->parked_exception);
  ZVAL_UNDEF(&gtk4_globals->shutdown_exception);
  gtk4_globals->exception_mode = phpgtk::ExceptionMode::Log;
}

// ZTS: destroy the C++ members (RSHUTDOWN has already released every zval they held).
static PHP_GSHUTDOWN_FUNCTION(gtk4) {
#ifdef ZTS
  gtk4_globals->~zend_gtk4_globals();
#else
  (void)gtk4_globals;
#endif
}

// gtk4.diagnostics: map the name to the mode the writer reads (src/core/diagnostics.h).
// Rejecting an unknown value makes a typo a startup error rather than a silent default; the
// empty string is not one, it is what PHP's ini scanner makes of `off`.
static PHP_INI_MH(on_update_diagnostics) {
  phpgtk::DiagnosticsMode mode{};
  if (new_value == nullptr ||
      !phpgtk::diagnostics_mode_from_name(ZSTR_VAL(new_value), ZSTR_LEN(new_value), &mode)) {
    return FAILURE;
  }
  GTK4_G(diagnostics_mode) = mode;
  return SUCCESS;
}

PHP_INI_BEGIN()
PHP_INI_ENTRY("gtk4.features", PHPGTK_BUILD_FEATURES, PHP_INI_SYSTEM, nullptr)
PHP_INI_ENTRY("gtk4.diagnostics", "warning", PHP_INI_ALL, on_update_diagnostics)
PHP_INI_END()

// CLI only (docs/DESIGN.md): one script per process. Under a server SAPI the process outlives
// the request, and what the binding leaves process-wide - GLib's log writer, the chained
// zend_interrupt_function, GTK itself - assumes it does not. phpdbg runs a script from the command
// line too. Process-wide on purpose: MINIT decides it once for the process.
static bool module_active = false;

// Neither GTK nor this module may be unloaded from a process, and PHP unloads every extension at
// its end. GTK registers GTypes and atexit handlers and starts threads that outlive the script:
// gtk_init() the fontconfig warm-up, a window on Windows GIO's look through the registry. Those
// threads call back into this module: GLib's log writer is ours (core/diagnostics), and GLib offers
// no way to take it back. On Windows one script in ten that showed a window ended with an access
// violation in the unmapped writer. So the module is pinned for the life of the process, and with
// it all it links to.
static void pin_module() {
#ifdef _WIN32
  HMODULE module = nullptr;
  // GetModuleHandleEx wants an LPCSTR
  (void)GetModuleHandleExA(GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS | GET_MODULE_HANDLE_EX_FLAG_PIN,
                           reinterpret_cast<LPCSTR>(&module_active), &module);
#else
  Dl_info info{};
  if (dladdr(&module_active, &info) != 0 && info.dli_fname != nullptr) {
    // glibc applies the flag to the mapping that is already there
    void *handle = dlopen(info.dli_fname, RTLD_NOW | RTLD_NOLOAD | RTLD_NODELETE);
    (void)handle;  // deliberately leaked: the reference is the point
  }
#endif
}

// The process that loaded the module (wait_for_font_thread()); process-wide on purpose, it is what
// fork() changes. int: getpid() on POSIX, _getpid() on Windows (php.h maps it) both return one.
static int module_pid = 0;

// Module init: ini entries, constants, handlers, class registration (parents first).
static PHP_MINIT_FUNCTION(gtk4) {
  REGISTER_INI_ENTRIES();
  phpgtk::build_info_minit(type, module_number);  // gtk4.build_info
  // Not FAILURE: PHP ends the whole process on a module that fails to start, so a web server
  // with the extension enabled for every SAPI (phpenmod's default) would not start at all.
  if (strcmp(sapi_module.name, "cli") != 0 && strcmp(sapi_module.name, "phpdbg") != 0) {
    // E_CORE_WARNING: error_reporting does not filter it, whatever the server sets
    php_error_docref(nullptr, E_CORE_WARNING,
                     "php-gtk4 runs only under the CLI (php script.php), not the %s SAPI; the "
                     "extension stays inactive and registers no classes or constants",
                     sapi_module.name);
    return SUCCESS;
  }
  module_active = true;
  pin_module();
  module_pid = getpid();
  phpgtk::diagnostics_minit();           // before anything can log
  register_gtk4_symbols(module_number);  // Gtk4\VERSION, BUILD_INFO, FEATURES
  phpgtk::object_handlers_init();
  phpgtk::boxed_handlers_init();
  phpgtk::fundamental_handlers_init();

  // Hand-written classes first (src/gtk4.stub.php), three registration shapes only:
  //   register_class("GType", register_class_Gtk4_X(parent...), G_TYPE_X)  GObject handles
  //   register_X(register_class_Gtk4_X())                                    classes.h hooks
  //   register_enum/flags(G_TYPE_X, register_class_Gtk4_X())                 enums
  // register_class() installs create_object before subclasses inherit it and
  // records the GType name -> class mapping used by wrap().
  zend_class_entry *ce_GObject = register_class_Gtk4_GObject();
  phpgtk::register_class("GObject", ce_GObject, G_TYPE_OBJECT);
  phpgtk::ce_ExceptionMode = register_class_Gtk4_ExceptionMode();
  register_class_Gtk4_Gtk();
  register_class_Gtk4_GLib();
  phpgtk::register_GMainLoop(register_class_Gtk4_GMainLoop());
  phpgtk::register_GVariant(register_class_Gtk4_GVariant());
  phpgtk::register_GdkRGBA(register_class_Gtk4_GdkRGBA());
  phpgtk::register_GdkRectangle(register_class_Gtk4_GdkRectangle());
  phpgtk::register_GskRoundedRect(register_class_Gtk4_GskRoundedRect());
  phpgtk::register_PangoRectangle(register_class_Gtk4_PangoRectangle());
  phpgtk::register_GParamSpec(register_class_Gtk4_GParamSpec());
  phpgtk::ce_GError = register_class_Gtk4_GError(spl_ce_RuntimeException);
  phpgtk::register_class("PhpValue", register_class_Gtk4_PhpValue(ce_GObject), PHP_TYPE_VALUE);
  phpgtk::register_CairoContext(register_class_Gtk4_CairoContext());
  phpgtk::register_CairoSurface(register_class_Gtk4_CairoSurface());
  phpgtk::register_GtkCssSection(register_class_Gtk4_GtkCssSection());
  // GdkEvent and the subtypes with getters of their own; the rest (motion, delete, ...) resolve
  // to GdkEvent through the registry's parent walk.
  zend_class_entry *ce_GdkEvent = register_class_Gtk4_GdkEvent();
  phpgtk::register_GdkEvent(GDK_TYPE_EVENT, ce_GdkEvent);
  phpgtk::register_GdkEvent(GDK_TYPE_KEY_EVENT, register_class_Gtk4_GdkKeyEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_BUTTON_EVENT, register_class_Gtk4_GdkButtonEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_SCROLL_EVENT, register_class_Gtk4_GdkScrollEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_CROSSING_EVENT,
                            register_class_Gtk4_GdkCrossingEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_FOCUS_EVENT, register_class_Gtk4_GdkFocusEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_TOUCH_EVENT, register_class_Gtk4_GdkTouchEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_TOUCHPAD_EVENT,
                            register_class_Gtk4_GdkTouchpadEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_PAD_EVENT, register_class_Gtk4_GdkPadEvent(ce_GdkEvent));
  phpgtk::register_GdkEvent(GDK_TYPE_GRAB_BROKEN_EVENT,
                            register_class_Gtk4_GdkGrabBrokenEvent(ce_GdkEvent));
  phpgtk::register_GdkEventSequence(register_class_Gtk4_GdkEventSequence());
  register_class_Gtk4_GtkStyleProviderPriority();
  phpgtk::register_flags(G_TYPE_IO_CONDITION, register_class_Gtk4_GIOCondition());
  // Generated classes (gen/gir.php): enums first, then interfaces and classes parents first;
  // a conditional namespace registers from its own function in gen_minit_defs.inc.
#include "gen_minit.inc"

  // GLib's D-Bus worker thread refs the connection for every message it moves, and refs a
  // proxy and an invocation while it serves them: a handle on one holds a plain reference,
  // never a toggle ref, whose notify would run on that thread (core/object.h). The asynchronous
  // new_for_address() authenticates on a worker too and drops the observer's reference there.
  phpgtk::object_threaded_type(G_TYPE_DBUS_AUTH_OBSERVER);
  phpgtk::object_threaded_type(G_TYPE_DBUS_CONNECTION);
  phpgtk::object_threaded_type(G_TYPE_DBUS_PROXY);
  phpgtk::object_threaded_type(G_TYPE_DBUS_METHOD_INVOCATION);
  phpgtk::label_primary_claim_minit();  // a label that goes gives its primary selection up
  phpgtk::fibers_minit();               // Fiber::suspend() where GLib cannot follow it

  // dl() registers the classes at runtime, where OPcache leaves the enum case names un-interned.
  if (type == MODULE_TEMPORARY) phpgtk::enums_hold_case_names(module_number);
  // every enum and flags class is registered now (and under dl() holds its case names, which a
  // failed check would otherwise free at unload)
  phpgtk::enums_verify();

  // libgtk-3 and libgtk-4 export the same C symbols; whichever loaded first
  // wins symbol resolution, so with php-gtk3 present every gtk4 call silently
  // lands in GTK 3. PHP names are namespaced and do not clash - warn anyway.
  if (zend_hash_str_exists(&module_registry, "gtk3", sizeof("gtk3") - 1)) {
    php_error_docref(nullptr, E_WARNING,
                     "extension 'gtk3' is also loaded. libgtk-3 and libgtk-4 cannot share a "
                     "process (identical C symbols); gtk4 calls will misbehave. Load only one "
                     "of them (e.g. bin/php-gtk4, or php -n -dextension=gtk4).");
  }
  return SUCCESS;
}

// Pango loads the fontconfig configuration on a thread of its own, started with the first font
// map - gtk_init() makes one, also when it fails for want of a display. The PHP CLI frees its
// copy of the environment as it exits, after MSHUTDOWN, and a thread still inside FcInit() then
// reads freed memory in getenv(): a SIGSEGV after a short script, more often on a cold font
// cache. Listing the families waits for that load (pango's wait_for_fc_init()); without GTK
// there is no such thread. Nor in a child fork()ed while it ran: the child inherits Pango's
// "loading" state but not the thread, and would wait forever. The process that loaded the
// module is the one whose thread it is.
// shortcut: a child that forks before any GTK call and starts GTK itself skips the wait too (the
// old exit race, no hang); record the pid at gtk_init() if that pattern shows up.
static void wait_for_font_thread() {
  if (gtk_is_initialized() == FALSE || getpid() != module_pid) return;
  PangoFontFamily **families = nullptr;
  int count = 0;
  pango_font_map_list_families(pango_cairo_font_map_get_default(), &families, &count);
  g_free(static_cast<void *>(families));  // the array; the families belong to the map
}

// Module shutdown.
static PHP_MSHUTDOWN_FUNCTION(gtk4) {
  if (module_active) {
    wait_for_font_thread();
    phpgtk::label_primary_claim_mshutdown();
    phpgtk::fibers_mshutdown();
    phpgtk::diagnostics_mshutdown();  // the engine must not call into it any more
  }
  UNREGISTER_INI_ENTRIES();
  return SUCCESS;
}

// Request init: claim the request thread for diagnostics, reset the per-request object state.
static PHP_RINIT_FUNCTION(gtk4) {
  if (!module_active) return SUCCESS;
  phpgtk::diagnostics_request_init();
  phpgtk::object_request_init();
  return SUCCESS;
}

// Request shutdown: tear down callables before Zend goes away, reset the exception state.
static PHP_RSHUTDOWN_FUNCTION(gtk4) {
  if (!module_active) return SUCCESS;
  const bool script_end = phpgtk::enter_script_end();
  phpgtk::set_exception_mode(phpgtk::ExceptionMode::Log);  // nothing is left to rethrow to
  phpgtk::teardown_request();      // before anything that holds callables could finalize later
  GTK4_G(busy_objects).clear();    // a fatal error's longjmp skipped the BusyRuns that held them
  GTK4_G(model_handlers).clear();  // and the items-changed handlers it cut short
  GTK4_G(own_looks).clear();       // and the OwnLooks
  GTK4_G(preflights).clear();      // and the Preflights
  phpgtk::phpvalue_request_shutdown();
  phpgtk::subtype_request_shutdown();
  // Only these two survive a bailout: they call PHP directly. call_php() catches one out of PHP
  // that C called; one it does not (a __destruct() between GLib frames) left GLib inside that call
  // (survive_bailouts()), the engine's _exit(1) is the safer end there.
  phpgtk::survive_bailouts(phpgtk::exception_state_shutdown);
  phpgtk::survive_bailouts(phpgtk::diagnostics_request_shutdown);  // last: the above can report
  phpgtk::leave_script_end(script_end);
  return SUCCESS;
}

// phpinfo() section.
static PHP_MINFO_FUNCTION(gtk4) {
  php_info_print_table_start();
  php_info_print_table_row(
      2, "gtk4 support",
      module_active ? "enabled" : "inactive (CLI only, see the startup warning)");
  php_info_print_table_row(2, "version", PHP_GTK4_VERSION);
  php_info_print_table_row(2, "build", PHPGTK_BUILD_INFO);
  php_info_print_table_row(2, "features", PHPGTK_BUILD_FEATURES);
  php_info_print_table_row(2, "gtk (compiled)",
                           G_STRINGIFY(GTK_MAJOR_VERSION) "." G_STRINGIFY(
                               GTK_MINOR_VERSION) "." G_STRINGIFY(GTK_MICRO_VERSION));
  const std::string runtime = std::to_string(gtk_get_major_version()) + "." +
                              std::to_string(gtk_get_minor_version()) + "." +
                              std::to_string(gtk_get_micro_version());
  php_info_print_table_row(2, "gtk (runtime)", runtime.c_str());
  const std::string glib = std::to_string(glib_major_version) + "." +
                           std::to_string(glib_minor_version) + "." +
                           std::to_string(glib_micro_version);
  php_info_print_table_row(2, "glib (runtime)", glib.c_str());
  php_info_print_table_end();
  DISPLAY_INI_ENTRIES();
}

zend_module_entry gtk4_module_entry = {
    STANDARD_MODULE_HEADER,
    "gtk4",
    nullptr,  // no global functions - everything lives in Gtk4\ classes
    PHP_MINIT(gtk4),
    PHP_MSHUTDOWN(gtk4),
    PHP_RINIT(gtk4),
    PHP_RSHUTDOWN(gtk4),
    PHP_MINFO(gtk4),
    PHP_GTK4_VERSION,
    PHP_MODULE_GLOBALS(gtk4),
    PHP_GINIT(gtk4),
    PHP_GSHUTDOWN(gtk4),
    nullptr,  // post-deactivate
    STANDARD_MODULE_PROPERTIES_EX,
};

ZEND_GET_MODULE(gtk4)
