#include "gsignal.h"
#include "callback.h"
#include "error.h"
#include "diagnostics.h"
#include "globals.h"
#include "marshal.h"
#include "object.h"
#include "subtype.h"
#include "teardown.h"

#include <algorithm>
#include <array>
#include <cstdint>
#include <mutex>
#include <vector>

namespace phpgtk {

struct PhpClosure {
  GClosure closure;  // must be first
  zval callable;     // keeps the handler alive
  // GLib-allocated: the shell, and with it this name, can outlive the request's Zend heap (a
  // GtkBuilder closure GTK still holds when RSHUTDOWN released its callable)
  char *signal_name;
  zend_fcall_info_cache fcc;  // the callable resolved once (php_closure_new), see there
  bool resolved;
  GThread *owner;     // the thread that made it: only there may its PHP half be released
  gulong handler_id;  // connect()'s, 0 for GtkBuilder's: tells an orphan from a newer closure
};

namespace {

// The callable as values: a reference is followed, and so is one inside a method callable
// ([&$target, 'method']). The call cache borrows from what this keeps, and a reference could be
// reassigned under it.
void own_callable(zval *dst, zval *callable) {
  ZVAL_DEREF(callable);
  if (Z_TYPE_P(callable) != IS_ARRAY) {
    ZVAL_COPY(dst, callable);
    return;
  }
  array_init_size(dst, zend_hash_num_elements(Z_ARRVAL_P(callable)));
  zend_ulong idx = 0;
  zend_string *key = nullptr;
  zval *item = nullptr;
  // NOLINTNEXTLINE(readability-math-missing-parentheses) Zend macro expansion
  ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(callable), idx, key, item) {
    ZVAL_DEREF(item);
    Z_TRY_ADDREF_P(item);
    if (key != nullptr) {
      zend_hash_update(Z_ARRVAL_P(dst), key, item);
    } else {
      zend_hash_index_update(Z_ARRVAL_P(dst), idx, item);
    }
  }
  ZEND_HASH_FOREACH_END();
}

// A closure GLib finalized on a thread of its own: a threaded type (object_threaded_type()) can
// drop its last reference on GLib's worker, and its closures finalize there. The Zend heap and the
// module globals belong to the thread that made the closure, so its PHP half waits here for that
// thread (closure_reap_orphans()). Process-wide because the worker that fills it has no globals.
struct Orphan {
  GClosure *closure;  // freed by now: only a key to untrack
  gulong handler_id;
  zval callable;
  char *signal_name;
  GThread *owner;
};
// Guards orphans(): the worker pushes, the closure's own thread takes.
std::mutex &orphans_lock() {
  static std::mutex lock;
  return lock;
}
// The closures waiting for their thread, every request's (each names its owner).
std::vector<Orphan> &orphans() {
  static std::vector<Orphan> list;
  return list;
}

// GClosure finalize notifier: untrack, release the callable and the signal name - or, on a thread
// other than the one that made the closure, hand them back to it.
void closure_finalize(gpointer, GClosure *c) {
  auto *pc = reinterpret_cast<PhpClosure *>(c);
  if (pc->owner != g_thread_self()) {
    const std::scoped_lock guard(orphans_lock());
    orphans().push_back({.closure = c,
                         .handler_id = pc->handler_id,
                         .callable = pc->callable,
                         .signal_name = pc->signal_name,
                         .owner = pc->owner});
    return;
  }
  teardown_untrack_closure(c);
  zval_ptr_dtor(&pc->callable);
  g_free(pc->signal_name);
}

// The handler's arguments: on the stack for the signals there are (GTK's widest takes five),
// on the heap for anything wider.
constexpr guint inline_args = 8;

// GClosure marshaller: GValue params -> zvals, call the handler, convert its return value.
void closure_marshal(GClosure *c, GValue *return_value, guint n_params, const GValue *params,
                     gpointer, gpointer) {
  auto *pc = reinterpret_cast<PhpClosure *>(c);
  const char *origin = pc->signal_name;
  // The emission sees the return type's zero (false, 0, null), as if the handler had answered
  // it: for GDBusAuthObserver::allow-mechanism that refuses the mechanism.
  if (!on_request_thread()) {
    refuse_foreign_thread(n_params > 0 ? g_type_name(G_VALUE_TYPE(&params[0])) : nullptr, origin);
    return;
  }

  // Rethrow mode: an earlier callback of this emission already threw; Zend
  // would not run this one anyway, and we must not touch the pending state.
  if (EG(exception) != nullptr) return;

  zend_fcall_info_cache per_call;
  if (!pc->resolved) {  // a __call trampoline (php_closure_new): resolve it for this call only
    zend_fcall_info fci;
    if (zend_fcall_info_init(&pc->callable, 0, &fci, &per_call, nullptr, nullptr) != SUCCESS) {
      diagnostic("php-gtk4: handler for '%s' is no longer callable", origin);
      return;
    }
  }
  zend_fcall_info_cache *fcc = pc->resolved ? &pc->fcc : &per_call;

  // Deliberately uninitialised: to_php() writes every slot the loop below counts in `filled`
  // (it sets rv even when it throws), nothing reads past that, and zeroing eight zvals is not
  // free on a path that runs for every emission.
  // NOLINTNEXTLINE(cppcoreguidelines-pro-type-member-init) see above
  std::array<zval, inline_args> inline_storage;
  zval *args = n_params <= inline_args
                   ? inline_storage.data()
                   : static_cast<zval *>(safe_emalloc(n_params, sizeof(zval), 0));
  uint32_t filled = 0;
  for (guint i = 0; i < n_params; i++) {
    to_php(&params[i], &args[i]);
    filled++;
    if (EG(exception) != nullptr) break;  // unsupported type: reported below
  }
  // a per-call trampoline is freed by the call it was made for; without that call, here
  if (EG(exception) != nullptr && !pc->resolved) zend_release_fcall_info_cache(&per_call);
  if (EG(exception) == nullptr) {
    zval retval;
    ZVAL_UNDEF(&retval);
    zend_call_known_fcc(fcc, &retval, n_params, args, nullptr);
    if (Z_ISREF(retval)) zend_unwrap_reference(&retval);  // a function &() returns a reference

    // A handler without a return statement is the common case: its null leaves the signal's
    // return value as it stands (the type's zero unless an earlier handler set it) instead of
    // being converted and refused.
    if (EG(exception) == nullptr && return_value != nullptr && !Z_ISUNDEF(retval) &&
        !Z_ISNULL(retval) && G_VALUE_TYPE(return_value) != G_TYPE_INVALID) {
      GValue tmp = G_VALUE_INIT;
      if (to_gvalue(&retval, G_VALUE_TYPE(return_value), &tmp)) {
        g_value_copy(&tmp, return_value);
        g_value_unset(&tmp);
      }
    }
    zval_ptr_dtor(&retval);
  }
  for (uint32_t i = 0; i < filled; i++) zval_ptr_dtor(&args[i]);
  if (args != inline_storage.data()) efree(args);

  // Whatever happened above - marshalling, the handler, the return conversion -
  // goes through the exception policy; nothing unwinds into GLib.
  report_pending_exception(origin);
}

// A signal whose class handler takes (text, length) - GtkTextBuffer::insert-text,
// GtkEditable::insert-text - reads `length` bytes of `text` without looking: the methods bound
// that pair (check_text_len) and so does emit(), or a length past the string was a heap
// over-read inside GTK's own handler. Checked on the converted values, so a weak caller's '9'
// or 9.0 is the same gint as 9, and a null text is refused outright. False with a ValueError
// pending, numbered as emit()'s argument.
bool text_lengths_fit(const GValue *params, uint32_t argc) {
  for (uint32_t i = 1; i < argc; i++) {
    const GValue *text = &params[i - 1];
    const GValue *length = &params[i];
    if (G_TYPE_FUNDAMENTAL(G_VALUE_TYPE(text)) != G_TYPE_STRING) continue;
    zend_long len = 0;
    switch (G_TYPE_FUNDAMENTAL(G_VALUE_TYPE(length))) {
      case G_TYPE_INT:
        len = g_value_get_int(length);
        break;
      case G_TYPE_LONG:
        len = g_value_get_long(length);
        break;
      case G_TYPE_INT64:
        len = static_cast<zend_long>(g_value_get_int64(length));
        break;
      default:
        continue;
    }
    const char *str = g_value_get_string(text);
    if (str == nullptr) {  // nothing to measure: GTK would take strlen(NULL) or read NULL
      zend_argument_value_error(i + 1, "must not be null when a length follows it");
      return false;
    }
    const auto size = static_cast<zend_long>(strlen(str));
    if (len == -1 || (len >= 0 && len <= size)) continue;
    zend_argument_value_error(i + 2,
                              "must be -1 or between 0 and the byte length of the string before "
                              "it (" ZEND_LONG_FMT ")",
                              size);
    return false;
  }
  return true;
}

// items-changed (position, removed, added) on a GListModel or GMenuModel, checked like the
// items_changed() methods (ARG_PRECONDITIONS, gen/gir/config.php): a GtkListView or menu tracker
// trusts the counts, and a range the model does not have was a SIGSEGV or an abort there. The
// model holds at least `position + added` items now; one GTK implements announces its own
// changes, so only an unchanged range (removed == added) can be re-announced - a model or menu
// whose count PHP answers may have changed. False with a ValueError (or the exception PHP's
// get_n_items() threw) pending, numbered as emit()'s argument.
bool items_change_fits(GObject *obj, const GSignalQuery &query, const GValue *params) {
  const bool list = query.itype == G_TYPE_LIST_MODEL;  // guint counts; a GMenuModel's are gint
  auto count = [&](guint i) -> gint64 {
    return list ? gint64{g_value_get_uint(&params[i])} : gint64{g_value_get_int(&params[i])};
  };
  const std::array<gint64, 3> counts{count(0), count(1), count(2)};  // position, removed, added
  for (guint i = 0; i < counts.size(); i++) {
    if (counts.at(i) < 0) {
      zend_argument_value_error(i + 2, "must not be negative");
      return false;
    }
  }
  const auto [position, removed, added] = counts;
  const gint64 n_items = list ? gint64{g_list_model_get_n_items(G_LIST_MODEL(obj))}
                              : gint64{g_menu_model_get_n_items(G_MENU_MODEL(obj))};
  if (EG(exception) != nullptr) return false;  // a get_n_items() PHP answers threw
  if (position + added > n_items) {
    zend_argument_value_error(4,
                              "plus argument #2 (the position) must not pass the end of the "
                              "model (%" G_GINT64_FORMAT " items)",
                              n_items);
    return false;
  }
  const bool php_counts =
      list ? php_implements(G_OBJECT_TYPE(obj), G_TYPE_LIST_MODEL) : php_counts_menu(obj);
  if (removed != added && !php_counts) {
    zend_argument_value_error(3,
                              "must equal argument #4 (the added count): this model announces "
                              "its own changes, only an unchanged range can be re-announced");
    return false;
  }
  return true;
}

// Arguments a class handler trusts its emitter with, where GTK's own emitters only ever pass
// what fits: a current iterator of the buffer the signal is on (GtkTextBuffer's handlers edit
// through it: another buffer's iterator was a SIGSEGV, a stale one a GTK warning), a page of the
// notebook (switch-page looked the child up and used the miss), a step GtkFlowBox::move-cursor
// handles (any other is an abort), a sequence the gesture tracks (GtkGesture's
// begin/update/end/cancel/sequence-state-changed: GtkGestureLongPress::update read the point of an
// untracked one uninitialised), the counts of an items-changed (items_change_fits()). False with a
// ValueError pending, numbered as emit()'s argument.
bool arguments_fit_handler(GObject *obj, const GSignalQuery &query, const GValue *params) {
  const bool text_buffer = g_type_is_a(G_OBJECT_TYPE(obj), GTK_TYPE_TEXT_BUFFER) != FALSE;
  for (guint i = 0; i < query.n_params && text_buffer; i++) {
    if (G_VALUE_TYPE(&params[i]) != GTK_TYPE_TEXT_ITER) continue;
    const auto *iter = static_cast<const GtkTextIter *>(g_value_get_boxed(&params[i]));
    GtkTextBuffer *owner = nullptr;
    if (iter != nullptr) {
      const QuietProbe quiet;  // a stale iterator: GTK warns and answers NULL, refused below
      owner = gtk_text_iter_get_buffer(iter);
    }
    if (iter != nullptr && owner == nullptr) {
      zend_argument_value_error(i + 2,
                                "must be an iterator made since the buffer's last change "
                                "(a change makes every iterator stale)");
      return false;
    }
    if (owner != GTK_TEXT_BUFFER(obj)) {
      zend_argument_value_error(i + 2, "must be an iterator of this GtkTextBuffer");
      return false;
    }
  }
  if ((query.itype == G_TYPE_LIST_MODEL || query.itype == G_TYPE_MENU_MODEL) &&
      g_strcmp0(query.signal_name, "items-changed") == 0 &&
      !items_change_fits(obj, query, params)) {
    return false;
  }
  if (query.itype == GTK_TYPE_NOTEBOOK && g_strcmp0(query.signal_name, "switch-page") == 0) {
    auto *child = static_cast<GtkWidget *>(g_value_get_object(&params[0]));
    if (child == nullptr || gtk_notebook_page_num(GTK_NOTEBOOK(obj), child) == -1) {
      zend_argument_value_error(2, "must be a page of this GtkNotebook");
      return false;
    }
  }
  if (query.itype == GTK_TYPE_GESTURE && query.n_params > 0 &&
      (query.param_types[0] & ~G_SIGNAL_TYPE_STATIC_SCOPE) == GDK_TYPE_EVENT_SEQUENCE) {
    auto *sequence = static_cast<GdkEventSequence *>(g_value_get_boxed(&params[0]));
    if (gtk_gesture_handles_sequence(GTK_GESTURE(obj), sequence) == FALSE) {
      zend_argument_value_error(2, "must be a sequence this %s tracks (only input starts one)",
                                G_OBJECT_TYPE_NAME(obj));
      return false;
    }
  }
  if (query.itype == GTK_TYPE_FLOW_BOX && g_strcmp0(query.signal_name, "move-cursor") == 0) {
    switch (g_value_get_enum(&params[0])) {
      case GTK_MOVEMENT_VISUAL_POSITIONS:
      case GTK_MOVEMENT_DISPLAY_LINES:
      case GTK_MOVEMENT_PAGES:
      case GTK_MOVEMENT_BUFFER_ENDS:
        break;
      default:
        zend_argument_value_error(2,
                                  "must be a step GtkFlowBox handles (VISUAL_POSITIONS, "
                                  "DISPLAY_LINES, PAGES or BUFFER_ENDS)");
        return false;
    }
  }
  return true;
}

// Signals emit() refuses, found by RobustnessTest's signal sweep: their class handlers crash,
// abort or complain when a script emits them. Keyed on the class that owns the signal, so a
// subclass signal of the same name is not caught.
enum class EmitNeeds : std::uint8_t {
  Gtk,       // never emitted by hand: GTK emits it itself while it changes the state the handler
             // then asserts, which the methods in `hint` do
  Root,      // the widget in a window: the handler forwards to get_root()
  Focus,     // a focused widget in the widget's window: GtkPopover passes it on unchecked
  Realized,  // the widget realized, in a shown window (GtkPaned finds no realized panes otherwise)
  WebKit,    // like Gtk, for a WebKit signal: WebKit emits it itself, from the methods in `hint`
};
struct EmitRule {
  GType (*owner)();
  const char *signal;
  EmitNeeds needs;
  const char *hint;
};
// WebKit's types by name: nothing outside src/WebKit/ may include a WebKit header, and a build
// without WebKit answers 0, which no signal's owner is.
GType webkit_color_chooser_request_type() {
  return g_type_from_name("WebKitColorChooserRequest");
}

constexpr EmitRule emit_rules[] = {
    {.owner = gtk_widget_get_type,
     .signal = "realize",
     .needs = EmitNeeds::Gtk,
     .hint = "realize()"},
    {.owner = gtk_widget_get_type,
     .signal = "unrealize",
     .needs = EmitNeeds::Gtk,
     .hint = "unrealize()"},
    {.owner = gtk_widget_get_type,
     .signal = "map",
     .needs = EmitNeeds::Gtk,
     .hint = "set_visible() in a shown window"},
    {.owner = gtk_widget_get_type,
     .signal = "unmap",
     .needs = EmitNeeds::Gtk,
     .hint = "set_visible() in a shown window"},
    {.owner = gtk_widget_get_type,
     .signal = "show",
     .needs = EmitNeeds::Gtk,
     .hint = "set_visible()"},
    {.owner = gtk_widget_get_type,
     .signal = "hide",
     .needs = EmitNeeds::Gtk,
     .hint = "set_visible()"},
    {.owner = gtk_application_get_type,
     .signal = "window-added",
     .needs = EmitNeeds::Gtk,
     .hint = "add_window()"},
    {.owner = gtk_application_get_type,
     .signal = "window-removed",
     .needs = EmitNeeds::Gtk,
     .hint = "remove_window()"},
    {.owner = g_application_get_type,
     .signal = "startup",
     .needs = EmitNeeds::Gtk,
     .hint = "register(), run()"},
    {.owner = g_application_get_type,
     .signal = "shutdown",
     .needs = EmitNeeds::Gtk,
     .hint = "run()"},
    {.owner = gtk_widget_get_type,
     .signal = "move-focus",
     .needs = EmitNeeds::Root,
     .hint = nullptr},
    {.owner = gtk_popover_get_type,
     .signal = "activate-default",
     .needs = EmitNeeds::Focus,
     .hint = nullptr},
    {.owner = gtk_paned_get_type,
     .signal = "cycle-handle-focus",
     .needs = EmitNeeds::Realized,
     .hint = nullptr},
    {.owner = gtk_text_get_type,
     .signal = "insert-emoji",
     .needs = EmitNeeds::Realized,
     .hint = nullptr},
    {.owner = gtk_text_view_get_type,
     .signal = "insert-emoji",
     .needs = EmitNeeds::Realized,
     .hint = nullptr},
    // WebKit's handler ends the chooser and drops its reference to the request: a second
    // finished, after the page's chooser has gone, unrefs what is no longer an object
    {.owner = webkit_color_chooser_request_type,
     .signal = "finished",
     .needs = EmitNeeds::WebKit,
     .hint = "finish(), cancel()"},
};

// What `needs` asks of the widget `obj` that it lacks, or nullptr (Gtk/WebKit: nothing PHP can
// meet).
const char *unmet_need(GObject *obj, EmitNeeds needs) {
  switch (needs) {
    case EmitNeeds::Gtk:
    case EmitNeeds::WebKit:
      return nullptr;
    case EmitNeeds::Root:
      return gtk_widget_get_root(GTK_WIDGET(obj)) == nullptr ? "in a window" : nullptr;
    case EmitNeeds::Focus: {
      GtkRoot *root = gtk_widget_get_root(GTK_WIDGET(obj));
      // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WINDOW() macro expansion
      if (!GTK_IS_WINDOW(root) || gtk_window_get_focus(GTK_WINDOW(root)) == nullptr) {
        return "in a window that has a focused widget";
      }
      return nullptr;
    }
    case EmitNeeds::Realized:
      return gtk_widget_get_realized(GTK_WIDGET(obj)) == FALSE ? "realized (in a shown window)"
                                                               : nullptr;
  }
  return nullptr;
}
}  // namespace

