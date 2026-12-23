// GLib/GTK diagnostics as PHP errors.
//
// GLib reports a caller's mistake by logging: g_return_if_fail() is a g_critical(), and
// GTK uses it for every precondition it refuses. When PHP is the caller that is a PHP
// programming error, and stderr is the wrong place for it - no file/line, no
// error_reporting, no set_error_handler, no error_log, and gone entirely when the
// process's stderr is redirected.
//
// Reporting cannot happen where the message arrives. The GLib writer runs inside
// arbitrary GTK frames, and zend_error() there would either run a user error handler
// (which may throw, leaving EG(exception) set as we return into GTK - the one thing
// error.h forbids) or bail out by longjmp across GTK's frames. So the writer only
// *records* - no PHP runs in it - and sets EG(vm_interrupt). The VM then calls our
// zend_interrupt_function at its next safe point, which the engine documents as "the
// loop header, user function entry, and after internal function calls" (Zend/zend.h):
// for a message raised inside a method that is the PHP line which called it, so the
// report keeps its attribution while running where PHP may safely throw. A fatal one still does
// not bail out there: under run() GLib's frames are below the safe point, so it ends the script by
// an unwind exit, as exit() does (diagnostics_flush()).
//
// Each message also carries the file/line PHP was executing when it arrived, so one
// recorded with no PHP on the stack (GTK's main loop between callbacks) still names
// something useful whenever it is finally reported.
//
// While an exception is in flight zend_error() runs no user error handler (set_error_handler(),
// PHPUnit's): a report then would be lost. It waits for the next safe point without one - after
// the catch, or where PHP reports the uncaught exception - except a fatal one, which runs no
// handler anyway and goes at once (diagnostics_flush()).
#pragma once
#include "php_gtk4.h"

namespace phpgtk {

// gtk4.diagnostics: what a GLib message becomes.
//
//   Warning  (default) CRITICAL and WARNING -> E_WARNING. A GLib CRITICAL says the script did
//                      something GTK refuses, not that the process is unusable: GTK
//                      returns and carries on, so ending a desktop application over
//                      it would lose more than it reports. It is also the only level
//                      set_error_handler() can reach.
//   Fatal              CRITICAL -> E_ERROR, WARNING -> E_WARNING. Development and CI,
//                      where an unguarded boundary should stop the run: the E_ERROR ends
//                      the script like exit() (diagnostics_flush()).
//   Stderr             GLib's own writer, unchanged
//   Off                dropped (GLib's: php-gtk4's own diagnostic() is still an E_WARNING)
//
// G_LOG_LEVEL_MESSAGE is GTK advising rather than refusing, and becomes an E_NOTICE in both
// reporting modes. INFO and DEBUG are left to GLib, which honours G_MESSAGES_DEBUG.
enum class DiagnosticsMode : zend_long { Fatal = 0, Warning = 1, Stderr = 2, Off = 3 };

// Parse an ini value. False (leaving *out alone) on an unknown name. The empty string is Off,
// because that is what PHP's ini scanner makes of `off` in a php.ini or a -d.
bool diagnostics_mode_from_name(const char *name, size_t len, DiagnosticsMode *out);

void diagnostics_minit();         // install the GLib writer, chain zend_interrupt_function
void diagnostics_mshutdown();     // unchain: the module is shut down
void diagnostics_request_init();  // claim this thread as the one messages belong to
// report whatever never reached a safe point, and what a throwing error handler left
void diagnostics_request_shutdown();

// Whether this thread runs a PHP request (between RINIT and RSHUTDOWN). GLib calls some handlers
// on a thread of its own (a GDBusAuthObserver while new_for_address() authenticates): PHP must
// not run there - under ZTS not even EG() is valid - so every entry into PHP from GLib asks first.
bool on_request_thread();
// Say on stderr, through GLib's own writer (safe from any thread), that `type`::`what` (type may
// be null) was called off the request thread and that its PHP code did not run.
void refuse_foreign_thread(const char *type, const char *what);

// While one is alive, GLib's messages on this thread are dropped, except one GLib aborts on. Only
// for a probe GTK answers by complaining - gtk_text_iter_get_buffer() on a stale iterator warns and
// returns NULL - whose answer the caller turns into a PHP error of its own, so the warning would
// only say it twice.
class QuietProbe {
 public:
  QuietProbe();
  ~QuietProbe();
  QuietProbe(const QuietProbe &) = delete;
  QuietProbe &operator=(const QuietProbe &) = delete;
  QuietProbe(QuietProbe &&) = delete;
  QuietProbe &operator=(QuietProbe &&) = delete;

 private:
  bool outer;
};

// The buffer of the boxed GtkTextIter the GValue `iter` holds, nullptr when it holds none or a
// stale one - the probe QuietProbe exists for (emit()'s iterator rules, EMIT_GUARDS in
// gen/gir/config.php).
GtkTextBuffer *text_iter_buffer(const GValue *iter);
// The buffer of `iter` itself, nullptr for none or a stale one.
GtkTextBuffer *text_iter_buffer(const GtkTextIter *iter);
// A method's GtkTextIter argument (`iter`, null for a nullable one not given): false with a
// ValueError on argument `arg` when it is stale or not one of `buffer`, called `of` there
// (ITER_BUFFERS in gen/gir/config.php). A null `buffer` asks only for a current one.
bool check_text_iter(gconstpointer iter, GtkTextBuffer *buffer, const char *of, uint32_t arg);
// The iterator a GtkTextIter method is called on: false with a LogicException when it is stale.
bool check_text_iter_self(const GtkTextIter *self, const char *method);
// After PHP ran with `handle`, a copy of GTK's own iterator `iter`: when the text changed meanwhile
// (`iter` is stale) or `out` (GTK reads the answer from it), `iter` becomes what PHP left in the
// handle, if that is a current iterator of `buffer`. GTK's own handlers leave a valid one behind.
void text_iter_back(GtkTextIter *iter, zval *handle, GtkTextBuffer *buffer, bool out = false);

// php-gtk4's own diagnostics. An E_WARNING in every mode but stderr (`off` included), never
// fatal: ExceptionMode::Log
// promises GTK keeps running, and its report must not be what stops it.
void diagnostic(const char *format, ...) G_GNUC_PRINTF(1, 2);

// Report what is recorded, in order; what cannot go now (an exception in flight, a handler that
// threw) waits for the next safe point. This is the interrupt handler; calling it anywhere else is
// only safe where PHP itself may run.
void diagnostics_flush();

}  // namespace phpgtk
