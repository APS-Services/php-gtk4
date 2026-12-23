#include "mainloop.h"
#include "globals.h"
#include "Zend/zend_observer.h"

#include <algorithm>
#include <atomic>
#include <iterator>
#include <utility>
#include <vector>

namespace phpgtk {

namespace {
using Entry = RunningLoopEntry;
// The stack of currently running loops, innermost last (module globals).
std::vector<Entry> &stack() {
  return GTK4_G(running_loops);
}
}  // namespace

// Push on construction (a run() started).
RunningLoop::RunningLoop(QuitFn quit, gpointer data) {
  stack().push_back(
      {.quit = quit, .data = data, .depth = g_main_depth(), .fiber = EG(active_fiber)});
}
// Pop on destruction (the run() returned): the innermost of this fiber, which need not be the last
// one - another fiber's run() may have started since, while this one was suspended in a callback
// run() made outside a dispatch (a GApplication's `activate`; in a dispatch it may not suspend).
RunningLoop::~RunningLoop() {
  const auto own =
      std::ranges::find(stack().rbegin(), stack().rend(), EG(active_fiber), &Entry::fiber);
  if (own != stack().rend()) stack().erase(std::next(own).base());
}

// Ask every running loop to quit, innermost first.
void quit_running_loops() {
  // Iterate over a copy: quitting may run dispose handlers that re-enter here.
  const std::vector<Entry> loops = stack();
  for (auto it = loops.rbegin(); it != loops.rend(); ++it) it->quit(it->data);
}

// The same for the loops `fiber` runs itself.
void quit_running_loops_of(const zend_fiber *fiber) {
  std::vector<Entry> loops = stack();
  std::erase_if(loops, [fiber](const Entry &entry) { return entry.fiber != fiber; });
  for (auto it = loops.rbegin(); it != loops.rend(); ++it) it->quit(it->data);
}

// A dispatch of the innermost registered loop runs at its depth + 1; deeper means a loop
// we do not know about is iterating in between.
bool in_unregistered_nested_loop() {
  // No registered run() at all: whatever PHP call drove this dispatch (main_context_iteration(),
  // a testing hook) is the next return to PHP, so a pending Throwable propagates directly.
  if (stack().empty()) return false;
  return g_main_depth() > stack().back().depth + 1;
}

namespace {
// Fiber::suspend()'s function, its own handler and FiberError: set by MINIT, which a dl() in each
// request of phpdbg runs again; MSHUTDOWN puts the handler back.
zend_function *suspend_function = nullptr;
zif_handler engine_suspend = nullptr;
zend_class_entry *fiber_error = nullptr;
// The observers stay registered for the process (Zend cannot take one back); they act while the
// guard is in place, which the module's globals outlive.
bool observers_registered = false;

// A switch that starts or resumes a fiber notes the depth the fiber enters at: the fiber's caller
// is then the context switched from, while a suspend has cleared it and a fiber that returns
// switches from its own context.
void note_fiber_entry(zend_fiber_context *from, zend_fiber_context * /*to*/) {
  zend_fiber *fiber = EG(active_fiber);
  if (engine_suspend != nullptr && fiber != nullptr && fiber->caller == from) {
    GTK4_G(fiber_entry_depths)[&fiber->context] = g_main_depth();
  }
}

// A fiber's context is gone: so is its entry.
void forget_fiber(zend_fiber_context *context) {
  if (engine_suspend != nullptr) GTK4_G(fiber_entry_depths).erase(context);
}

// Fiber::suspend(), refused while a dispatch begun inside this fiber is still running. A call the
// engine refuses anyway (blocked switches, too many arguments) gets the engine's own error.
ZEND_NAMED_FUNCTION(suspend_outside_own_dispatch) {
  const zend_fiber *fiber = EG(active_fiber);
  if (fiber != nullptr && !zend_fiber_switch_blocked() && ZEND_NUM_ARGS() <= 1) {
    const auto &depths = GTK4_G(fiber_entry_depths);
    const auto entry = depths.find(&fiber->context);
    if (g_main_depth() > (entry != depths.end() ? entry->second : 0)) {
      zend_throw_exception(
          fiber_error,
          "Cannot suspend in a callback of a main loop the fiber runs itself: GLib "
          "would be left with a freed source - start a Fiber in the callback for "
          "work that suspends",
          0);
      RETURN_THROWS();
    }
  }
  engine_suspend(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}
}  // namespace

// Watch the switches and put the guard in front of Fiber::suspend()'s handler (mainloop.h).
void fibers_minit() {
  if (engine_suspend != nullptr) return;  // in place already
  // zend_ce_fiber_error is static in zend_fibers.c
  fiber_error = static_cast<zend_class_entry *>(
      zend_hash_str_find_ptr(CG(class_table), ZEND_STRL("fibererror")));
  suspend_function = static_cast<zend_function *>(
      zend_hash_str_find_ptr(&zend_ce_fiber->function_table, ZEND_STRL("suspend")));
  if (fiber_error == nullptr || suspend_function == nullptr ||
      suspend_function->type != ZEND_INTERNAL_FUNCTION) {
    php_error_docref(nullptr, E_CORE_ERROR,
                     "php-gtk4: no internal Fiber::suspend() or FiberError - unknown Fiber layout");
    suspend_function = nullptr;
    return;
  }
  if (!observers_registered) {
    zend_observer_fiber_switch_register(note_fiber_entry);
    zend_observer_fiber_destroy_register(forget_fiber);
    observers_registered = true;
  }
  engine_suspend = suspend_function->internal_function.handler;
  suspend_function->internal_function.handler = suspend_outside_own_dispatch;
}

// The engine's handler back, before the module's globals go.
void fibers_mshutdown() {
  if (suspend_function == nullptr) return;
  suspend_function->internal_function.handler = engine_suspend;
  engine_suspend = nullptr;
  suspend_function = nullptr;
}

}  // namespace phpgtk

namespace phpgtk {

namespace {
// The one thread allowed to talk to GTK: process-wide (GTK is), never a module global, and
// permanent - once a thread owned the GUI no other thread in the process can (GTK cannot be
// re-initialised). The one runtime-written process-wide static; atomic for ZTS.
std::atomic<GThread *> gui_thread = nullptr;
}  // namespace

// Gtk::init() succeeded on this thread; first caller wins, later inits on the same thread are fine.
void record_gui_thread() {
  GThread *expected = nullptr;
  gui_thread.compare_exchange_strong(expected, g_thread_self());
}

// Throws \Error if GTK was initialised on another thread. No-op before init (GTK is not in use
// yet) and always true on NTS, where there is only one PHP thread.
bool assert_gui_thread(const char *what) {
  GThread *owner = gui_thread.load();
  if (owner == nullptr || owner == g_thread_self()) return true;
  zend_throw_error(nullptr, "%s: GTK is single-threaded and was initialised on another thread",
                   what);
  return false;
}

}  // namespace phpgtk
