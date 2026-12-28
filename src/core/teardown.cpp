#include "teardown.h"

#include "callback.h"
#include "error.h"
#include "globals.h"
#include "gsignal.h"
#include "object.h"

#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace phpgtk {

namespace {
using Handler = TrackedHandler;
using Notified = TrackedNotified;
// Live closures created by connect(), keyed by the GClosure (module globals).
std::unordered_map<GClosure *, Handler> &closures() {
  return GTK4_G(closures);
}
// Ids of armed GLib sources created from PHP callables.
std::unordered_set<guint> &sources() {
  return GTK4_G(sources);
}
// Release a handler entry's weak reference (TrackedHandler::weak), if it has one.
void drop_weak(Handler &h) {
  if (h.weak == nullptr) return;
  g_weak_ref_clear(h.weak);
  g_free(h.weak);
  h.weak = nullptr;
}
// Notified-scope callables, keyed by their Callback pointer.
std::unordered_map<gpointer, Notified> &notified() {
  return GTK4_G(notified);
}
// teardown_callables_of()'s index: every reported callable under the GObject that keeps it, with
// the closure or notified key whose entry holds it.
std::unordered_map<GObject *, OwnedCallables> &owned() {
  return GTK4_G(owned_callables);
}
// The list of `kept` that an entry of closures goes into ...
std::vector<GClosure *> &entries(OwnedCallables &kept, GClosure * /*closure*/) {
  return kept.closures;
}
// ... and the one for a key of notified.
std::vector<gpointer> &entries(OwnedCallables &kept, gpointer /*key*/) {
  return kept.keys;
}
template <class Key>
// `owner` keeps `callable` from now on, for the closure (or the notified key) `entry`.
void own(GObject *owner, zval *callable, Key entry) {
  if (callable == nullptr) return;
  OwnedCallables &kept = owned()[owner];
  kept.callables.push_back(callable);
  entries(kept, entry).push_back(entry);
}
template <class Key>
// ... and no longer does (the closure or Callback is going, or teardown took it).
void disown(GObject *owner, zval *callable, Key entry) {
  if (callable == nullptr) return;
  const auto it = owned().find(owner);
  if (it == owned().end()) return;
  std::erase(it->second.callables, callable);
  std::erase(entries(it->second, entry), entry);
  if (it->second.callables.empty()) owned().erase(it);
}

// The function of enter_script_end()'s frame, like the one at the bottom of a Fiber: internal and
// nameless, so nothing takes it for PHP code and a backtrace ends there.
zend_function script_end_function = {ZEND_INTERNAL_FUNCTION};
}  // namespace

// The engine's test for "no frame", see teardown.h. Not while the script's uncaught exception is on
// its way out: that one is the engine's to report, once, and no PHP runs meanwhile.
bool enter_script_end() {
  if (EG(current_execute_data) != nullptr || EG(exception) != nullptr) return false;
  GTK4_G(script_end_frame).func = &script_end_function;
  EG(current_execute_data) = &GTK4_G(script_end_frame);
  return true;
}

// Off the GTK frames now, the engine may end the process (zend_call_function() does the same).
void leave_script_end(bool entered) {
  if (!entered) return;
  EG(current_execute_data) = nullptr;
  if (EG(exception) != nullptr) zend_throw_exception_internal(nullptr);
}

// The bailout cleared EG(current_execute_data), enter_script_end()'s frame, which comes back.
void survive_bailouts(void (*step)()) {
  zend_execute_data *frame = EG(current_execute_data);
  const int calls = GTK4_G(calls_from_c);
  // set after the setjmp: a register copy would not survive the longjmp
  volatile bool done = false;
  while (!done) {
    zend_try {
      step();
      done = true;
    }
    zend_catch {
      // Out of PHP that C called (a vfunc, a handler, a callback): the longjmp left GLib inside
      // that call, its signal emission list pointing into the dropped stack, and the next
      // emission would crash. The engine's _exit(1) is the safer end then.
      if (GTK4_G(calls_from_c) != calls) zend_bailout();
      EG(current_execute_data) = frame;
    }
    zend_end_try();
  }
}

// Called by connect(): remember a closure until its finalize notifier untracks it.
void teardown_track_closure(GClosure *closure, GObject *instance, gulong handler_id) {
  GWeakRef *weak = nullptr;
  if (instance != nullptr && object_is_threaded(instance)) {
    weak = g_new0(GWeakRef, 1);
    g_weak_ref_init(weak, instance);
  }
  Handler &h = closures()[closure];  // an orphan's stale entry at this address: its weak ref goes
  drop_weak(h);
  disown(h.instance, h.callable, closure);
  // Not for a threaded instance (its closure may be finalized on GLib's worker thread) nor for
  // GtkBuilder's closures, which have no instance to report them.
  zval *callable = weak == nullptr && instance != nullptr ? php_closure_callable(closure) : nullptr;
  h = {.instance = instance, .id = handler_id, .weak = weak, .callable = callable};
  own(instance, callable, closure);
}

// Called by the closure finalize notifier.
void teardown_untrack_closure(GClosure *closure) {
  const auto it = closures().find(closure);
  if (it == closures().end()) return;
  drop_weak(it->second);
  disown(it->second.instance, it->second.callable, closure);
  closures().erase(it);
}

// Called for a closure finalized on another thread (core/gsignal) once its thread reaps it: only
// if no newer closure took its address meanwhile - GLib never hands out a handler id twice.
void teardown_untrack_closure(GClosure *closure, gulong handler_id) {
  const auto it = closures().find(closure);
  if (it == closures().end() || it->second.id != handler_id) return;
  drop_weak(it->second);
  disown(it->second.instance, it->second.callable, closure);
  closures().erase(it);
}

