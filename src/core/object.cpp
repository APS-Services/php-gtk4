#include "object.h"
#include "action.h"
#include "callback.h"
#include "error.h"
#include "globals.h"
#include "teardown.h"
#include "diagnostics.h"
#include "marshal.h"
#include "subtype.h"
#include <algorithm>
#include <array>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace phpgtk {

namespace {
zend_object_handlers handlers;
// The same plus dtor_obj, for a class with a __destruct only: any dtor_obj but Zend's own sends a
// collected cycle down the GC's slower destructor path, which every handle cycle paid for.
zend_object_handlers destructing_handlers;

// GType name -> class (MINIT-filled). Plain function-static: destroyed when the module is
// unloaded, holds no Zend resources (class entries belong to the engine), so that is safe.
std::unordered_map<std::string, zend_class_entry *> &registry() {
  static std::unordered_map<std::string, zend_class_entry *> map;
  return map;
}

// GType per registered class (for GListStore item types etc.).
std::unordered_map<zend_class_entry *, GType> &gtypes() {
  static std::unordered_map<zend_class_entry *, GType> map;
  return map;
}
// GType -> class (the inverse of gtypes(), for parameter parsing by *_TYPE_* macro).
std::unordered_map<GType, zend_class_entry *> &classes() {
  static std::unordered_map<GType, zend_class_entry *> map;
  return map;
}

// qdata key under which a GObject stores the pointer to its PHP handle.
GQuark handle_quark() {
  static GQuark q = g_quark_from_static_string("php-gtk4-handle");
  return q;
}

// qdata key of a GObject object_borrow_from_owner() handed out: a GWeakRef to its owner.
GQuark borrowed_from_quark() {
  static GQuark q = g_quark_from_static_string("php-gtk4-borrowed-from");
  return q;
}

// GDestroyNotify of that qdata.
void free_weak_ref(gpointer data) {
  auto *weak = static_cast<GWeakRef *>(data);
  g_weak_ref_clear(weak);
  g_free(weak);
}
}  // namespace

// The handle registered on a GObject (qdata), nullptr if none.
Object *object_handle(GObject *obj) {
  return static_cast<Object *>(g_object_get_qdata(obj, handle_quark()));
}

// subtype.cpp instance_init: bind a handle under construction (no reference yet).
void object_prebind(Object *self, GObject *obj) {
  if (self->obj != nullptr) return;  // a deeper PHP level's instance_init already did it
  self->obj = obj;
  g_object_set_qdata(obj, handle_quark(), self);
}

namespace {

// True while `self` is only pre-bound to this very object (subtype construction: obj set
// by instance_init, no reference yet). A second attach of the same object is nothing else.
bool prebound(const Object *self, const GObject *obj) {
  return self->obj == obj;
}

// The GObject takes a reference on the zend_object: PHP-side state survives while GTK
// holds the C object.
void hold(Object *self) {
  if (self->held || self->obj == nullptr || GTK4_G(shutting_down)) return;  // no obj: in detach()
  self->held = true;
  GTK4_G(held).insert(self);
  GC_ADDREF(&self->std);
}

// Drop that reference. Runs inside the g_object_unref() that made ours the last ref; when
// it was also the last PHP reference the handle is freed right here (free_obj -> detach ->
// remove_toggle_ref -> finalize). GLib does not touch the object after calling the
// toggle notify, so the nested finalize is fine - it is how every toggle-ref binding
// (PyGObject, gjs) releases wrappers, and it keeps release deterministic ("the store
// dropped the item, the payload is gone").
// Releasing a handle may run a PHP __destruct. Inside a main-loop dispatch (no PHP frame
// below us: GTK finalizing widgets in a frame, a store dropping items) a Throwable from it
// would stay pending inside GLib, so it goes through the exception boundary like any other
// callback's. With a PHP frame below (a method that made GTK let go) it propagates by itself.
// Only what the release raised: one already in flight (`before`) is the running PHP frame's, freed
// as it unwinds a callback, and taking it would skip its catch - or resume the frame after exit().
// Nor when the VM freed it in PHP code (an unset(), a frame unwinding inside a loop callback): the
// Throwable propagates there, to that code's catch, like any destructor's (Zend's own test).
void settle_destructor_exception(const zend_object *before) {
  if (EG(exception) == nullptr || EG(exception) == before || g_main_depth() == 0) return;
  const zend_execute_data *frame = EG(current_execute_data);
  if (frame != nullptr && frame->func != nullptr && ZEND_USER_CODE(frame->func->common.type))
    return;
  report_pending_exception("__destruct");
}

// Drop the GObject's reference on the handle (see hold()); frees it if PHP had let go too
// (dtor_obj and free_obj settle what that runs). `releasing` tells free_obj() that a GTK frame is
// below: what else goes with the handle must not take a widget from under it (spare_widget()).
void release_hold(Object *self) {
  if (!self->held) return;
  self->held = false;
  GTK4_G(held).erase(self);
  if (GTK4_G(releasing_holds)) {  // never inside a GTK frame then: object_release_holds()
    zval handle;
    ZVAL_OBJ(&handle, &self->std);
    callback_park(&handle);
    return;
  }
  // its own entry, not the last: a __destruct() may suspend its fiber and end after a later release
  GTK4_G(releasing).push_back(self);
  OBJ_RELEASE(&self->std);
  std::erase(GTK4_G(releasing), self);
}

// The last reference of the widgets spare_widget() kept, on the main loop or at the shutdown.
// shortcut: a nested main loop PHP runs from a handler of that very GTK call gets here too early,
// as every release did before; remember the frame and wait for it if that ever shows up.
gboolean drop_spared_widgets(gpointer) {
  if (!on_request_thread()) return G_SOURCE_REMOVE;
  while (!GTK4_G(spared_widgets).empty()) {
    std::vector<GtkWidget *> widgets;
    widgets.swap(GTK4_G(spared_widgets));  // their dispose may spare more
    for (GtkWidget *widget : widgets) {
      const zend_object *before = EG(exception);
      g_object_unref(widget);
      callback_drain();
      // a __destruct() its closures held: pending, it kept every later callback from running
      if (EG(exception) != before) report_pending_exception("__destruct");
    }
  }
  return G_SOURCE_REMOVE;
}

// A handle freed because GTK let go of another one (its property, its owner link, a variable of a
// signal handler of it): GTK may be at this widget. A cell's child kept its row by a property, and
// the column taking the child out of each cell of a row that had left the list freed the cell it
// was at. So our reference on the widget stays until GTK is done; the handle, its properties and
// __destruct() go now as ever.
void spare_widget(GObject *obj) {
  if (GTK4_G(spared_widgets).empty()) g_idle_add(drop_spared_widgets, nullptr);
  GTK4_G(spared_widgets).push_back(GTK_WIDGET(g_object_ref(obj)));
}
}  // namespace

