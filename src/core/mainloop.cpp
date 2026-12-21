#include "mainloop.h"
#include "globals.h"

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
// one - another fiber's run() may have started since, while this one was suspended in a callback.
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