// Throws (naming `caller`) and answers false when `query` is a signal emit_rules refuses here, or
// a change to what a running sort, filter or create callback iterates (callback_allows_change()).
bool emit_allowed(GObject *obj, const GSignalQuery &query, const char *caller) {
  // emitting a list model's, filter's or sorter's change by hand is a change like any other
  const bool change =
      (query.itype == G_TYPE_LIST_MODEL && g_strcmp0(query.signal_name, "items-changed") == 0) ||
      ((query.itype == GTK_TYPE_FILTER || query.itype == GTK_TYPE_SORTER) &&
       g_strcmp0(query.signal_name, "changed") == 0);
  if (change && !callback_allows_change(obj, caller)) return false;
  const auto *rule = std::ranges::find_if(emit_rules, [&query](const EmitRule &r) {
    return query.itype == r.owner() && g_strcmp0(query.signal_name, r.signal) == 0;
  });
  if (rule == std::ranges::end(emit_rules)) return true;
  const char *owner = g_type_name(query.itype);
  if (rule->needs == EmitNeeds::Gtk || rule->needs == EmitNeeds::WebKit) {
    zend_throw_exception_ex(spl_ce_LogicException, 0, "%s: %s::%s is run by %s (%s), not emitted",
                            caller, owner, query.signal_name,
                            rule->needs == EmitNeeds::Gtk ? "GTK" : "WebKit", rule->hint);
    return false;
  }
  const char *needed = unmet_need(obj, rule->needs);
  if (needed == nullptr) return true;
  zend_throw_exception_ex(spl_ce_LogicException, 0, "%s: %s::%s needs the widget %s", caller, owner,
                          query.signal_name, needed);
  return false;
}