// RSHUTDOWN, before the handlers go: see object.h.
void object_drop_spared_widgets() {
  GTK4_G(releasing).clear();  // a fatal error's longjmp may have left release_hold()
  // after one the engine refuses to run the handlers: object_release_holds() drops them, without
  if (!CG(unclean_shutdown)) drop_spared_widgets(nullptr);
}

// RSHUTDOWN: drop every hold (freeing handles only GTK still referenced) and refuse new ones.
// Until the last one is dropped a handle whose hold went may be all that keeps an object GTK is
// using: letting go of a window made GTK take the child out of each cell of a column, the child's
// handle went, its owner link and properties with it, and that freed the cell GTK was at (issue
// 161). So release_hold() parks the handle meanwhile, and it goes here, with no GTK frame below.
void object_release_holds() {
  GTK4_G(shutting_down) = true;
  GTK4_G(releasing_holds) = true;
  drop_spared_widgets(nullptr);  // the teardown's own; from here on nothing is spared
  callback_drain_parked();
  while (!GTK4_G(held).empty()) {
    release_hold(*GTK4_G(held).begin());
    callback_drain_parked();
  }
  GTK4_G(releasing_holds) = false;
}

// RINIT: holding is allowed again for the new request.
void object_request_init() {
  GTK4_G(shutting_down) = false;
  GTK4_G(releasing_holds) = false;  // a fatal error's longjmp may have left object_release_holds()
}

namespace {

// A worker thread's release (on_toggle()), on the main loop: does it still stand? The handle may be
// gone by now, and only a held one is surely alive: it is not touched before that is known.
gboolean release_hold_late(gpointer data) {
  auto *self = static_cast<Object *>(data);
  if (on_request_thread() && GTK4_G(held).contains(self) &&
      g_atomic_int_get(&self->obj->ref_count) == 1) {
    release_hold(self);
  }
  return G_SOURCE_REMOVE;
}

// GToggleNotify: our reference became the last one (release the hold) or stopped being
// it (take it). It runs on the thread whose reference crossed the line, and GLib's workers drop
// the GTask they ran, with its source and cancellable, at times after everyone else: Zend and the
// module globals are not theirs, so the release goes to the main loop. A hold a worker would take
// is not taken: PHP's own reference keeps the handle, as with a threaded type.
void on_toggle(gpointer data, GObject *, gboolean is_last_ref) {
  auto *self = static_cast<Object *>(data);
  if (!on_request_thread()) {
    if (is_last_ref == TRUE) g_idle_add(release_hold_late, self);
    return;
  }
  if (is_last_ref == TRUE) {
    release_hold(self);
  } else {
    hold(self);
  }
}

// GWeakNotify, run from g_object_real_dispose(): GTK disposed the object under a live handle
// (gtk_window_destroy(), a GtkApplication closing its windows). The C object stays allocated
// while PHP references it, but it is gutted - method calls on it are refused from here on
// (self_object()/unwrap() throw), the same "dead $this" rule as a finalized one. The weak
// reference is removed in detach() before our own last unref, so a normal finalization
// (dispose from *our* unref) never reaches this.
void on_dispose(gpointer data, GObject *) {
  static_cast<Object *>(data)->disposed = true;
}

// The GTypes whose instances other threads reference (object_threaded_type(), MINIT only).
std::vector<GType> &threaded_types() {
  static std::vector<GType> types;
  return types;
}

// Whether `type` is such a type: a handle on one holds a plain reference, no toggle ref.
bool threaded(GType type) {
  return std::ranges::any_of(threaded_types(),
                             [type](GType t) { return g_type_is_a(type, t) == TRUE; });
}

// self->obj holds one plain reference of ours: register the back-pointer and, unless the
// type is threaded, convert the reference into the toggle reference and take the hold if
// GTK already holds the object. A threaded type keeps the plain reference (object.h).
void arm(Object *self) {
  g_object_set_qdata(self->obj, handle_quark(), self);
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WIDGET() macro expansion
  if (GTK_IS_WIDGET(self->obj)) GTK4_G(widget_handles).insert(self);
  g_object_weak_ref(self->obj, on_dispose, self);
  self->toggled = !threaded(G_OBJECT_TYPE(self->obj));
  if (!self->toggled) return;
  g_object_add_toggle_ref(self->obj, on_toggle, self);
  g_object_unref(self->obj);  // 2 -> 1 notifies is_last_ref, a no-op while nothing is held
  if (g_atomic_int_get(&self->obj->ref_count) > 1) hold(self);
}
}  // namespace

// Exported form of threaded(), for the registries that keep an instance pointer (core/teardown).
bool object_is_threaded(GObject *obj) {
  return threaded(G_OBJECT_TYPE(obj));
}

// Exported form of threaded() for a type, for GtkBuilder's scope (gen/overrides/Gtk.Builder.cpp).
bool object_type_is_threaded(GType type) {
  return threaded(type);
}

// MINIT: see object.h.
void object_threaded_type(GType type) {
  threaded_types().push_back(type);
}

