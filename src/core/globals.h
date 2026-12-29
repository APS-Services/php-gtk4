// Module globals: every piece of per-request state the runtime keeps, in one
// struct so a ZTS PHP (several requests, each on its own thread) gets one copy
// per thread. NTS builds see a single instance; GTK4_G(x) is the only accessor.
//
// What is *not* here on purpose: the GType/class registries (object.cpp,
// enums.cpp, boxed.cpp, fundamental.cpp) - filled once in MINIT on the main
// thread, read-only afterwards, shared by every thread. And GTK itself, which
// is one per process and single-threaded regardless of PHP's threading model:
// see gui_thread below.
#pragma once
#include "php_gtk4.h"
#include "Zend/zend_fibers.h"

#include <cstdint>
#include <unordered_map>
#include <unordered_set>
#include <string>
#include <vector>

#include "error.h"
#include "diagnostics.h"

namespace phpgtk {

struct Object;                      // object.h
enum class LookFor : std::uint8_t;  // model.h

// mainloop.cpp: a run() in progress.
struct RunningLoopEntry {
  void (*quit)(gpointer data);
  gpointer data;
  int depth;  // g_main_depth() when run() started; its own dispatches run at depth + 1
  const zend_fiber *fiber;  // the fiber that called run(), nullptr for none; only compared
};
// teardown.cpp: a connected PHP signal handler.
struct TrackedHandler {
  GObject *instance;
  gulong id;
  // For an instance other threads unref (object_threaded_type()): GLib's worker may finalize it
  // at any moment, so teardown asks this instead of trusting `instance`. Heap-allocated because a
  // GWeakRef is registered by address and the map's values are copied.
  GWeakRef *weak;
  // The handler's callable while the instance's handle reports it to the cycle collector
  // (teardown_callables_of()), nullptr for a threaded instance.
  zval *callable;
};
// teardown.cpp: the callables a GObject keeps, as its handle reports them to the cycle collector
// (teardown_callables_of()), and the entries in closures and notified they belong to, so dropping
// them visits the owner's entries only. One key in `closures` or `keys` per callable, added and
// removed with it (not in the same order: no index is shared); the entry goes with its last one.
struct OwnedCallables {
  std::vector<zval *> callables;
  std::vector<GClosure *> closures;  // keys of closures
  std::vector<gpointer> keys;        // keys of notified
};
// subtype.cpp: what a vfunc lookup is keyed by - the instance's PHP class and the slot, whose
// name is the thunk's own string literal, so its address identifies it.
struct VfuncKey {
  zend_class_entry *ce;
  const char *method;
  bool operator==(const VfuncKey &other) const { return ce == other.ce && method == other.method; }
};
struct VfuncKeyHash {
  size_t operator()(const VfuncKey &key) const {
    // Two pointers, one shifted: both halves are addresses, so the low bits already differ.
    return std::hash<const void *>{}(key.ce) ^ (std::hash<const void *>{}(key.method) << 1U);
  }
};
// teardown.cpp: a notified-scope callable.
struct TrackedNotified {
  GObject *owner;
  void (*clear)(GObject *);
  void (*clear_keyed)(GObject *, gpointer);  // set instead of clear when the key is needed
  zval *callable;  // what the owner's handle reports to the cycle collector, or nullptr
};
// BusyRun (core/callback.h): an object whose sort, filter, create or foreach callback, or whose own
// iterating vfunc (a PHP GtkFilter's match), is running.
struct BusyEntry {
  GObject *obj;        // not a ref: only compared
  const char *origin;  // the installing method or the vfunc, for the refusal's message
  bool models;         // GTK iterates list models for it (not a box without a bound model)
  bool menu;  // a menu answering for an item: GTK may be building a menu around it, unheard yet
  guint id;   // this run of the callback: what callback_mark_fresh() stamps
};

// closure_marshal() (core/gsignal): a PHP handler of a model's items-changed that is running.
struct ModelHandlerEntry {
  GObject *model;  // not a ref: only compared
  gulong handler;
};

// OwnLook (core/model.h): a question of ours to a model that PHP is answering.
struct OwnLookEntry {
  const void *look;         // the OwnLook that asks
  const void *model;        // not a ref: only compared; nullptr for every model
  const zend_fiber *fiber;  // the fiber that asks, nullptr for none; only compared
  LookFor what;
};

// Preflight (core/action.cpp): a question for a parameter type that PHP is answering.
struct PreflightEntry {
  const GObject *target;    // the action or group asked; not a ref: only compared
  const zend_fiber *fiber;  // the fiber that asks, nullptr for none; only compared
  std::string *refused;     // the Preflight's: where a refusal goes, and which entry is whose
};

// diagnostics.cpp: a GLib/php-gtk4 message waiting for a VM safe point, with the PHP
// file/line that was executing when it arrived.
struct Diagnostic {
  int type = E_WARNING;  // or E_NOTICE, E_ERROR; 0 once diagnostics_flush() took it
  std::string message;
  std::string filename;  // empty when no PHP frame was executing
  uint32_t lineno = 0;
};

}  // namespace phpgtk