// A floating GClosure around a PHP callable, marshalled like a signal handler. connect() sinks it
// into the instance; GtkBuilder's scope hands it to GTK, which does the same.
GClosure *php_closure_new(zval *callable, zend_string *origin) {
  closure_reap_orphans();
  auto *pc = reinterpret_cast<PhpClosure *>(g_closure_new_simple(sizeof(PhpClosure), nullptr));
  own_callable(&pc->callable, callable);
  pc->signal_name = g_strdup(ZSTR_VAL(origin));
  pc->owner = g_thread_self();
  pc->handler_id = 0;
  // Resolve the callable now, not per emission. The cache points at what `callable` already
  // keeps alive (a closure, its bound object, a method's class) for exactly as long as the
  // closure lives, so it takes no references of its own (zend_fcc_addref() would add one that
  // the disconnect or the emitter's dispose does not give back). A __call trampoline is per-call
  // scratch and is resolved at each emission instead.
  // Relies on what zend_fcall_info_init() fills: re-check on every PHP minor (docs/DESIGN.md).
  zend_fcall_info fci;
  pc->fcc = empty_fcall_info_cache;
  pc->resolved = zend_fcall_info_init(callable, 0, &fci, &pc->fcc, nullptr, nullptr) == SUCCESS;
  if (pc->resolved &&
      (pc->fcc.function_handler->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE) != 0) {
    zend_release_fcall_info_cache(&pc->fcc);  // the trampoline was made for a call that never comes
    pc->fcc = empty_fcall_info_cache;         // no pointer to the freed trampoline stays behind
    pc->resolved = false;
  }
  g_closure_add_finalize_notifier(&pc->closure, nullptr, closure_finalize);
  g_closure_set_marshal(&pc->closure, closure_marshal);
  return &pc->closure;
}