namespace {
// attach(), wrap() and wrap_new(): a reference of our own (`sink`: the floating one, which the
// caller owned and hands over), then the toggle-ref dance.
void take(Object *self, GObject *obj, bool sink) {
  if ((self->obj != nullptr && !prebound(self, obj)) || obj == nullptr) {
    diagnostic("php-gtk4: attach() misuse");
    return;
  }
  self->obj = G_OBJECT(sink ? g_object_ref_sink(obj) : g_object_ref(obj));
  arm(self);
}
}  // namespace

// Borrow: a plain reference of our own; a floating reference stays whoever's it is.
void attach(Object *self, GObject *obj) {
  take(self, obj, false);
}

// Constructor variant of attach(): adopt the initial ref instead of adding one.
// The ownership rule (docs/DESIGN.md, gen/README.md): floating -> sink, plain
// GObject -> adopt, GtkRoot (windows) -> GTK's toplevel list owns the initial reference,
// so those must use attach(). Enforced here rather than trusted: a root is ref'd like
// attach() would, with a diagnostic so the misuse shows up in tests.
void attach_new(Object *self, GObject *obj) {
  if ((self->obj != nullptr && !prebound(self, obj)) || obj == nullptr) {
    diagnostic("php-gtk4: attach_new() misuse");
    return;
  }
  if (GTK_IS_ROOT(obj)) {
    diagnostic(
        "php-gtk4: attach_new() on a %s: GTK owns a toplevel's initial reference, use "
        "attach()",
        G_OBJECT_TYPE_NAME(obj));
    attach(self, obj);
    return;
  }
  self->obj = g_object_is_floating(obj) ? G_OBJECT(g_object_ref_sink(obj)) : obj;
  arm(self);
  callback_mark_fresh(obj);
}

