// The C++/PHP exception boundary.
//
// A PHP throwable must never unwind across GLib's C frames (signal emission,
// the main loop), and Zend refuses to run PHP code while an exception is
// pending. Every trampoline that calls into PHP therefore ends with
// report_pending_exception(origin), which implements the two policies of
// Gtk4\ExceptionMode:
//
//   Log      take the Throwable out of the engine, hand it to the handler
//            installed with Gtk::set_exception_handler() (else an E_WARNING through
//            core/diagnostics),
//            and let GTK continue as if nothing happened.
//   Rethrow  call the handler too (for observability), then leave the Throwable
//            pending in the engine and quit every running main loop. Zend then
//            skips all further PHP callbacks of the emission (zend_call_function
//            is a no-op while an exception is pending) and the Throwable
//            propagates from whatever PHP call triggered the C code - the
//            emitting method, or GMainLoop::run() / GtkApplication::run().
//
//            Leaving it pending is only safe when that PHP call is the next
//            thing to return. Inside an *unregistered* nested loop (GTK
//            iterating the context itself, or GLib::main_context_iteration())
//            the quit cannot take effect yet, and C code would keep running with
//            an exception pending. The Throwable is then PARKED instead: taken
//            out of the engine, GTK continues normally (handlers keep running so
//            the inner loop can finish), and it is rethrown by the next
//            loop-driving call that returns to PHP - run(), or
//            main_context_iteration(). A second Throwable raised while one is
//            parked is chained onto it as `previous`. Whatever is still parked at
//            request shutdown goes to the handler / an E_WARNING, never nowhere.
//
// exit() - and a fatal error that unwinds like one, an exhausted memory limit or a
// gtk4.diagnostics=fatal report - is
// neither mode's business: the engine carries it in EG(exception) as an internal
// object that is no Throwable, and the script is ending. It goes the Rethrow way in
// both modes (pending or parked, the loops quit) without the handler or a warning,
// and nothing replaces it on the way; an exit() in the exception handler itself is
// the same exit. Reported like a Throwable it used to be a
// warning and an application that went on - or, after the memory limit, a main
// loop that ran on with a PHP that could no longer run anything.
// A Fiber that is dropped while suspended is unwound by such an exit too: it ends that fiber
// only, so just the loops it runs itself quit, and it is never parked.
//
// Once the script is over there is no PHP frame to return to, and Zend ends the process over a
// Throwable that leaves a call into PHP: core/teardown.h enter_script_end().
#pragma once
#include "php_gtk4.h"

namespace phpgtk {

enum class ExceptionMode : zend_long { Log = 0, Rethrow = 1 };
extern zend_class_entry *ce_ExceptionMode;  // the PHP enum, set in MINIT

void set_exception_handler(zval *handler);  // ADDREF'd copy, nullptr clears
// Whether a handler is installed (inspects the slot only - never calls into PHP).
bool has_exception_handler();
// Gtk::set_exception_mode() / get_exception_mode(): the Log-or-Rethrow policy of this request.
void set_exception_mode(ExceptionMode mode);
// The mode in force for this request.
ExceptionMode exception_mode();
void exception_state_shutdown();  // RSHUTDOWN

// If EG(exception) is set: apply the policy above and return true.
// Log mode guarantees no exception is pending afterwards - but for an exit.
bool report_pending_exception(const char *origin);

// Boundary of a loop-driving call (run(), main_context_iteration()): hand a parked
// Throwable back to the engine. True if one was rethrown (caller RETURN_THROWS()).
bool rethrow_parked_exception();

// A vfunc thunk entered while a Throwable is pending (GTK calling back during an unwind): Zend runs
// no PHP then, so the thunk sets it aside for the call and puts it back afterwards, as the previous
// of whatever the call threw - step for step what Zend does around a __destruct()
// (zend_objects_destroy_object), the executing frame's opline included. PHP 8.6 removed
// zend_exception_save()/zend_exception_restore(), which did the exception half of it through
// EG(prev_exception). Not the parking above: this one lives for one call, on the C stack.
// The struct holds the engine's reference to the Throwable until it is put back, exactly once.
struct SetAsideException {
  zend_object *exception;
  const zend_op *opline_before_exception;
};
// Before the call: EG(exception) taken out of the engine.
[[nodiscard]] SetAsideException set_aside_exception();
// After it: pending again, or the previous of whatever the call threw.
void put_back_exception(SetAsideException set_aside);

// Every call of a PHP function from C (a signal closure, a callback, a vfunc thunk, the exception
// handler) goes through call_php(). An engine fatal inside the call (a bailout: a compile error,
// the time limit) would longjmp across the GLib frames between this call and the PHP that drove
// GTK, and leave GLib's state behind (an emission on the stack, a loop that runs, a frozen notify
// queue). It is caught here and goes on as the exit it stands for, exit code 255 (see exit()
// above): the call returns to its C caller, the loops quit, and the exit unwinds the PHP frames
// above. The VM's stack and frame are put back as they were before the call, as a Fiber switch does
// - engine internals, re-check them on every PHP minor (docs/DESIGN.md). Each one it catches counts
// in GTK4_G(fatals). A bailout out of PHP that ran outside call_php() further down (a __destruct()
// between two GLib frames, see calls_from_c) is no such call's: it goes on to the engine.
void run_php(void (*call)(void *), void *data);
// call_php([&] { zend_call_...(...); }): the call, through run_php(). By value: the lambda holds
// references only.
template <class Call>
void call_php(Call call) {
  run_php([](void *c) { (*static_cast<Call *>(c))(); }, &call);
}

}  // namespace phpgtk