// Release the PHP half of the closures GLib finalized on another thread (closure_finalize()) that
// this thread made. At every new closure and at RSHUTDOWN, before teardown walks the registry.
void closure_reap_orphans() {
  std::vector<Orphan> mine;
  {
    const std::scoped_lock guard(orphans_lock());
    std::vector<Orphan> &all = orphans();
    const GThread *self = g_thread_self();
    std::erase_if(all, [&](const Orphan &o) {
      if (o.owner != self) return false;
      mine.push_back(o);
      return true;
    });
  }
  for (Orphan &o : mine) {
    teardown_untrack_closure(o.closure, o.handler_id);
    zval_ptr_dtor(&o.callable);
    g_free(o.signal_name);
  }
}

// The callable `closure` (one of php_closure_new()'s) keeps.
zval *php_closure_callable(GClosure *closure) {
  return &reinterpret_cast<PhpClosure *>(closure)->callable;
}

// RSHUTDOWN: the callable goes now, the GClosure shell whenever its last holder drops it.
void php_closure_release(GClosure *closure) {
  auto *pc = reinterpret_cast<PhpClosure *>(closure);
  if (Z_ISUNDEF(pc->callable)) return;
  zval callable;
  ZVAL_COPY_VALUE(&callable, &pc->callable);
  ZVAL_UNDEF(&pc->callable);
  zval_ptr_dtor(&callable);
}