namespace {

// A D-Bus call whose handler kept the invocation to answer later, let go of now: without an answer
// the caller waited for its timeout and GLib's reference on the invocation leaked.
void answer_dropped_invocation(GObject *obj) {
  if (g_object_get_data(obj, INVOCATION_ANSWERED_KEY) != nullptr) return;
  auto *invocation = G_DBUS_METHOD_INVOCATION(obj);
  const char *method = g_dbus_method_invocation_get_method_name(invocation);
  diagnostic(
      "php-gtk4: the GDBusMethodInvocation of %s was let go unanswered; the caller got "
      "org.freedesktop.DBus.Error.Failed",
      method);
  g_dbus_method_invocation_return_error(invocation, G_DBUS_ERROR, G_DBUS_ERROR_FAILED,
                                        "the handler of %s did not answer", method);
}

// Release ownership (free_obj): drop the back-pointer and the toggle reference. A hold
// cannot be set here (it owns a reference, so the refcount was not zero) except when the
// object store frees everything at shutdown regardless of refcount. `spare`: see spare_widget().
void detach(Object *self, bool spare) {
  if (self->obj == nullptr) return;
  GObject *obj = self->obj;
  self->obj = nullptr;
  GTK4_G(widget_handles).erase(self);
  if (self->held) {
    self->held = false;
    GTK4_G(held).erase(self);
  }
  g_object_set_qdata(obj, handle_quark(), nullptr);
  if (!self->disposed) g_object_weak_unref(obj, on_dispose, self);  // dispose already consumed it
  // A realized GskRenderer aborts the process in dispose (gsk_renderer_dispose() asserts that it
  // was unrealized), and when this handle holds the last reference nobody else is left to do it:
  // `new GskCairoRenderer()->realize(null)` dropped at the end of a statement must not be fatal.
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GSK_IS_RENDERER() macro expansion
  if (g_atomic_int_get(&obj->ref_count) == 1 && GSK_IS_RENDERER(obj) &&
      gsk_renderer_is_realized(GSK_RENDERER(obj))) {
    gsk_renderer_unrealize(GSK_RENDERER(obj));
  }
  // A GdkPixbufLoader dropped without close() is a g_warning at finalize (a PHP warning here);
  // closing it first is what GdkPixbuf demands, and a closed loader closes again silently.
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GDK_IS_PIXBUF_LOADER() macro expansion
  if (g_atomic_int_get(&obj->ref_count) == 1 && GDK_IS_PIXBUF_LOADER(obj)) {
    gdk_pixbuf_loader_close(GDK_PIXBUF_LOADER(obj), nullptr);
  }
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WIDGET() macro expansion
  if (spare && GTK_IS_WIDGET(obj)) spare_widget(obj);
  if (self->toggled) {
    g_object_remove_toggle_ref(obj, on_toggle, self);
  } else {
    if (g_object_get_data(obj, INVOCATION_KEPT_KEY) != nullptr) answer_dropped_invocation(obj);
    g_object_unref(obj);  // the plain reference of a threaded type (arm())
  }
}

// ---------------------------------------------------------------- handlers

// create_object handler: the Object struct with an unattached obj; every GObject class shares it.
zend_object *create_object(zend_class_entry *ce) {
  auto *self = static_cast<Object *>(zend_object_alloc(sizeof(Object), ce));
  self->obj = nullptr;
  self->held = false;
  self->toggled = false;
  self->disposed = false;
  ZVAL_UNDEF(&self->owner);
  zend_object_std_init(&self->std, ce);
  object_properties_init(&self->std, ce);
  self->std.handlers = ce->destructor != nullptr ? &destructing_handlers : &handlers;
  return &self->std;
}

// A handle that holds `o` as owner keeps it alive, so free_obj() only meets one while that
// handle goes too - a collected cycle, or shutdown, which frees in slot order. Their objects go
// first, deepest first (a box's child web view's find controller before the view), while the
// owner each points into is still there. An owner link outlives the C relation it came from (a
// child moved elsewhere keeps naming its old parent), so two boxes that were each other's child
// in turn name each other: `seen` stops the walk where it comes round. When the collector frees
// `o`, every dependent is garbage of the same collection (each holds a reference to `o`): its
// callables go before anything is detached, as in free_obj(), so the dispose that follows (the
// parent's destroys the child) runs no handler that is garbage itself. Releasing a callable can
// release the last reference to a dependent (one GTK does not hold, a stack's pages): each is
// kept for the walk and let go at its end, where its own free_obj() finds nothing left to do.
void detach_dependents(zend_object *o, std::unordered_set<const zend_object *> &seen,
                       bool collected, bool spare) {
  seen.insert(o);
  const auto it = GTK4_G(dependents).find(o);
  if (it == GTK4_G(dependents).end()) return;
  std::vector<Object *> dependents;  // a copy: detach() runs GTK code that may change it
  for (Object *dep : it->second) {
    if (dep->obj != nullptr && !seen.contains(&dep->std)) {
      dependents.push_back(dep);
      if (collected) GC_ADDREF(&dep->std);
    }
  }
  for (Object *dep : dependents) {
    // not when reached through an earlier sibling meanwhile
    if (!seen.contains(&dep->std)) {
      if (collected && dep->toggled) teardown_drop_callables_of(dep->obj);
      detach_dependents(&dep->std, seen, collected, spare);
      detach(dep, spare);
    }
    if (collected && GC_DELREF(&dep->std) == 0) zend_objects_store_del(&dep->std);
  }
}

// dtor_obj handler: the handle's own __destruct. The snapshot is taken here, not in free_obj, which
// Zend calls after the destructor and which would take what it threw for one already in flight.
void dtor_obj(zend_object *o) {
  const zend_object *before = EG(exception);
  zend_objects_destroy_object(o);
  settle_destructor_exception(before);
}

// Take `self` out of its owner's entry in GTK4_G(dependents) (it goes, or names another owner).
void forget_owner(Object *self) {
  if (Z_TYPE(self->owner) != IS_OBJECT) return;
  const auto it = GTK4_G(dependents).find(Z_OBJ(self->owner));
  if (it == GTK4_G(dependents).end()) return;  // the owner went first (a collected cycle, shutdown)
  it->second.erase(self);
  if (it->second.empty()) GTK4_G(dependents).erase(it);
}

// Whether the cycle collector is at work: what goes now may go through its garbage (the variable of
// a closure freed before the handle), a plain release whose callables are garbage all the same. So
// a handle a collected object's __destruct lets go of loses its handlers before its dispose, too.
bool collector_running() {
  zend_gc_status status;
  zend_gc_get_status(&status);
  return status.active;
}

// free_obj handler: release the C object, then the standard zend_object parts.
void free_obj(zend_object *o) {
  Object *self = object_from_zend(o);
  const zend_object *before = EG(exception);
  const bool script_end = enter_script_end();
  // Freed by the collector, with the callables get_gc reported: they go before the GObject
  // does, so its dispose (a widget's `destroy`) finds no handler that is garbage itself.
  // (the collector marks an object it frees: its type is IS_NULL when free_obj runs)
  const bool collected = GC_TYPE(o) == IS_NULL;
  // not the handle GTK let go of itself, nor its dependents, which point into it: they go at once
  const std::vector<const Object *> &releasing = GTK4_G(releasing);
  const bool spare = !releasing.empty() && std::ranges::find(releasing, self) == releasing.end();
  if (GTK4_G(dependents).contains(o)) {
    std::unordered_set<const zend_object *> seen;
    detach_dependents(o, seen, collected, spare);
    // Dependents that outlive this free (later in the same collection, or at shutdown) must not
    // find an entry under an address a new object may take.
    GTK4_G(dependents).erase(o);
  }
  if (self->obj != nullptr && self->toggled && (collected || collector_running())) {
    teardown_drop_callables_of(self->obj);
  }
  detach(self, spare);
  forget_owner(self);
  zval_ptr_dtor(&self->owner);  // the owner outlives us by exactly this reference
  callback_drain();             // the unref may have run destroy notifies
  zend_object_std_dtor(o);
  settle_destructor_exception(before);  // a __destruct the callables / properties held ran
  leave_script_end(script_end);
}

// Whether the PHP class (or a parent) declares a property of that name. A declared property is
// the class author's, so it wins over a GObject property of the same name: a GtkWindow subclass
// with `private GtkEntry $title` keeps its entry, and the GObject's title stays reachable through
// get_title()/set_title(). Without this the write went to the GObject (a TypeError against
// gchararray, or a silent success) and the read never saw the PHP value.
bool declares_property(const zend_class_entry *ce, zend_string *member) {
  return zend_hash_num_elements(&ce->properties_info) != 0 &&
         zend_hash_find_ptr(&ce->properties_info, member) != nullptr;
}

// "$obj->default_width" -> GParamSpec "default-width" (nullptr if no such property, or if the
// PHP class declares one of that name - declares_property())
GParamSpec *find_property(Object *self, zend_string *member) {
  if (self->obj == nullptr) return nullptr;  // only ever between detach() and free: no PHP frame
  if (declares_property(self->std.ce, member)) return nullptr;
  // On the $obj->prop path for every access: translate into a stack buffer, no heap.
  std::array<char, 96> buf{};
  const size_t len = ZSTR_LEN(member);
  if (len >= buf.size()) return nullptr;  // no GObject property name is that long
  size_t i = 0;
  for (const char c : std::string_view(ZSTR_VAL(member), len)) buf.at(i++) = c == '_' ? '-' : c;
  GParamSpec *spec = g_object_class_find_property(G_OBJECT_GET_CLASS(self->obj), buf.data());
  // A property of an interface the PHP class implements (GAction's `state`) is answered *by*
  // PHP: GObject routes it to the PHP getter/setter (core/subtype). On the PHP side it is an
  // ordinary property, or the getter reading $this->state would call itself. (The interface's
  // own pspec comes back, so "implemented by PHP" = the native ancestor lacks the interface.)
  if (spec != nullptr && G_TYPE_IS_INTERFACE(spec->owner_type) &&
      is_php_type(G_OBJECT_TYPE(self->obj)) &&
      g_type_is_a(G_TYPE_FROM_CLASS(subtype_native_class(self->obj)), spec->owner_type) == FALSE) {
    return nullptr;
  }
  return spec;
}

// A handle GTK disposed underneath (a C owner destroyed the widget): the C object is still
// allocated, so g_object_get/set would run on the gutted instance - a read or write is the same
// Error a method call gets (self_object()).
bool dead(const Object *self) {
  return self->disposed;
}
// The Error for a read/write of `member` on such a handle; false when the handle is fine.
bool refuse_dead(Object *self, zend_string *member) {
  if (!dead(self)) return false;
  zend_throw_error(nullptr, "%s::$%s: this GObject was disposed", ZSTR_VAL(self->std.ce->name),
                   ZSTR_VAL(member));
  return true;
}

// The one property whose getter asserts a state: g_application_get_is_remote() before
// register() is a GLib CRITICAL. The method says so with a LogicException
// (gen/overrides/Gio.Application.get_is_remote.pre.cpp); the property read must not say less.
bool is_remote_unanswerable(const Object *self, const GParamSpec *spec) {
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_APPLICATION() macro expansion
  return strcmp(spec->name, "is-remote") == 0 && G_IS_APPLICATION(self->obj) &&
         g_application_get_is_registered(G_APPLICATION(self->obj)) == FALSE;
}

// read_property handler: GObject properties first, then standard (declared/dynamic) ones.
zval *read_property(zend_object *o, zend_string *member, int type, void **cache_slot, zval *rv) {
  Object *self = object_from_zend(o);
  GParamSpec *spec = find_property(self, member);
  if (spec == nullptr) return zend_std_read_property(o, member, type, cache_slot, rv);
  if (type == BP_VAR_IS &&
      (dead(self) || (spec->flags & G_PARAM_READABLE) == 0 || is_remote_unanswerable(self, spec))) {
    return &EG(uninitialized_zval);  // isset(), ??: not set
  }
  if ((spec->flags & G_PARAM_READABLE) == 0) {  // write-only: the Error, not "undefined property"
    zend_throw_error(nullptr, "Cannot read write-only property %s::$%s", ZSTR_VAL(o->ce->name),
                     ZSTR_VAL(member));
    return &EG(uninitialized_zval);
  }
  if (refuse_dead(self, member)) return &EG(uninitialized_zval);
  if (is_remote_unanswerable(self, spec)) {
    zend_throw_exception_ex(spl_ce_LogicException, 0,
                            "%s::$%s: the application is not registered yet, so there is no "
                            "primary instance to be remote from",
                            ZSTR_VAL(o->ce->name), ZSTR_VAL(member));
    return &EG(uninitialized_zval);
  }
  GValue v = G_VALUE_INIT;
  g_value_init(&v, spec->value_type);
  g_object_get_property(self->obj, spec->name, &v);
  to_php(&v, rv);
  g_value_unset(&v);
  return rv;
}

// write_property handler: GObject properties first, then standard ones.
zval *write_property(zend_object *o, zend_string *member, zval *value, void **cache_slot) {
  Object *self = object_from_zend(o);
  GParamSpec *spec = find_property(self, member);
  if (spec == nullptr) return zend_std_write_property(o, member, value, cache_slot);
  if (!property_writable(spec, ZSTR_VAL(o->ce->name), ZSTR_VAL(member))) return value;
  if (refuse_dead(self, member)) return value;
  GValue v = G_VALUE_INIT;
  if (to_gvalue_property(value, self->obj, spec, &v)) {
    const std::string what = std::string(ZSTR_VAL(o->ce->name)) + "::$" + ZSTR_VAL(member);
    if (property_value_in_range(spec, &v, what.c_str()) &&
        property_write_allowed(self->obj, spec, &v, what.c_str())) {
      g_object_set_property(self->obj, spec->name, &v);
    }
    g_value_unset(&v);
  }
  return value;
}

// has_property handler: isset()/empty()/property_exists() for GObject properties.
int has_property(zend_object *o, zend_string *member, int has_set_exists, void **cache_slot) {
  Object *self = object_from_zend(o);
  GParamSpec *spec = find_property(self, member);
  if (spec == nullptr) return zend_std_has_property(o, member, has_set_exists, cache_slot);
  if (has_set_exists == ZEND_PROPERTY_EXISTS) return 1;
  if (dead(self) || (spec->flags & G_PARAM_READABLE) == 0) return 0;
  // Judge what read_property() returned: when it declines it leaves rv unwritten.
  zval rv;
  zval *value = read_property(o, member, BP_VAR_IS, nullptr, &rv);
  int result = has_set_exists == ZEND_PROPERTY_NOT_EMPTY ? zend_is_true(value) : !Z_ISNULL_P(value);
  if (value == &rv) zval_ptr_dtor(&rv);
  return result;
}

// get_property_ptr_ptr handler: no direct slot for GObject properties, so `++`, `.=`, `+=`
// and `&$obj->prop` go through read_property/write_property instead of creating a dynamic
// property that would shadow nothing and silently swallow the write.
zval *get_property_ptr_ptr(zend_object *o, zend_string *member, int type, void **cache_slot) {
  Object *self = object_from_zend(o);
  if (find_property(self, member) != nullptr) return nullptr;
  return zend_std_get_property_ptr_ptr(o, member, type, cache_slot);
}

// unset_property handler: GObject properties cannot be unset (they always exist on the C object).
void unset_property(zend_object *o, zend_string *member, void **cache_slot) {
  Object *self = object_from_zend(o);
  if (find_property(self, member) != nullptr) {
    zend_throw_error(nullptr, "Cannot unset GObject property %s::$%s", ZSTR_VAL(o->ce->name),
                     ZSTR_VAL(member));
    return;
  }
  zend_std_unset_property(o, member, cache_slot);
}

// Whether the class declares a PHP property named like this GObject property ("default-width"
// is $default_width on the PHP side).
bool shadowed(const zend_class_entry *ce, const char *gname) {
  if (zend_hash_num_elements(&ce->properties_info) == 0) return false;
  std::string php(gname);
  for (char &c : php) c = c == '-' ? '_' : c;
  return zend_hash_str_find_ptr(&ce->properties_info, php.c_str(), php.size()) != nullptr;
}

// var_dump()/print_r(): the PHP properties (a subclass' own state, dynamic ones) followed by
// every readable GObject property that we can convert - that is one g_object_get_property() per
// property (a GtkWindow has ~80), some of which realize GTK internals; fine for debugging, not
// something to do inside a draw or measure vfunc. A GObject property the class shadows with a
// declared one (find_property) is left out, so the dump shows what $obj->prop would answer.
HashTable *get_debug_info(zend_object *o, int *is_temp) {
  Object *self = object_from_zend(o);
  HashTable *ht = zend_array_dup(zend_std_get_properties(o));
  *is_temp = 1;
  if (self->obj == nullptr) {
    zval z;
    ZVAL_STRING(&z, "(finalized)");
    zend_hash_str_update(ht, "gobject", sizeof("gobject") - 1, &z);
    return ht;
  }
  guint n = 0;
  GParamSpec **specs = g_object_class_list_properties(G_OBJECT_GET_CLASS(self->obj), &n);
  for (guint i = 0; i < n; i++) {
    if ((specs[i]->flags & G_PARAM_READABLE) == 0) continue;
    if (!to_php_supported(specs[i]->value_type)) continue;
    if (shadowed(o->ce, specs[i]->name)) continue;
    if (is_remote_unanswerable(self, specs[i])) continue;  // a GLib CRITICAL, and no answer
    GValue v = G_VALUE_INIT;
    g_value_init(&v, specs[i]->value_type);
    g_object_get_property(self->obj, specs[i]->name, &v);
    zval z;
    to_php(&v, &z);
    const GType f = G_TYPE_FUNDAMENTAL(specs[i]->value_type);
    if (EG(exception) != nullptr && (f == G_TYPE_UINT64 || f == G_TYPE_ULONG)) {
      // a guint64 above PHP_INT_MAX, which reading it refuses (OverflowException): a dump shows
      // its digits instead of ending in the middle
      zend_clear_exception();
      gchar *text = g_strdup_value_contents(&v);
      ZVAL_STRING(&z, text);
      g_free(text);
    }
    g_value_unset(&v);
    zend_hash_str_update(ht, specs[i]->name, strlen(specs[i]->name), &z);
  }
  g_free(static_cast<void *>(specs));
  return ht;
}

// compare handler: handles are only equal to themselves (identity == same C object).
int compare_objects(zval *a, zval *b) {
  ZEND_COMPARE_OBJECTS_FALLBACK(a, b);
  return Z_OBJ_P(a) == Z_OBJ_P(b) ? 0 : 1;
}

// Whether `dep`'s hold - GTK's reference on the handle, one GC_ADDREF - is `self`'s doing: the
// dependent is a widget whose parent is self's GObject. Only then may self's get_gc claim that
// reference as its own edge; claiming one that a different holder owns would let the collector
// free a handle GTK still hands out.
bool holds_dependent(const Object *self, const Object *dep) {
  if (!dep->held || dep->obj == nullptr || self->obj == nullptr) return false;
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WIDGET() macro expansion
  if (!GTK_IS_WIDGET(dep->obj)) return false;
  return gtk_widget_get_parent(GTK_WIDGET(dep->obj)) == reinterpret_cast<GtkWidget *>(self->obj);
}

// get_gc handler: the cycle collector sees the owner reference and, from the owner's side, the
// held dependents it is responsible for (holds_dependent). A parent handle whose child handle
// holds it as owner is a cycle through C - parent handle -> parent GObject -> child GObject ->
// child handle -> owner - that was uncollectable until RSHUTDOWN without that second edge.
// The same for a signal handler or callback that captures the object it is installed on: the
// GObject keeps the callable, so the handle reports it (teardown_callables_of()). That edge is
// the handle's to claim only while it holds the toggle reference: a handle the collector frees
// is then not held, so its GObject goes with it and releases the callable. A handle with a plain
// reference (a threaded type, object_borrow_from_owner()) can go while its GObject and the
// handler live on, so it reports none and such a cycle stays until request shutdown.
HashTable *get_gc(zend_object *o, zval **table, int *n) {
  Object *self = object_from_zend(o);
  const bool has_owner = Z_TYPE(self->owner) == IS_OBJECT;
  const std::vector<zval *> *callables =
      self->obj != nullptr && self->toggled ? teardown_callables_of(self->obj) : nullptr;
  const auto it = GTK4_G(dependents).find(o);
  const bool has_dependents = it != GTK4_G(dependents).end();
  if (!has_owner && callables == nullptr && !has_dependents) return zend_std_get_gc(o, table, n);
  zend_get_gc_buffer *buffer = zend_get_gc_buffer_create();
  if (has_owner) zend_get_gc_buffer_add_zval(buffer, &self->owner);
  if (callables != nullptr) {
    for (zval *callable : *callables) zend_get_gc_buffer_add_zval(buffer, callable);
  }
  if (has_dependents) {
    for (Object *dep : it->second) {
      if (holds_dependent(self, dep)) zend_get_gc_buffer_add_obj(buffer, &dep->std);
    }
  }
  zend_get_gc_buffer_use(buffer, table, n);
  return zend_std_get_properties(o);
}
}  // namespace

