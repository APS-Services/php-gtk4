#include "error.h"

#include <array>

#include "globals.h"
#include "diagnostics.h"
#include "mainloop.h"

namespace phpgtk {

zend_class_entry *ce_ExceptionMode = nullptr;

// Per-request state (handler zval, parked Throwable, mode) lives in the module globals
// (core/globals.h); accessed through GTK4_G() below.

// Store (ADDREF'd) or clear the handler installed via Gtk::set_exception_handler().
void set_exception_handler(zval *h) {
  // out of the slot before it goes: its __destruct() may set another, or bail out
  zval old = GTK4_G(exception_handler);
  if (h == nullptr || Z_TYPE_P(h) == IS_NULL) {
    ZVAL_UNDEF(&GTK4_G(exception_handler));
  } else {
    ZVAL_COPY(&GTK4_G(exception_handler), h);
  }
  if (!Z_ISUNDEF(old)) zval_ptr_dtor(&old);
}

// Whether a handler is installed (inspects the slot only - never calls into PHP).
bool has_exception_handler() {
  return !Z_ISUNDEF(GTK4_G(exception_handler));
}
// Gtk::set_exception_mode().
void set_exception_mode(ExceptionMode m) {
  GTK4_G(exception_mode) = m;
}
// Current Gtk4\ExceptionMode.
ExceptionMode exception_mode() {
  return GTK4_G(exception_mode);
}

namespace {
void log_uncaught(zval *exception, const char *origin);
bool call_handler(zval *exception, const char *origin);

// exit(), and a fatal error that unwinds like one (an exhausted memory limit, a fatal diagnostic):
// the engine carries it in EG(exception) as an internal object that is no Throwable (see error.h).
bool is_exit(const zend_object *exception) {
  return zend_is_unwind_exit(exception) || zend_is_graceful_exit(exception);
}

// Whether the pending exit only ends the running fiber: PHP dropped it while it was suspended (in a
// callback, say) and unwinds it by a graceful exit of its own. exit() in one of its `finally`
// blocks is an unwind exit and ends the script.
bool fiber_unwinds() {
  return zend_is_graceful_exit(EG(exception)) && EG(active_fiber) != nullptr &&
         (EG(active_fiber)->flags & ZEND_FIBER_FLAG_DESTROYED) != 0;
}

// The Throwable in GTK4_G(shutdown_exception) to the handler, else its warning; then it goes. In
// the slot while the handler runs: a bailout call_php() does not catch (out of a __destruct())
// leaves it there (exception_state_shutdown()).
void report_at_shutdown() {
  zval *exception = &GTK4_G(shutdown_exception);
  if (!(has_exception_handler() && call_handler(exception, "request shutdown")) &&
      EG(exception) == nullptr) {
    log_uncaught(exception, "request shutdown");
  }
  zval left = *exception;
  ZVAL_UNDEF(exception);
  zval_ptr_dtor(&left);
  zend_clear_exception();  // a handler that called exit(): nothing is left to end
}

// A Throwable that will not be rethrown because the script is ending (takes the reference). The
// handler saw it when it was thrown - Rethrow mode calls it first - so it is not called again;
// without one it gets its warning. Releasing it can run PHP, a __destruct(): never call this on
// an object the engine or the parked slot still points to.
void forget_exception(zval *exception, const char *origin) {
  if (!is_exit(Z_OBJ_P(exception)) && !has_exception_handler()) log_uncaught(exception, origin);
  zval_ptr_dtor(exception);
}
}  // namespace

// RSHUTDOWN: a Throwable still pending or parked (no boundary returned to PHP) is reported, not
// dropped; then release the handler zval and reset the mode. Run again after a bailout call_php()
// does not catch (survive_bailouts()): the Throwable the handler was called about waits in its slot
// meanwhile, and gets its warning then.
void exception_state_shutdown() {
  if (!Z_ISUNDEF(GTK4_G(shutdown_exception))) {
    zval left = GTK4_G(shutdown_exception);
    ZVAL_UNDEF(&GTK4_G(shutdown_exception));
    log_uncaught(&left, "request shutdown");
    zval_ptr_dtor(&left);
  }
  // a __destruct that threw during the shutdown, or a Throwable PHP put back in Rethrow mode
  if (EG(exception) != nullptr && !is_exit(EG(exception))) {
    ZVAL_OBJ_COPY(&GTK4_G(shutdown_exception), EG(exception));
    zend_clear_exception();  // Zend would refuse to run the handler otherwise
    report_at_shutdown();
  }
  zend_clear_exception();  // an exit: nothing is left to end
  if (!Z_ISUNDEF(GTK4_G(parked_exception))) {
    // Out of the slot first: the handler runs PHP, which may reach a boundary that takes what
    // is parked.
    zval parked = GTK4_G(parked_exception);
    ZVAL_UNDEF(&GTK4_G(parked_exception));
    if (is_exit(Z_OBJ(parked))) {
      zval_ptr_dtor(&parked);
    } else {
      ZVAL_COPY_VALUE(&GTK4_G(shutdown_exception), &parked);
      report_at_shutdown();
    }
  }
  set_exception_handler(nullptr);
  GTK4_G(exception_mode) = ExceptionMode::Log;
}

namespace {

// Rethrow mode inside an unregistered nested loop: keep the Throwable (takes the
// reference) until a loop-driving call returns to PHP; a later one becomes `previous`.
void park_exception(zval *exception, const char *origin) {
  if (is_exit(Z_OBJ_P(exception))) {
    // The script ends at the next boundary whatever was parked before, and nothing is said
    // about the exit itself.
    zval displaced = GTK4_G(parked_exception);
    ZVAL_COPY_VALUE(&GTK4_G(parked_exception), exception);
    if (!Z_ISUNDEF(displaced)) forget_exception(&displaced, origin);
    return;
  }
  if (Z_ISUNDEF(GTK4_G(parked_exception))) {
    ZVAL_COPY_VALUE(&GTK4_G(parked_exception), exception);
    diagnostic(
        "php-gtk4: %s thrown in '%s' inside a nested main loop (depth %d); rethrow is "
        "deferred until control returns to PHP",
        ZSTR_VAL(Z_OBJCE_P(exception)->name), origin, g_main_depth());
    return;
  }
  if (is_exit(Z_OBJ(GTK4_G(parked_exception)))) {
    // nothing follows an exit: the handlers that keep running are only there to end the loop
    forget_exception(exception, origin);
    return;
  }
  // Appends at the end of the parked exception's previous-chain and owns the reference.
  zend_exception_set_previous(Z_OBJ(GTK4_G(parked_exception)), Z_OBJ_P(exception));
}
}  // namespace

// Boundary back to PHP: throw the parked Throwable (if any) from the calling method.
bool rethrow_parked_exception() {
  if (Z_ISUNDEF(GTK4_G(parked_exception))) return false;
  zval exception = GTK4_G(parked_exception);
  ZVAL_UNDEF(&GTK4_G(parked_exception));
  if (is_exit(Z_OBJ(exception))) {
    // No Throwable, so not for zend_throw_exception_object(): raise the engine's own again. It
    // replaces whatever is pending, as it does in zend_throw_exception_internal().
    const bool graceful = zend_is_graceful_exit(Z_OBJ(exception));
    zval_ptr_dtor(&exception);
    zend_clear_exception();
    graceful ? zend_throw_graceful_exit() : zend_throw_unwind_exit();
    return true;
  }
  zend_throw_exception_object(&exception);  // takes the reference
  return true;
}

namespace {

// Fallback when no handler is installed (or it failed): a PHP warning with class + message.
void log_uncaught(zval *exception, const char *origin) {
  zval rv;
  zval *msg = zend_read_property_ex(Z_OBJCE_P(exception), Z_OBJ_P(exception),
                                    ZSTR_KNOWN(ZEND_STR_MESSAGE), /* silent */ true, &rv);
  diagnostic("php-gtk4: uncaught %s in '%s' handler: %s", ZSTR_VAL(Z_OBJCE_P(exception)->name),
             origin, msg != nullptr && Z_TYPE_P(msg) == IS_STRING ? Z_STRVAL_P(msg) : "");
}

// Returns true if the handler ran without throwing, or a fatal ended it (the Throwable's warning
// given). A handler that called exit() leaves that pending: the caller's to route, like any other
// exit; so does a fatal one, where a frame is left to unwind (call_php()).
bool call_handler(zval *exception, const char *origin) {
  std::array<zval, 2> args{};
  ZVAL_COPY(args.data(), exception);
  ZVAL_STRING(&args[1], origin);
  zval retval;
  ZVAL_UNDEF(&retval);
  bool ok = false;
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;
  if (zend_fcall_info_init(&GTK4_G(exception_handler), 0, &fci, &fcc, nullptr, nullptr) ==
      SUCCESS) {
    fci.retval = &retval;
    fci.params = args.data();
    fci.param_count = 2;
    const int fatals = GTK4_G(fatals);
    call_php([&] { zend_call_function(&fci, &fcc); });
    zval_ptr_dtor(&retval);
    if (GTK4_G(fatals) != fatals) {  // in the handler, or in PHP that GTK ran for it
      // the handler did not get through it: the Throwable's warning, here and only here
      log_uncaught(exception, origin);
      ok = true;
    } else if (EG(exception) != nullptr && is_exit(EG(exception))) {
      // ends the script: not a failure to report
    } else if (EG(exception) != nullptr) {
      // The handler itself failed; it must not escape into GLib either.
      diagnostic(
          "php-gtk4: Gtk::set_exception_handler() callback threw %s while reporting from '%s'",
          ZSTR_VAL(EG(exception)->ce->name), origin);
      zend_clear_exception();
    } else {
      ok = true;
    }
  }
  zval_ptr_dtor(args.data());
  zval_ptr_dtor(&args[1]);
  return ok;
}
}  // namespace

// Apply the exception policy to EG(exception) - see error.h for the two modes.
bool report_pending_exception(const char *origin_c) {
  if (EG(exception) == nullptr) return false;
  const char *origin = origin_c != nullptr ? origin_c : "";

  if (is_exit(EG(exception)) && fiber_unwinds()) {
    // Pending, so the C side unwinds to the PHP call that drove it in this fiber; the script and
    // the loops outside go on. Never parked: the exit would surface outside the fiber.
    quit_running_loops_of(EG(active_fiber));
    return true;
  }
  if (is_exit(EG(exception))) {
    // The script is ending: nothing for the handler or a warning, in either mode. It stays
    // pending, so no PHP runs any more, and the loops are stopped so the C side unwinds to the
    // PHP call that drove it - or is parked where that call is not the next thing to return.
    if (in_unregistered_nested_loop()) {
      zval exit;
      ZVAL_OBJ_COPY(&exit, EG(exception));
      zend_clear_exception();
      park_exception(&exit, origin);
    }
    quit_running_loops();
    return true;
  }

  zval exception;
  ZVAL_OBJ_COPY(&exception, EG(exception));
  zend_clear_exception();  // Zend would refuse to run the handler otherwise

  const bool reported = has_exception_handler() && call_handler(&exception, origin);
  if (EG(exception) != nullptr) {  // the handler called exit()
    if (reported) {
      zval_ptr_dtor(&exception);  // its warning is out (a fatal), handler or not by now
    } else {
      forget_exception(&exception, origin);
    }
    return report_pending_exception(origin);
  }

  if (GTK4_G(exception_mode) == ExceptionMode::Rethrow) {
    if (in_unregistered_nested_loop()) {
      park_exception(&exception, origin);  // see error.h: pending would not propagate yet
    } else {
      // Hand the object back to the engine (takes our reference) and unwind the
      // C side as far as we can: stop the loops so run() returns to PHP.
      zend_throw_exception_object(&exception);
    }
    quit_running_loops();
    return true;
  }
  if (!reported) log_uncaught(&exception, origin);
  zval_ptr_dtor(&exception);
  return true;
}

// Take a pending Throwable out of the engine for one call into PHP (see error.h). Step for step
// what zend_objects_destroy_object() does before a __destruct(): a Throwable an internal function
// threw has not been rethrown into the user frame yet (its DO_ICALL does that only once the call
// is torn down, which is where a dispose - and so this thunk - can run), and until then
// EG(opline_before_exception) still names an earlier throw; saving that value and restoring it
// later would send the frame's exception handling to the wrong opline.
// Engine internals, no API covers them: re-check on every PHP minor (docs/DESIGN.md).
SetAsideException set_aside_exception() {
  ++GTK4_G(calls_from_c);  // every vfunc thunk passes here, and through put_back_exception() after
  SetAsideException set_aside{.exception = EG(exception), .opline_before_exception = nullptr};
  if (set_aside.exception == nullptr) return set_aside;
  zend_execute_data *frame = EG(current_execute_data);
  if (frame != nullptr) {
    if (frame->func != nullptr && ZEND_USER_CODE(frame->func->common.type)) {
      zend_rethrow_exception(frame);
    }
    frame->opline = EG(opline_before_exception);
    set_aside.opline_before_exception = EG(opline_before_exception);
  }
  EG(exception) = nullptr;
  return set_aside;
}

// Hand it back: the previous of whatever the call threw, else pending again as it was - and the
// frame back on the exception handler, as zend_objects_destroy_object() leaves it.
void put_back_exception(SetAsideException set_aside) {
  --GTK4_G(calls_from_c);
  if (set_aside.exception == nullptr) return;
  if (EG(exception) != nullptr && is_exit(set_aside.exception)) {
    // Nothing replaces an exit (zend_throw_exception_internal()), and it is no Throwable to be
    // anyone's previous: what the call threw has been reported and goes - and whatever its
    // __destruct() throws in turn. zend_clear_exception() takes it out of the engine before it
    // releases it (Zend refuses to destruct a pending exception).
    while (EG(exception) != nullptr) zend_clear_exception();
  }
  if (EG(current_execute_data) != nullptr) {
    EG(current_execute_data)->opline = EG(exception_op);
    EG(opline_before_exception) = set_aside.opline_before_exception;
  }
  if (EG(exception) != nullptr) {
    zend_exception_set_previous(EG(exception), set_aside.exception);
  } else {
    EG(exception) = set_aside.exception;
  }
}

// call_php() (see error.h). The bailout left the VM where the fatal was: _zend_bailout() cleared
// EG(current_execute_data), and the frames of the call stay on the VM stack. What the call started
// with comes back, the state zend_fiber_capture_vm_state() saves for a switch.
void run_php(void (*call)(void *), void *data) {
  const int calls = GTK4_G(calls_from_c);
  zend_execute_data *const frame = EG(current_execute_data);
  zend_execute_data *const observed = EG(current_observed_frame);
  const zend_vm_stack stack = EG(vm_stack);
  zval *const stack_top = EG(vm_stack_top);
  zval *const stack_end = EG(vm_stack_end);
  const size_t page_size = EG(vm_stack_page_size);
  const int error_reporting = EG(error_reporting);
  const uint32_t jit_trace_num = EG(jit_trace_num);
  zend_fiber *const fiber = EG(active_fiber);
  // set after the setjmp: a register copy would not survive the longjmp
  volatile bool bailed = false;
  zend_try {
    call(data);
  }
  zend_catch {
    bailed = true;
  }
  zend_end_try();
  if (!bailed) return;
  if (GTK4_G(calls_from_c) != calls) zend_bailout();  // skipped GLib frames below: not ours
  ++GTK4_G(fatals);
  while (EG(vm_stack) != stack) {  // the pages the call's frames took
    const zend_vm_stack page = EG(vm_stack);
    EG(vm_stack) = page->prev;
    efree(page);
  }
  EG(vm_stack_top) = stack_top;
  EG(vm_stack_end) = stack_end;
  EG(vm_stack_page_size) = page_size;
  EG(current_execute_data) = frame;
  EG(error_reporting) = error_reporting;
  EG(jit_trace_num) = jit_trace_num;
  EG(active_fiber) = fiber;
  // the observers' frames of the call are gone with its pages: zend_observer_fcall_end_all() at the
  // request's end must not walk them
  EG(current_observed_frame) = observed;
  if (EG(exception) != nullptr) {  // in flight when the fatal came: it goes with the script
    zend_object *exception = EG(exception);
    EG(exception) = nullptr;
    OBJ_RELEASE(exception);
  }
  // the fatal set the exit status (255); without a frame, the script is over already
  if (frame != nullptr) zend_throw_unwind_exit();
}

}  // namespace phpgtk