// Shared body of GObject::connect() / connect_after().
void signal_connect_method(INTERNAL_FUNCTION_PARAMETERS, bool after) {
  zend_string *signal;
  zend_fcall_info fci;
  zend_fcall_info_cache fcc;

  ZEND_PARSE_PARAMETERS_START(2, 2)
  Z_PARAM_STR(signal)
  Z_PARAM_FUNC(fci, fcc)
  ZEND_PARSE_PARAMETERS_END();

  GObject *obj = self_object(execute_data, G_TYPE_OBJECT, after ? "connect_after" : "connect");
  if (obj == nullptr) RETURN_THROWS();
  // A name that ends at a NUL would connect to a different, existing signal without saying so.
  if (!check_utf8(signal, 1)) RETURN_THROWS();

  guint signal_id = 0;
  GQuark detail = 0;
  if (!g_signal_parse_name(ZSTR_VAL(signal), G_OBJECT_TYPE(obj), &signal_id, &detail, TRUE)) {
    zend_argument_value_error(1, "unknown signal '%s' on %s", ZSTR_VAL(signal),
                              G_OBJECT_TYPE_NAME(obj));
    RETURN_THROWS();
  }

  GClosure *closure = php_closure_new(&fci.function_name, signal);
  gulong id = g_signal_connect_closure_by_id(obj, signal_id, detail, closure, after);
  if (id == 0) {  // GLib refused (it warned): the closure is ours to drop, nothing to track
    g_closure_sink(g_closure_ref(closure));
    g_closure_unref(closure);
    zend_argument_value_error(1, "could not connect to signal '%s' on %s", ZSTR_VAL(signal),
                              G_OBJECT_TYPE_NAME(obj));
    RETURN_THROWS();
  }
  reinterpret_cast<PhpClosure *>(closure)->handler_id = id;
  teardown_track_closure(closure, obj, id);
  RETURN_LONG(static_cast<zend_long>(id));
}

