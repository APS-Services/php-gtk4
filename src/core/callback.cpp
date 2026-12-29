#include "callback.h"

#include "error.h"
#include "globals.h"
#include "diagnostics.h"
#include "model.h"

#include <algorithm>
#include <vector>

namespace {
// Callables whose release was deferred by callback_free().
std::vector<zval> &graveyard() {
  return GTK4_G(callback_graveyard);
}

// qdata: the id of the callback run an object was constructed in (callback_mark_fresh()).
constexpr const char *FRESH_KEY = "php-gtk4-busy-epoch";

// Whether a signal of `obj` has a handler: something reacts when it changes.
bool listened(GObject *obj, const char *signal) {
  return g_signal_has_handler_pending(obj, g_signal_lookup(signal, G_OBJECT_TYPE(obj)), 0, FALSE) !=
         FALSE;
}

// What may feed an iteration GTK runs for a callback: a list model something listens to or that
// wraps another, a filter or sorter something listens to, a tree's row (expanding it changes the
// tree, which has no getter to ask instead).
bool feeds_iteration(GObject *obj) {
  if (GTK_IS_TREE_LIST_ROW(obj)) return true;
  if (GTK_IS_FILTER(obj) || GTK_IS_SORTER(obj)) return listened(obj, "changed");
  if (!G_IS_LIST_MODEL(obj)) return false;
  if (listened(obj, "items-changed")) return true;
  GParamSpec *pspec = g_object_class_find_property(G_OBJECT_GET_CLASS(obj), "model");
  if (pspec == nullptr || (pspec->flags & G_PARAM_READABLE) == 0 ||
      g_type_is_a(pspec->value_type, G_TYPE_LIST_MODEL) == FALSE) {
    return false;
  }
  GListModel *model = nullptr;
  g_object_get(obj, "model", &model, nullptr);
  if (model == nullptr) return false;
  g_object_unref(model);
  return true;
}
// Whether `model` is `obj` or wraps it: down the chain of the readable GListModel `model`
// properties of the models that wrap it (a selection, filter or sort model).
bool shows(GObject *model, GObject *obj) {
  // a cap: models wrapped in a circle would loop forever
  for (int depth = 0; model != nullptr && depth < 1000; depth++) {
    if (model == obj) return true;
    GParamSpec *pspec = g_object_class_find_property(G_OBJECT_GET_CLASS(model), "model");
    if (pspec == nullptr || (pspec->flags & G_PARAM_READABLE) == 0 ||
        g_type_is_a(pspec->value_type, G_TYPE_LIST_MODEL) == FALSE) {
      return false;
    }
    GObject *inner = nullptr;
    g_object_get(model, "model", &inner, nullptr);
    if (inner != nullptr) g_object_unref(inner);  // `model` keeps it
    model = inner;
  }
  return false;
}
}  // namespace