// A read-only property used to fall through to a dynamic PHP property of the same name (the
// write "succeeded" and shadowed nothing), a construct-only one reached GLib, which warned and
// kept the old value: both are the Error PHP raises for a readonly property.
bool property_writable(GParamSpec *spec, const char *class_name, const char *member) {
  if ((spec->flags & G_PARAM_WRITABLE) != 0 && (spec->flags & G_PARAM_CONSTRUCT_ONLY) == 0) {
    return true;
  }
  zend_throw_error(nullptr, "Cannot modify %s property %s::$%s",
                   (spec->flags & G_PARAM_WRITABLE) == 0 ? "read-only" : "construct-only",
                   class_name, member);
  return false;
}

// g_param_value_validate() clamps a copy; a copy that changed was out of range.
bool property_value_in_range(GParamSpec *spec, const GValue *value, const char *what) {
  GValue probe = G_VALUE_INIT;
  g_value_init(&probe, G_VALUE_TYPE(value));
  g_value_copy(value, &probe);
  const bool clamped = g_param_value_validate(spec, &probe) == TRUE;
  g_value_unset(&probe);
  if (!clamped) return true;
  zend_value_error("%s: value is outside the range the property accepts", what);
  return false;
}

// Keep `owner`'s handle alive for as long as `handle`'s: see the header for why the reference
// sits between the handles and not between the GObjects.
void object_hold_owner(zval *handle, zval *owner) {
  if (handle == nullptr || owner == nullptr) return;
  if (Z_TYPE_P(handle) != IS_OBJECT || Z_TYPE_P(owner) != IS_OBJECT) return;
  if (Z_OBJ_P(handle) == Z_OBJ_P(owner)) return;  // a getter that answered with itself
  Object *self = object_from_zval(handle);
  if (Z_TYPE(self->owner) == IS_OBJECT && Z_OBJ(self->owner) == Z_OBJ_P(owner)) return;
  // reparented: the new owner is the one that matters now. Out of the old owner's entry first
  // (forget_owner() reads self->owner), so its free_obj no longer finds this handle.
  forget_owner(self);
  zval old_owner;
  ZVAL_COPY_VALUE(&old_owner, &self->owner);
  ZVAL_COPY(&self->owner, owner);
  GTK4_G(dependents)[Z_OBJ_P(owner)].insert(self);  // for the owner's get_gc and free_obj
  zval_ptr_dtor(&old_owner);
}