// Claims the mark signal_emit_method() leaves for the emission it starts (see gsignal.h).
bool emission_from_php(gpointer instance, guint signal_id) {
  if (GTK4_G(php_emission_instance) != instance || GTK4_G(php_emission_signal) != signal_id)
    return false;
  GTK4_G(php_emission_instance) = nullptr;
  GTK4_G(php_emission_signal) = 0;
  return true;
}

// Body of GObject::emit(): validates the signal, converts the arguments, g_signal_emitv().
void signal_emit_method(INTERNAL_FUNCTION_PARAMETERS) {
  zend_string *signal;
  zval *args = nullptr;
  uint32_t argc = 0;
  ZEND_PARSE_PARAMETERS_START(1, -1)
  Z_PARAM_STR(signal)
  Z_PARAM_VARIADIC('*', args, argc)
  ZEND_PARSE_PARAMETERS_END();

  GObject *obj = phpgtk::self_object(execute_data, G_TYPE_OBJECT, "emit");
  if (obj == nullptr) RETURN_THROWS();
  if (!check_utf8(signal, 1)) RETURN_THROWS();

  guint signal_id = 0;
  GQuark detail = 0;
  if (!g_signal_parse_name(ZSTR_VAL(signal), G_OBJECT_TYPE(obj), &signal_id, &detail, TRUE)) {
    zend_argument_value_error(1, "unknown signal '%s' on %s", ZSTR_VAL(signal),
                              G_OBJECT_TYPE_NAME(obj));
    RETURN_THROWS();
  }
  GSignalQuery query;
  g_signal_query(signal_id, &query);
  if (query.n_params != argc) {
    zend_argument_count_error("signal '%s' takes %u argument(s), %u given", ZSTR_VAL(signal),
                              query.n_params, argc);
    RETURN_THROWS();
  }

  // instance + params
  auto *values = static_cast<GValue *>(safe_emalloc(argc + 1, sizeof(GValue), 0));
  // NOLINTNEXTLINE(readability-math-missing-parentheses) G_VALUE_INIT expands to a brace list
  for (uint32_t i = 0; i <= argc; i++) values[i] = G_VALUE_INIT;
  g_value_init(&values[0], G_OBJECT_TYPE(obj));
  g_value_set_object(&values[0], obj);
  bool ok = true;
  for (uint32_t i = 0; i < argc && ok; i++) {
    ok = phpgtk::to_gvalue(&args[i], query.param_types[i] & ~G_SIGNAL_TYPE_STATIC_SCOPE,
                           &values[i + 1]);
  }
  // after the conversion: a value of the wrong type is a TypeError on a refused signal too
  ok = ok && emit_allowed(obj, query, "emit()") && text_lengths_fit(values + 1, argc) &&
       arguments_fit_handler(obj, query, values + 1);
  if (ok) {
    GValue ret = G_VALUE_INIT;
    const GType rtype = query.return_type & ~G_SIGNAL_TYPE_STATIC_SCOPE;
    if (rtype != G_TYPE_NONE) g_value_init(&ret, rtype);
    GTK4_G(php_emission_instance) = obj;  // emission_from_php()
    GTK4_G(php_emission_signal) = signal_id;
    g_signal_emitv(values, signal_id, detail, rtype != G_TYPE_NONE ? &ret : nullptr);
    GTK4_G(php_emission_instance) = nullptr;
    GTK4_G(php_emission_signal) = 0;
    if (rtype != G_TYPE_NONE) {
      if (EG(exception) == nullptr) phpgtk::to_php(&ret, return_value);
      g_value_unset(&ret);
    }
  }
  for (uint32_t i = 0; i <= argc; i++) {
    if (G_IS_VALUE(&values[i])) g_value_unset(&values[i]);
  }
  efree(values);
  if (EG(exception) != nullptr) RETURN_THROWS();  // Rethrow mode, or a conversion error
}

