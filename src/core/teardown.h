// Request-scoped teardown of everything that holds a PHP callable from C:
// signal closures and GLib sources. A GObject we do not own (a display, the
// application internals) may outlive the PHP request; if its closure were
// finalized after Zend shut down, releasing the callable would touch a dead
// allocator. So every closure/source registers here and RSHUTDOWN disconnects
// / removes whatever is still alive - their finalizers then run while Zend is
// up. The registries are per-request module globals (core/globals.h).
#pragma once
#include "php_gtk4.h"

#include <vector>

namespace phpgtk {

struct Callback;  // core/callback.h

// `instance`/`handler_id` are what connect() got back; nullptr/0 for a closure GTK connected
// itself (a GtkBuilder <signal>), which teardown invalidates instead of disconnecting by id.
void teardown_track_closure(GClosure *closure, GObject *instance, gulong handler_id);
// Called by the closure finalize notifier.
void teardown_untrack_closure(GClosure *closure);
// A closure finalized on another thread, once its own thread reaps it (core/gsignal): untracked
// only while the entry still carries handler_id, i.e. no newer closure took its address.
void teardown_untrack_closure(GClosure *closure, gulong handler_id);
// Called by GLib::idle_add()/timeout_add(): remember an armed source until its destroy notify.
void teardown_track_source(guint source_id);
// A PHP callable installed on `owner` with a GDestroyNotify (draw funcs,
// filter/sort funcs - GIR scope "notified"). `clear(owner)` must make the
// owner drop the callable (which runs the notify -> untrack). Track from the
// installing method, untrack from the destroy notify.
void teardown_track_notified(gpointer key, GObject *owner, void (*clear)(GObject *));
// The usual key, a Callback: its callable is also what the owner's handle reports to the cycle
// collector (teardown_callables_of()).
void teardown_track_notified(Callback *cb, GObject *owner, void (*clear)(GObject *));
// As above for a callable the owner holds several of (a D-Bus signal subscription, an exported
// object: one connection, many ids): `clear(owner, key)` gets the key back to find its own.
void teardown_track_notified_keyed(gpointer key, GObject *owner,
                                   void (*clear)(GObject *, gpointer));
// Called by the callable's destroy notify.
void teardown_untrack_notified(gpointer key);
// Called by the source destroy notify.
void teardown_untrack_source(guint source_id);
// Whether `source_id` is an armed source PHP created (idle_add(), timeout_add(), io_add_watch()).
bool teardown_tracks_source(guint source_id);

// RSHUTDOWN: disconnect all tracked handlers, remove all tracked sources,
// clear all tracked notified callbacks.
void teardown_request();

// Around what makes GTK let go of objects: once the script is over (Zend destroying the globals,
// RSHUTDOWN) no PHP frame runs any more, and Zend ends the process over a Throwable that leaves a
// call into PHP then - a fatal error, whose longjmp skipped the GTK frames in between and the
// exception handler that would have been asked. A handler or vfunc GTK runs gets a frame to return
// to instead, and its Throwable meets the exception boundary as always. True if this call entered.
[[nodiscard]] bool enter_script_end();
// The end of it, with what enter_script_end() returned. What is still pending - an exit, a
// Throwable in Rethrow mode, a __destruct()'s - gets what the engine does with it then; may not
// return.
void leave_script_end(bool entered);
// RSHUTDOWN: run `step`, and again after each bailout (an engine fatal: a compile error, the
// memory limit) out of the PHP code it calls, until it gets through. zend_deactivate_modules()
// would end the process with _exit(1) over it, losing the rest of the shutdown; this way PHP's 255
// stands. `step` takes what it works on off its list before PHP runs, so a rerun goes on with the
// next one. Not a bailout out of PHP that C called below `step` (calls_from_c): that one left GLib
// broken, and goes on to the engine.
void survive_bailouts(void (*step)());

// The callables `owner` keeps alive - its signal handlers and its notified callbacks - or
// nullptr: the edges of the cycle a callable that captures its own owner closes through C
// (handle -> GObject -> closure or Callback -> callable -> handle). The owner handle's get_gc
// reports them, so the collector can free the pair once nothing else holds the handle.
const std::vector<zval *> *teardown_callables_of(GObject *owner);
// Disconnect the handlers and clear the callbacks teardown_callables_of() reports for `owner`.
// For a handle the collector frees, before it lets go of the GObject: a widget's dispose emits
// `destroy`, and a handler run from there would be garbage running on garbage - what it stored
// away, the collector frees all the same. All its callables are disarmed before the first is
// cleared: clearing one can make GTK call another.
void teardown_drop_callables_of(GObject *owner);

}  // namespace phpgtk