namespace phpgtk {

// Allocate a Callback holding an ADDREF'd copy of the (already validated) callable.
Callback *callback_new(zval *callable, const char *origin, GObject *busy) {
  // NOLINTNEXTLINE(bugprone-implicit-widening-of-multiplication-result) Zend emalloc macro
  auto *cb = static_cast<Callback *>(emalloc(sizeof(Callback)));
  ZVAL_COPY(&cb->callable, callable);
  cb->origin = origin;
  cb->source_id = 0;
  cb->busy = busy;
  return cb;
}

// GDestroyNotify-compatible: park the callable for callback_drain(), free the struct.
void callback_free(gpointer p) {
  auto *cb = static_cast<Callback *>(p);
  graveyard().push_back(cb->callable);
  efree(cb);
}

// GDestroyNotify of a notified callback: callback_free() for one teardown tracks.
void callback_notified_free(gpointer p) {
  teardown_untrack_notified(p);
  callback_free(p);
}

// Park a zval for callback_drain() (takes over the reference).
void callback_park(zval *zv) {
  graveyard().push_back(*zv);
}

// Release parked callables, unless the shutdown is releasing the holds (object_release_holds()).
void callback_drain() {
  if (!GTK4_G(releasing_holds)) callback_drain_parked();
}

// Release what is parked; re-entrant (a release may park more).
void callback_drain_parked() {
  while (!graveyard().empty()) {
    std::vector<zval> batch;
    batch.swap(graveyard());
    for (zval &zv : batch) zval_ptr_dtor(&zv);
  }
}

namespace {
// A return of the wrong type: one TypeError through the exception policy, as a throw would be.
void refuse_answer(const zval *retval, const char *origin, const char *type) {
  // a destructor callback_drain() ran threw (left pending in Rethrow mode) or exited: reported
  if (EG(exception) != nullptr) return;
  zend_type_error("%s(): Return value of the callback must be of type %s, %s returned", origin,
                  type, zend_zval_value_name(retval));
  report_pending_exception(origin);
}
}  // namespace

// A filter callback's answer (callback.h).
gboolean callback_answer_bool(const zval *retval, const char *origin) {
  if (Z_TYPE_P(retval) == IS_TRUE) return TRUE;
  if (Z_TYPE_P(retval) != IS_FALSE && !Z_ISUNDEF_P(retval)) refuse_answer(retval, origin, "bool");
  return FALSE;
}

// A compare callback's answer (callback.h).
int callback_answer_order(const zval *retval, const char *origin) {
  if (Z_TYPE_P(retval) == IS_LONG) return ZEND_NORMALIZE_BOOL(Z_LVAL_P(retval));
  if (!Z_ISUNDEF_P(retval)) refuse_answer(retval, origin, "int");
  return 0;
}

// Invoke the callable; a Throwable goes through the exception policy with cb->origin.
bool callback_invoke(Callback *cb, uint32_t argc, zval *args, zval *retval) {
  ZVAL_UNDEF(retval);
  if (Z_ISUNDEF(cb->callable)) return false;  // disarmed (core/teardown)
  if (!on_request_thread()) {
    refuse_foreign_thread(nullptr, cb->origin);
    return false;
  }
  if (EG(exception) != nullptr) {
    // Rethrow mode: an earlier callback threw and the Throwable is meant to stay pending
    // until the next return into PHP. In Log mode nothing but an exit stays pending, so this
    // one came from the trampoline itself (an argument conversion) and still owes the boundary
    // a report - it must not unwind through the GLib frame below us.
    if (exception_mode() == ExceptionMode::Log) report_pending_exception(cb->origin);
    return false;
  }
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;
  if (zend_fcall_info_init(&cb->callable, 0, &fci, &fcc, nullptr, nullptr) != SUCCESS) {
    diagnostic("php-gtk4: callback installed by %s is no longer callable", cb->origin);
    return false;
  }
  const char *origin = cb->origin;  // the call may free cb: a callable that removes itself
  fci.retval = retval;
  fci.params = args;
  fci.param_count = argc;
  ++GTK4_G(calls_from_c);
  call_php([&] { zend_call_function(&fci, &fcc); });
  if (Z_ISREF_P(retval)) zend_unwrap_reference(retval);  // a function &() returns a reference
  const bool ok = EG(exception) == nullptr;
  if (!ok) {
    zval_ptr_dtor(retval);
    ZVAL_UNDEF(retval);
    report_pending_exception(origin);
  }
  callback_drain();                          // the call may have replaced/removed callbacks
  if (ok) report_pending_exception(origin);  // from the destructor of one of those
  --GTK4_G(calls_from_c);  // after the destructors above, which are PHP below GLib's frames too
  return ok;
}

// Mark cb's busy object busy until the trampoline returns (callback.h); nothing off the request
// thread, where callback_invoke() runs no PHP and the module globals are not ours.
BusyRun::BusyRun(const Callback *cb)
    : BusyRun(cb != nullptr ? cb->busy : nullptr, cb != nullptr ? cb->origin : nullptr) {}

// The same for a vfunc GTK calls while it iterates (`busy` is its `$this`).
BusyRun::BusyRun(GObject *busy, const char *origin) {
  if (busy == nullptr || !on_request_thread()) return;
  before = EG(exception);
  // a box iterates only its own rows, unless it is bound to a model; a menu's tracker only menus
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_MENU_MODEL() macro expansion
  const bool menu = G_IS_MENU_MODEL(busy) != FALSE;
  const bool models =
      !menu && (!GTK_IS_WIDGET(busy) || g_object_get_data(busy, BOUND_MODEL_KEY) != nullptr);
  id = ++GTK4_G(busy_runs);
  GTK4_G(busy_objects).push_back({busy, origin, models, menu, id});
}

// The trampoline returns to GTK: the run is over. It need not be the innermost: a callback that
// suspended its fiber is still running (GTK iterates for it, the object stays busy), and one of a
// run started since may resume it. What the trampoline's own cleanup threw (a returned object's
// destructor changing what is iterated) has met no boundary yet: left pending in Log mode, it kept
// the next callback and every signal handler from running.
BusyRun::~BusyRun() {
  if (id == 0) return;
  std::vector<BusyEntry> &busy = GTK4_G(busy_objects);
  if (EG(exception) != nullptr && EG(exception) != before &&
      exception_mode() == ExceptionMode::Log) {
    report_pending_exception(std::ranges::find(busy, id, &BusyEntry::id)->origin);
  }
  std::erase_if(busy, [this](const BusyEntry &entry) { return entry.id == id; });
}

// Refuse a change to `obj` that GTK may be iterating or announcing now (callback.h).
bool callback_allows_change(GObject *obj, const char *what) {
  // a PHP handler of its items-changed, or of a model over it, runs: a handler GTK connected after
  // it (a view) would hear of this change before the one it is being told of, of rows gone (issue
  // 171)
  for (const ModelHandlerEntry &run : GTK4_G(model_handlers)) {
    if (!shows(run.model, obj) || !listened_after(run.model, run.handler)) continue;
    const bool own = run.model == obj;
    const char *name = what != nullptr ? what : get_active_function_name();
    // a PHP model announces a change it has made already (emit(), items_changed())
    const bool announcing = strncmp(name, "emit", 4) == 0 || strcmp(name, "items_changed") == 0;
    zend_throw_exception_ex(
        spl_ce_LogicException, 0,
        "%s%s: a handler of items-changed on %s%s%s is running, and one GTK connected after it has "
        "not heard of the change yet - %s",
        name, what != nullptr ? "" : "()", own ? "this " : "a ", G_OBJECT_TYPE_NAME(run.model),
        own ? "" : " over this model",
        announcing ? "announce it after the handler returns, and keep the items as last announced "
                     "until then"
                   : "change it after the handler returns, or connect the handler later");
    return false;
  }
  const std::vector<BusyEntry> &busy = GTK4_G(busy_objects);
  if (busy.empty()) return true;
  const auto own = std::ranges::find(busy, obj, &BusyEntry::obj);
  const BusyEntry *refusing = own != busy.end() ? &*own : nullptr;
  // fresh: built by a callback run still on the stack, so none of the iterations running then has
  // taken it over - but one started since (a filter model it built filtering it) may have
  const guint built_in = GPOINTER_TO_UINT(g_object_get_data(obj, FRESH_KEY));
  const bool fresh =
      built_in != 0 && std::ranges::find(busy, built_in, &BusyEntry::id) != busy.end();
  if (refusing == nullptr) {
    // ids grow inwards: the innermost iteration is the newest
    const auto iterating = std::ranges::find(busy.rbegin(), busy.rend(), true, &BusyEntry::models);
    // a fresh object is exempt only from the iterations already running when it was built
    if (iterating != busy.rend() && (!fresh || iterating->id > built_in) && feeds_iteration(obj)) {
      refusing = &*iterating;
    }
  }
  // GTK's menu tracker builds a menu's sections and submenus before it listens to the menu, so the
  // menu that answers may be inside the one changed (issue 170); a menu cannot name its parents
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_MENU_MODEL() macro expansion
  if (refusing == nullptr && G_IS_MENU_MODEL(obj)) {
    const auto answering = std::ranges::find(busy.rbegin(), busy.rend(), true, &BusyEntry::menu);
    if (answering != busy.rend() && (!fresh || answering->id > built_in)) refusing = &*answering;
  }
  if (refusing == nullptr) return true;
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "%s%s: GTK %s iterating this %s for the callback of %s, which is still "
                          "running - change it after the callback returns",
                          what != nullptr ? what : get_active_function_name(),
                          what != nullptr ? "" : "()", refusing->obj == obj ? "is" : "may be",
                          G_OBJECT_TYPE_NAME(obj), refusing->origin);
  return false;
}

// Stamp an object constructed while a callback runs with the innermost run's id.
void callback_mark_fresh(GObject *obj) {
  if (!GTK4_G(busy_objects).empty()) {
    // NOLINTNEXTLINE(performance-no-int-to-ptr) GLib's GUINT_TO_POINTER() macro expansion
    g_object_set_data(obj, FRESH_KEY, GUINT_TO_POINTER(GTK4_G(busy_objects).back().id));
  }
}

}  // namespace phpgtk