// object_hold_owner(), and the handle trades its toggle reference for a plain one: see the header.
void object_borrow_from_owner(zval *handle, zval *owner) {
  object_hold_owner(handle, owner);
  if (handle == nullptr || owner == nullptr || Z_TYPE_P(handle) != IS_OBJECT) return;
  Object *self = object_from_zval(handle);
  GObject *owner_obj = Z_TYPE_P(owner) == IS_OBJECT ? object_from_zval(owner)->obj : nullptr;
  if (self->obj == nullptr || owner_obj == nullptr) return;
  // remembered on the GObject, so a handle wrap() makes later (a signal's instance) borrows too
  if (g_object_get_qdata(self->obj, borrowed_from_quark()) == nullptr) {
    auto *weak = g_new0(GWeakRef, 1);
    g_weak_ref_init(weak, owner_obj);
    g_object_set_qdata_full(self->obj, borrowed_from_quark(), weak, free_weak_ref);
  }
  if (!self->toggled) return;
  g_object_ref(self->obj);
  g_object_remove_toggle_ref(self->obj, on_toggle, self);
  self->toggled = false;
  release_hold(self);  // after the swap: whatever the toggle notify did, no hold is left
}

// MINIT: build the handler tables all GObject classes share (with dtor_obj for a __destruct).
void object_handlers_init() {
  memcpy(&handlers, &std_object_handlers, sizeof(zend_object_handlers));
  handlers.offset = offsetof(Object, std);
  handlers.free_obj = free_obj;
  handlers.clone_obj = nullptr;  // "Trying to clone an uncloneable object of class ..."
  handlers.read_property = read_property;
  handlers.write_property = write_property;
  handlers.has_property = has_property;
  handlers.get_property_ptr_ptr = get_property_ptr_ptr;
  handlers.unset_property = unset_property;
  handlers.get_debug_info = get_debug_info;
  handlers.compare = compare_objects;
  handlers.get_gc = get_gc;
  destructing_handlers = handlers;
  destructing_handlers.dtor_obj = dtor_obj;
}

