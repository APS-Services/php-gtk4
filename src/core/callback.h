// One abstraction for every non-signal PHP callback handed to C (idle and
// timeout sources, sort/filter funcs, draw funcs, ...): keeps the callable
// alive, invokes it with zval arguments, and routes a thrown Throwable through
// the exception boundary with the installing method as origin.
#pragma once
#include "core/teardown.h"
#include "php_gtk4.h"

namespace phpgtk {

struct Callback {
  zval callable;
  const char *origin;  // string literal: "GLib::timeout_add" etc.
  guint source_id;     // for GLib sources (0 otherwise)
  GObject *busy;       // busy while its trampoline runs (BusyRun); not a ref
};

// qdata a box's bind_model() override sets (the model, or nullptr once unbound): GTK iterates that
// model for the box's callbacks too.
inline constexpr const char *BOUND_MODEL_KEY = "php-gtk4-bound-model";

// Takes an ADDREF'd copy of `callable` (already validated by Z_PARAM_FUNC). `busy` is for a sort,
// filter, create or foreach callback: the object GTK iterates for it (the GtkListBox, the
// GtkCustomSorter, a tree's root), which counts as busy while its trampoline runs (BusyRun).
Callback *callback_new(zval *callable, const char *origin, GObject *busy = nullptr);
// Whether `obj` may be changed now; false with a LogicException pending when not. While such a
// callback runs, GTK is in the middle of iterating its object and the list models below it, and a
// change to either corrupts that iteration (a SIGSEGV, or GTK aborting on its own assertion).
// Refused then: a busy object itself and, while GTK iterates list models for one (a filter, a
// sorter, a tree, a box with a bound model), anything that may feed that iteration - a list model
// something listens to (`items-changed`) or one that wraps another (`model`), a filter or sorter
// something listens to (`changed`), a GtkTreeListRow (expanding it changes its tree). A filter
// cannot name the models it filters, so that is any such object, except one a still running
// callback constructed itself (callback_mark_fresh()); while a menu answers for an item, every menu
// but one it constructed (GTK's menu tracker listens to a menu only after it built its sections).
// Refused too while a PHP handler of a model's `items-changed` runs before the class handler: that
// model and the models it wraps (down its `model` chain), when a handler that is not PHP's was
// connected after the running one (a view, which would hear of the change first, of rows gone). A
// PHP model's announcement (emit(), items_changed()) is refused the same way: the model announces
// it after the handler returns and keeps its items as last announced until then. Asked by the
// generated methods of ITERATED_BY_CALLBACKS (gen/gir/config.php), by every property write and by
// emit() of a change signal; `what` names the change in the message (default: the PHP method).
bool callback_allows_change(GObject *obj, const char *what = nullptr);
// Mark an object PHP constructs (attach_new()) while such a callback runs as the callback's own:
// none of the iterations running then has it, so callback_allows_change() lets it be filled and
// wired up - unless an iteration started since (a filter model the callback built) runs over it.
void callback_mark_fresh(GObject *obj);
// Held by the trampoline of a callback with a `busy` object (callback_new()) from its start until
// it returns to GTK: GTK is iterating for it all that time, and PHP runs not only in the callable
// but also in the exception handler, in the deferred releases and in the trampoline's own cleanup
// (a returned object's destructor). No-op for a callback without one. The thunk of a vfunc GTK
// calls while it iterates (a PHP GtkFilter's match, a menu's answer for one of its items) holds
// one for `$this` the same way; a busy menu refuses changes to every menu but one it built (GTK's
// menu tracker may be building a menu around it that it does not listen to yet), and to no list
// model.
class BusyRun {
 public:
  explicit BusyRun(const Callback *cb);
  BusyRun(GObject *busy,
          const char *origin);  // a vfunc GTK calls while it iterates (ITERATING_VFUNCS)
  ~BusyRun();
  BusyRun(const BusyRun &) = delete;
  BusyRun &operator=(const BusyRun &) = delete;
  BusyRun(BusyRun &&) = delete;
  BusyRun &operator=(BusyRun &&) = delete;

 private:
  guint id = 0;                         // the run's BusyEntry::id, 0 while there is none
  const zend_object *before = nullptr;  // the exception pending when the run began: not ours
};
// GDestroyNotify-compatible. Frees the struct now but DEFERS releasing the
// callable to callback_drain(): destroy notifies run inside GLib/GTK frames
// (a widget's dispose, a filter's finalize, set_draw_func() itself), and
// releasing the callable there can drop the last PHP reference on that very
// owner - a nested finalize the C caller does not survive.
void callback_free(gpointer p);
// callback_free() for a callable teardown_track_notified() knows: the GDestroyNotify of a
// notified-scope callback (replaced, its owner finalized, or cleared by teardown).
void callback_notified_free(gpointer p);
// Park any zval the same way (the stream an I/O watch keeps, a disarmed callable, a handle whose
// hold goes at the shutdown): released by callback_drain().
void callback_park(zval *zv);
// Release everything parked by callback_free() and callback_park(). Called wherever no C frame
// is in the middle of the owner: after a trampoline returns, after a method
// installed/removed a callback, after a handle released its GObject, at RSHUTDOWN.
// Does nothing while object_release_holds() runs, which drains between two handles itself.
void callback_drain();
// callback_drain() for object_release_holds().
void callback_drain_parked();

// Invoke with `argc` arguments; the return value (if any) is written to
// `retval` (caller zval_ptr_dtor()s it; IS_UNDEF when the call failed). Any
// Throwable is reported per the exception mode. Returns false if it threw or did not run (disarmed
// by core/teardown, a foreign thread, an exception already pending). Counted in calls_from_c up to
// its own last report; the `retval` and `args` the caller destroys afterwards are not (a fatal
// __destruct() there goes past the enclosing call_php(), docs/DESIGN.md).
bool callback_invoke(Callback *cb, uint32_t argc, zval *args, zval *retval);
// What a filter callback answers GTK from callback_invoke()'s `retval`: its bool. A return of any
// other type is reported as a TypeError with `origin` and hides the item; a failed call (IS_UNDEF,
// reported already) hides it too. The binding's contract, whatever the callable's strict_types.
gboolean callback_answer_bool(const zval *retval, const char *origin);
// The same for a compare callback: the sign of its int, 0 (equal) otherwise.
int callback_answer_order(const zval *retval, const char *origin);

// Install the parsed callable on `owner` through Set, a C setter `(owner, func, data, destroy)` of
// a notified-scope callback, or remove the one there (null given). `func` is its typed trampoline;
// one GTK calls while it iterates `owner` holds a BusyRun.
template <auto Set, typename Owner, typename Func>
void callback_install(Owner *owner, Func func, zend_fcall_info *fci, const char *origin) {
  if (!ZEND_FCI_INITIALIZED(*fci)) {
    Set(owner, nullptr, nullptr, nullptr);
  } else {
    Callback *cb = callback_new(&fci->function_name, origin, G_OBJECT(owner));
    teardown_track_notified(cb, G_OBJECT(owner), [](GObject *o) {
      Set(reinterpret_cast<Owner *>(o), nullptr, nullptr, nullptr);
    });
    Set(owner, func, cb, callback_notified_free);
  }
  callback_drain();  // the previous func's notify ran inside the setter
}

}  // namespace phpgtk