// Zend macro: a typedef struct, value-initialised by GINIT's placement new; `_PhpValue` is
// GObject's naming (G_DECLARE_FINAL_TYPE) for the C struct.
// NOLINTBEGIN(modernize-use-using,cppcoreguidelines-pro-type-member-init,bugprone-reserved-identifier)
ZEND_BEGIN_MODULE_GLOBALS(gtk4)
zval exception_handler;   // Gtk::set_exception_handler(); IS_UNDEF when none
zval parked_exception;    // Rethrow mode, nested unregistered loop: waiting for a boundary
zval shutdown_exception;  // error.cpp: the Throwable RSHUTDOWN has its handler called about
int calls_from_c;         // PHP calls C made that have not returned: a bailout skips the count down
int fatals;               // engine fatals call_php() caught: whether one ended a call below
phpgtk::ExceptionMode exception_mode;
std::vector<phpgtk::RunningLoopEntry> running_loops;  // innermost last
// mainloop.cpp: g_main_depth() when each fiber was last started or resumed, by its context
std::unordered_map<const zend_fiber_context *, int> fiber_entry_depths;
std::vector<zval> callback_graveyard;         // callback_free()/callback_park() releases
std::vector<phpgtk::BusyEntry> busy_objects;  // BusyRun: whose callback runs, innermost last
// PHP's items-changed handlers running before the class handler
std::vector<phpgtk::ModelHandlerEntry> model_handlers;
std::vector<phpgtk::OwnLookEntry> own_looks;     // OwnLook: the questions of ours PHP is answering
std::vector<phpgtk::PreflightEntry> preflights;  // Preflight: the same, for parameter types
guint busy_runs;                                 // numbers the BusyEntry ids
std::unordered_map<GClosure *, phpgtk::TrackedHandler> closures;
std::unordered_set<guint> sources;
std::unordered_map<gpointer, phpgtk::TrackedNotified> notified;
// The callables of the two maps above, with their keys, by the GObject that keeps them
// (teardown_callables_of(), teardown_drop_callables_of()).
std::unordered_map<GObject *, phpgtk::OwnedCallables> owned_callables;
std::unordered_set<struct _PhpValue *> phpvalues;  // live PhpValue instances
std::unordered_set<phpgtk::Object *> held;         // handles their GObject holds a ref on (toggle)
std::unordered_set<phpgtk::Object *> widget_handles;  // attached handles of widgets (core/menuview)
// Handles with an `owner` (object_hold_owner), keyed by it: its get_gc and free_obj look here.
std::unordered_map<const zend_object *, std::unordered_set<phpgtk::Object *>> dependents;
// The emission GObject::emit() is starting (instance and signal), until an emission hook claims
// it with emission_from_php() or emit() returns.
gpointer php_emission_instance;
guint php_emission_signal;
// subtype_vfunc(): the PHP method (or nullptr) per class and slot, resolved once per request.
// Keyed by both halves at once rather than a map of maps: this is looked up for every vfunc GTK
// routes through PHP, and a widget's measure/snapshot/size_allocate run on every frame.
std::unordered_map<phpgtk::VfuncKey, zend_function *, phpgtk::VfuncKeyHash> vfunc_cache;
std::unordered_map<gpointer, zend_object *> fundamental_handles;  // instance -> its live handle
std::vector<phpgtk::Diagnostic> diagnostics;  // recorded, waiting for a VM safe point
phpgtk::DiagnosticsMode diagnostics_mode;     // gtk4.diagnostics
bool reporting_diagnostic;                    // diagnostics_flush() re-entrancy guard
bool diagnostic_fatal_queued;  // an E_ERROR may wait in diagnostics; false: none does
bool shutting_down;            // RSHUTDOWN: no new holds, Zend is going away
bool releasing_holds;          // object_release_holds() runs: only it drains
std::vector<const phpgtk::Object *>
    releasing;                            // object.cpp: release_hold() is freeing these handles
std::vector<GtkWidget *> spared_widgets;  // object.cpp: detach()'s, waiting for their unref
zend_execute_data script_end_frame;       // teardown.cpp: enter_script_end()'s, all zero
phpgtk::Object *constructing;             // subtype.cpp: handle a g_object_new() is for
ZEND_END_MODULE_GLOBALS(gtk4)
// NOLINTEND(modernize-use-using,cppcoreguidelines-pro-type-member-init,bugprone-reserved-identifier)

ZEND_EXTERN_MODULE_GLOBALS(gtk4)
#define GTK4_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(gtk4, v)