// ---------------------------------------------------------------- registry

namespace {

// The root class entry, cached for unwrap() (registered first, before any other GObject class).
zend_class_entry *ce_root = nullptr;
}  // namespace

// MINIT: install create_object on a GObject class and record its GType (name and value).
void register_class(const char *gtype_name, zend_class_entry *ce, GType type) {
  ce->create_object = create_object;
  registry()[gtype_name] = ce;
  gtypes()[ce] = type;
  classes()[type] = ce;
  if (type == G_TYPE_OBJECT) ce_root = ce;
}

// MINIT: interfaces take part in both lookups but never get create_object.
void register_interface(const char *gtype_name, zend_class_entry *ce, GType type) {
  registry()[gtype_name] = ce;
  gtypes()[ce] = type;
  classes()[type] = ce;
}

namespace {
// Interface GType -> the concrete class wrap() falls back to (MINIT-filled).
std::unordered_map<GType, zend_class_entry *> &fallbacks() {
  static std::unordered_map<GType, zend_class_entry *> map;
  return map;
}

// The classes some fallback extends (its parent at registration): only an instance whose
// nearest registered class is one of these can be refined, so wrap() asks g_type_interfaces()
// for those alone and stays a map lookup for everything else.
std::unordered_set<zend_class_entry *> &refinable() {
  static std::unordered_set<zend_class_entry *> set;
  return set;
}

// The class for an instance of `type` whose nearest registered class is `ce`: the fallback of
// the most derived registered interface the instance implements *that extends ce*, else ce.
// Two shapes: a GTK-private class with no registered ancestor but GObject gets its interface's
// class (GtkNotebookPages -> GListModelObject, GtkSelectionModel over its GListModel
// prerequisite), and a backend-private subclass of a bound class gets the fallback that
// extends that class (a GdkX11Toplevel -> GdkToplevelObject, which is a GdkSurface;
// INTERFACE_FALLBACK_BASE in gen/gir/config.php).
zend_class_entry *refine(GType type, zend_class_entry *ce) {
  if (!refinable().contains(ce)) return ce;
  guint n = 0;
  GType *ifaces = g_type_interfaces(type, &n);
  GType best = 0;
  for (guint i = 0; i < n; i++) {
    auto it = fallbacks().find(ifaces[i]);
    if (it == fallbacks().end() || it->second->parent != ce) continue;
    if (best == 0 || g_type_is_a(ifaces[i], best)) best = ifaces[i];
  }
  g_free(ifaces);
  return best == 0 ? ce : fallbacks()[best];
}
}  // namespace