// Called by GLib::idle_add()/timeout_add().
void teardown_track_source(guint source_id) {
  sources().insert(source_id);
}

// Called by the source destroy notify.
void teardown_untrack_source(guint source_id) {
  sources().erase(source_id);
}

// Asked by GLib::source_remove(): only PHP's own sources are PHP's to remove.
bool teardown_tracks_source(guint source_id) {
  return sources().contains(source_id);
}

// Called by the installing method (set_draw_func, set_filter_func, ...).
void teardown_track_notified(gpointer key, GObject *owner, void (*clear)(GObject *)) {
  notified()[key] = {.owner = owner, .clear = clear, .clear_keyed = nullptr, .callable = nullptr};
}

// The same for a Callback, whose callable the owner's handle reports to the collector.
void teardown_track_notified(Callback *cb, GObject *owner, void (*clear)(GObject *)) {
  notified()[cb] = {
      .owner = owner, .clear = clear, .clear_keyed = nullptr, .callable = &cb->callable};
  own(owner, &cb->callable, static_cast<gpointer>(cb));
}

// As teardown_track_notified() for an owner with several callables (see teardown.h).
void teardown_track_notified_keyed(gpointer key, GObject *owner,
                                   void (*clear)(GObject *, gpointer)) {
  notified()[key] = {.owner = owner, .clear = nullptr, .clear_keyed = clear, .callable = nullptr};
}

// Called by the callable's destroy notify.
void teardown_untrack_notified(gpointer key) {
  const auto it = notified().find(key);
  if (it == notified().end()) return;
  disown(it->second.owner, it->second.callable, key);
  notified().erase(it);
}

// Asked by the owner handle's get_gc (core/object).
const std::vector<zval *> *teardown_callables_of(GObject *owner) {
  const auto it = owned().find(owner);
  return it == owned().end() ? nullptr : &it->second.callables;
}

// Called by the handle's free_obj when the collector frees it (core/object). The entries are
// collected first: a disconnect or clear runs the finalize/destroy notify, which untracks.
void teardown_drop_callables_of(GObject *owner) {
  const auto it = owned().find(owner);
  if (it == owned().end()) return;
  // the ids first: a disconnect untracks
  std::vector<gulong> handlers;
  for (GClosure *closure : it->second.closures) {
    const auto h = closures().find(closure);
    if (h != closures().end()) handlers.push_back(h->second.id);
  }
  for (const gulong id : handlers) {
    if (g_signal_handler_is_connected(owner, id)) g_signal_handler_disconnect(owner, id);
  }
  // the disconnects may have taken the index entry along (with the owner's last callable): find it
  // again, and copy the keys, which a clear's destroy notify erases from
  const auto left = owned().find(owner);
  if (left == owned().end()) return;
  const std::vector<gpointer> keys = left->second.keys;
  // All disarmed before the first is cleared: a clear can make GTK call another that is still
  // installed (a list box without its filter asks the header func), and that one is garbage too.
  for (const gpointer key : keys) {
    zval *callable = notified().at(key).callable;
    callback_park(callable);
    ZVAL_UNDEF(callable);
  }
  for (const gpointer key : keys) {
    const auto n = notified().find(key);  // an earlier clear may have taken this one along
    if (n != notified().end()) n->second.clear(owner);
  }
}

// RSHUTDOWN: disconnect every live handler, destroy every armed source, clear every
// notified callable and release every toggle hold while Zend is up. Every entry's pointer is valid
// as long as the entry exists (finalizing the instance/owner runs the finalize/destroy notify,
// which untracks), so each step takes the *current* first entry rather than iterating a snapshot:
// one disconnect/clear may finalize other tracked objects and remove their entries too.
void teardown_request() {
  object_drop_spared_widgets();
  closure_reap_orphans();  // an orphan's instance is gone: its entry must not reach the loop
  while (!closures().empty()) {
    auto [closure, h] = *closures().begin();
    closures().erase(closure);  // in case the disconnect does not finalize it right away
    disown(h.instance, h.callable, closure);
    if (h.weak != nullptr) {
      // a threaded instance: GLib's worker may have finalized it already, or be about to
      auto *alive = static_cast<GObject *>(g_weak_ref_get(h.weak));
      drop_weak(h);
      if (alive != nullptr) {
        if (g_signal_handler_is_connected(alive, h.id)) g_signal_handler_disconnect(alive, h.id);
        g_object_unref(alive);
      }
    } else if (h.instance == nullptr) {
      // Connected by GTK itself (a GtkBuilder <signal>): no handler id, so invalidating the
      // closure is the disconnect, and the callable is released here rather than in a finalize
      // that may only come after Zend is gone.
      g_closure_ref(closure);
      g_closure_invalidate(closure);
      php_closure_release(closure);
      g_closure_unref(closure);
    } else if (g_signal_handler_is_connected(h.instance, h.id)) {
      g_signal_handler_disconnect(h.instance, h.id);
    }
  }
  while (!sources().empty()) {
    const guint id = *sources().begin();
    sources().erase(id);
    GSource *source = g_main_context_find_source_by_id(nullptr, id);
    if (source != nullptr) g_source_destroy(source);  // runs the destroy notify
  }
  while (!notified().empty()) {
    const auto [key, n] = *notified().begin();
    notified().erase(key);
    disown(n.owner, n.callable, key);
    if (n.clear_keyed != nullptr) {
      n.clear_keyed(n.owner, key);  // runs (or defers) the destroy notify
    } else {
      n.clear(n.owner);  // runs the destroy notify
    }
  }
  object_release_holds();  // may free handles -> finalize GObjects -> more destroy notifies
  callback_drain();
}

}  // namespace phpgtk