// Body of GObject::list_signals(): g_signal_list_ids() over the type chain and the interfaces.
void signal_list_method(INTERNAL_FUNCTION_PARAMETERS) {
  ZEND_PARSE_PARAMETERS_NONE();
  GObject *obj = phpgtk::self_object(execute_data, G_TYPE_OBJECT, "list_signals");
  if (obj == nullptr) RETURN_THROWS();
  std::vector<GType> types;
  for (GType t = G_OBJECT_TYPE(obj); t != 0; t = g_type_parent(t)) types.push_back(t);
  guint n_ifaces = 0;
  GType *ifaces = g_type_interfaces(G_OBJECT_TYPE(obj), &n_ifaces);
  for (guint i = 0; i < n_ifaces; i++) types.push_back(ifaces[i]);
  g_free(ifaces);
  array_init(return_value);
  for (const GType t : types) {
    // g_signal_list_ids() wants the type's class (or default vtable) loaded; the instance's own
    // chain is, an interface's default vtable may not be yet
    const bool iface = G_TYPE_IS_INTERFACE(t) == TRUE;
    gpointer klass = iface ? g_type_default_interface_ref(t) : g_type_class_ref(t);
    guint n_ids = 0;
    guint *ids = g_signal_list_ids(t, &n_ids);
    for (guint i = 0; i < n_ids; i++) {
      GSignalQuery q;
      g_signal_query(ids[i], &q);
      zval entry;
      array_init(&entry);
      zval params;
      array_init(&params);
      for (guint p = 0; p < q.n_params; p++) {
        add_next_index_string(&params, g_type_name(q.param_types[p] & ~G_SIGNAL_TYPE_STATIC_SCOPE));
      }
      add_assoc_zval(&entry, "params", &params);
      const GType ret = q.return_type & ~G_SIGNAL_TYPE_STATIC_SCOPE;
      if (ret == G_TYPE_NONE) {
        add_assoc_null(&entry, "return");
      } else {
        add_assoc_string(&entry, "return", g_type_name(ret));
      }
      add_assoc_bool(&entry, "action", (q.signal_flags & G_SIGNAL_ACTION) != 0);
      add_assoc_bool(&entry, "detailed", (q.signal_flags & G_SIGNAL_DETAILED) != 0);
      add_assoc_zval(return_value, q.signal_name, &entry);
    }
    g_free(ids);
    if (iface) {
      g_type_default_interface_unref(klass);
    } else {
      g_type_class_unref(klass);
    }
  }
}

}  // namespace phpgtk