// MINIT: the class wrap() uses for an instance of `ce`'s parent class implementing `iface`.
void register_interface_fallback(GType iface, zend_class_entry *ce) {
  fallbacks()[iface] = ce;
  gtypes()[ce] = iface;
  refinable().insert(ce->parent);
}

// Registry lookup by GType value.
zend_class_entry *class_for_gtype(GType type) {
  auto it = classes().find(type);
  return it == classes().end() ? nullptr : it->second;
}

// GType of a registered class (walks up to a registered parent for subclasses).
GType gtype_for_class(zend_class_entry *ce) {
  for (; ce != nullptr; ce = ce->parent) {
    auto it = gtypes().find(ce);
    if (it != gtypes().end()) return it->second;
  }
  return 0;
}

// Registry lookup by GType name.
zend_class_entry *class_for_gtype_name(const char *gtype_name) {
  auto it = registry().find(gtype_name);
  return it == registry().end() ? nullptr : it->second;
}

// ---------------------------------------------------------------- conversions

namespace {
// A new handle on an object a getter once handed out through object_borrow_from_owner(): it
// borrows from the same owner, or it would outlive it like the getter's handle did before.
void rewrap_borrowed(zval *rv) {
  GObject *obj = object_from_zval(rv)->obj;
  auto *weak = static_cast<GWeakRef *>(g_object_get_qdata(obj, borrowed_from_quark()));
  GObject *owner_obj = weak != nullptr ? G_OBJECT(g_weak_ref_get(weak)) : nullptr;
  if (owner_obj == nullptr) return;
  zval owner;
  wrap(owner_obj, &owner);
  g_object_unref(owner_obj);  // g_weak_ref_get()'s; the owner handle holds its own
  object_borrow_from_owner(rv, &owner);
  zval_ptr_dtor(&owner);
}

// wrap() and wrap_new(): the existing handle (qdata) or a new one of the nearest registered class.
void wrap_as(GObject *obj, zval *rv, bool sink) {
  if (obj == nullptr) {
    ZVAL_NULL(rv);
    return;
  }
  if (auto *existing = static_cast<Object *>(g_object_get_qdata(obj, handle_quark()))) {
    ZVAL_OBJ_COPY(rv, &existing->std);
    return;
  }
  for (GType t = G_OBJECT_TYPE(obj); t != 0; t = g_type_parent(t)) {
    zend_class_entry *ce = is_php_type(t) ? subtype_class_for_gtype(t) : class_for_gtype(t);
    if (ce != nullptr) {
      if (t != G_OBJECT_TYPE(obj)) ce = refine(G_OBJECT_TYPE(obj), ce);  // an interface's class?
      if (object_init_ex(rv, ce) == FAILURE) {  // abstract/uninstantiable class: Error is pending
        ZVAL_NULL(rv);
        return;
      }
      take(object_from_zval(rv), obj, sink);
      rewrap_borrowed(rv);
      return;
    }
  }
  ZVAL_NULL(rv);
  zend_throw_error(nullptr, "no PHP class registered for %s", G_OBJECT_TYPE_NAME(obj));
}
}  // namespace

// C -> PHP for an object GTK owns: see object.h.
void wrap(GObject *obj, zval *rv) {
  wrap_as(obj, rv, false);
}

// C -> PHP for an object the caller owns (constructors, transfer full): see object.h.
void wrap_new(GObject *obj, zval *rv) {
  wrap_as(obj, rv, true);
}

// PHP -> C: the live GObject behind a handle that is-a `expected`, else TypeError + nullptr.
GObject *unwrap(zval *zv, GType expected) {
  if (Z_TYPE_P(zv) != IS_OBJECT || ce_root == nullptr ||
      !instanceof_function(Z_OBJCE_P(zv), ce_root)) {
    zend_type_error("expected a GObject instance, %s given", zend_zval_value_name(zv));
    return nullptr;
  }
  Object *self = object_from_zval(zv);
  if (self->obj == nullptr || self->disposed) {  // the handle itself cannot do it: an Error
    zend_throw_error(nullptr, "%s given: this GObject was %s", ZSTR_VAL(Z_OBJCE_P(zv)->name),
                     self->obj == nullptr ? "finalized" : "disposed");
    return nullptr;
  }
  if (g_type_is_a(G_OBJECT_TYPE(self->obj), expected) == FALSE) {
    zend_type_error("expected %s, got %s", g_type_name(expected), G_OBJECT_TYPE_NAME(self->obj));
    return nullptr;
  }
  return self->obj;
}

// $this of a method as the C object, validated for liveness and GType.
GObject *self_object(zend_execute_data *execute_data, GType expected, const char *method) {
  Object *self = object_from_zend(Z_OBJ_P(ZEND_THIS));
  if (self->obj == nullptr || self->disposed) {
    zend_throw_error(nullptr, "%s() on a %s GObject", method,
                     self->obj == nullptr ? "dead" : "disposed");
    return nullptr;
  }
  if (g_type_is_a(G_OBJECT_TYPE(self->obj), expected) == FALSE) {
    zend_type_error("%s(): expected %s, got %s", method, g_type_name(expected),
                    G_OBJECT_TYPE_NAME(self->obj));
    return nullptr;
  }
  return self->obj;
}

}  // namespace phpgtk
