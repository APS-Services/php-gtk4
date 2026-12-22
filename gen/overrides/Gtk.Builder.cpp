// The GtkBuilderScope that resolves a <signal handler="..."> to a PHP callable.
//
// GTK 4 replaced gtk_builder_connect_signals() with GtkBuilderScope, and the default
// implementation (GtkBuilderCScope) looks a handler up as a C symbol in the whole process - with
// it, a .ui document could name `abort` or any other exported function and have it called with a
// widget as its argument. So every builder gets this scope from its constructor on: a handler
// resolves from the array GtkBuilder::set_handlers() was given and from nothing else; the rest of
// the interface (resolving class="GtkLabel" to a GType) is delegated to a GtkBuilderCScope it owns,
// GtkBuilderCScope being a final type. The closures it hands GTK are tracked for RSHUTDOWN like
// connect()'s, so a .ui-connected handler never runs once Zend is gone.
#include "core/action.h"
#include "core/model.h"
#include "core/callback.h"
#include "core/gsignal.h"
#include "core/teardown.h"

#include <algorithm>
#include <array>
#include <cstdint>
#include <cstring>
#include <map>
#include <memory>
#include <set>
#include <string>
#include <string_view>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>

namespace {

struct PhpBuilderScope {
  GObject parent;
  GtkBuilderScope *c;  // owned; the C scope this one delegates type resolution to
  zval handlers;       // PHP array of name => callable, or IS_UNDEF
};

struct PhpBuilderScopeClass {
  GObjectClass parent;
};

GObjectClass *scope_parent_class = nullptr;

// The C scope's own vtable: gtk_builder_scope_*() are internal to GTK, so delegation goes
// through the interface struct, which is public.
GtkBuilderScopeInterface *c_iface(PhpBuilderScope *scope) {
  return GTK_BUILDER_SCOPE_GET_IFACE(scope->c);
}

// The types a document may not build, however it names them (class, type-func, <constant type>,
// <lookup type>): GTK then answers with its own "invalid type" GError.
// - A type other threads unref (object_threaded_type()): a <signal> closure is tracked without its
//   instance (create_closure() is not told it), and teardown could not tell such an instance
//   GLib's worker finalized from a live one. A document cannot initialise a D-Bus connection or
//   proxy anyway.
// - GTK's singleton triggers and actions, handed out only by their *_get(): g_object_new() makes a
//   second one, whose finalize is g_assert_not_reached(). The strings `never`, `nothing`,
//   `activate` and `mnemonic-activate` still name them, through the getters.
GType refuse_unbuildable(GType type) {
  if (type == G_TYPE_INVALID || phpgtk::object_type_is_threaded(type)) return G_TYPE_INVALID;
  for (const GType singleton : {GTK_TYPE_NEVER_TRIGGER, GTK_TYPE_NOTHING_ACTION,
                                GTK_TYPE_ACTIVATE_ACTION, GTK_TYPE_MNEMONIC_ACTION}) {
    if (g_type_is_a(type, singleton)) return G_TYPE_INVALID;
  }
  return type;
}

// Every GType GIR names, with its get-type function (gen_get_types.inc, sorted by type name).
struct GetType {
  std::string_view type;
  std::string_view function;
};
// A C array, so its iterators are pointers with every standard library (MSVC's std::array has
// iterator classes).
constexpr GetType get_types[] = {
#include "gen_get_types.inc"
};

// The get-type function of a type GIR names, "" for any other name.
std::string_view get_type_function(std::string_view type) {
  const auto *it = std::ranges::lower_bound(get_types, type, {}, &GetType::type);
  return it != std::end(get_types) && it->type == type ? it->function : std::string_view{};
}

// GtkBuilderScopeInterface.get_type_from_name: a registered type, else the get-type function GIR
// names for it, minus refuse_unbuildable(). Never GTK's own guess: the C scope turns the name into
// a symbol and calls whatever that is - cairo_surface_get_type(cairo_surface_t *) for
// class="CairoSurface", with no argument.
GType scope_type_from_name(GtkBuilderScope *self, GtkBuilder *builder, const char *type_name) {
  auto *scope = reinterpret_cast<PhpBuilderScope *>(self);
  GType type = g_type_from_name(type_name);
  const std::string function{get_type_function(type_name)};
  if (type == G_TYPE_INVALID && !function.empty())
    type = c_iface(scope)->get_type_from_function(scope->c, builder, function.c_str());
  return refuse_unbuildable(type);
}

// GtkBuilderScopeInterface.get_type_from_function (type-func="..."): one of the functions GIR names
// only, minus refuse_unbuildable(). The C scope calls whatever symbol the document names, without
// an argument: type-func="abort" ended the process, and so did g_variant_get_type(GVariant *).
GType scope_type_from_function(GtkBuilderScope *self, GtkBuilder *builder, const char *name) {
  auto *scope = reinterpret_cast<PhpBuilderScope *>(self);
  if (std::ranges::find(get_types, std::string_view{name}, &GetType::function) ==
      std::end(get_types))
    return G_TYPE_INVALID;
  return refuse_unbuildable(c_iface(scope)->get_type_from_function(scope->c, builder, name));
}

// GtkBuilderScopeInterface.create_closure: the handler array, and nothing else - never the C
// scope, whose lookup would turn a handler name in the document into a call of any C symbol.
GClosure *scope_create_closure(GtkBuilderScope *self, GtkBuilder * /*builder*/, const char *name,
                               GtkBuilderClosureFlags flags, GObject *object, GError **error) {
  auto *scope = reinterpret_cast<PhpBuilderScope *>(self);
  zval *handler = Z_TYPE(scope->handlers) == IS_ARRAY
                      ? zend_hash_str_find(Z_ARRVAL(scope->handlers), name, strlen(name))
                      : nullptr;
  if (handler == nullptr) {
    g_set_error(error, GTK_BUILDER_ERROR, GTK_BUILDER_ERROR_INVALID_FUNCTION,
                "No handler named '%s' was given to GtkBuilder::set_handlers()", name);
    return nullptr;
  }
  // swapped="yes" and object="..." rebind what the handler runs on; a PHP callable is already
  // bound (a closure captures with `use`), so honouring either would be a lie.
  if ((static_cast<unsigned>(flags) & static_cast<unsigned>(GTK_BUILDER_CLOSURE_SWAPPED)) != 0U ||
      object != nullptr) {
    g_set_error(error, GTK_BUILDER_ERROR, GTK_BUILDER_ERROR_INVALID_ATTRIBUTE,
                "handler '%s': swapped=\"yes\" and object=\"...\" are not supported for a PHP "
                "handler - capture what it needs with `use` instead",
                name);
    return nullptr;
  }
  zend_string *origin = zend_string_init(name, strlen(name), false);
  GClosure *closure = phpgtk::php_closure_new(handler, origin);
  zend_string_release(origin);
  // GTK connects it and keeps the handler id to itself: tracked by the closure alone, which
  // teardown invalidates (that disconnects it) instead of disconnecting by id.
  phpgtk::teardown_track_closure(closure, nullptr, 0);
  return closure;
}

// GInterfaceInitFunc for GtkBuilderScope.
void scope_iface_init(gpointer iface, gpointer) {
  auto *i = static_cast<GtkBuilderScopeInterface *>(iface);
  i->get_type_from_name = scope_type_from_name;
  i->get_type_from_function = scope_type_from_function;
  i->create_closure = scope_create_closure;
}

// GObjectClass.finalize: the handler array is a PHP value, so it is parked rather than released
// here - a GTK finalize frame is exactly where dropping the last reference is unsafe.
void scope_finalize(GObject *object) {
  auto *scope = reinterpret_cast<PhpBuilderScope *>(object);
  g_clear_object(&scope->c);
  if (Z_TYPE(scope->handlers) != IS_UNDEF) {
    phpgtk::callback_park(&scope->handlers);
    ZVAL_UNDEF(&scope->handlers);
  }
  scope_parent_class->finalize(object);
}

// GClassInitFunc.
void scope_class_init(gpointer klass, gpointer) {
  scope_parent_class = static_cast<GObjectClass *>(g_type_class_peek_parent(klass));
  G_OBJECT_CLASS(klass)->finalize = scope_finalize;
}

// GInstanceInitFunc: the C scope it delegates to, and an empty handler map.
void scope_instance_init(GTypeInstance *instance, gpointer) {
  auto *scope = reinterpret_cast<PhpBuilderScope *>(instance);
  scope->c = GTK_BUILDER_SCOPE(gtk_builder_cscope_new());
  ZVAL_UNDEF(&scope->handlers);
}

// The scope's GType, registered once per process (like every other GType registry here).
GType php_builder_scope_type() {
  static gsize once = 0;
  // NOLINTNEXTLINE(performance-no-int-to-ptr) g_once_init_enter() macro expansion
  if (g_once_init_enter(&once) != 0) {
    const GTypeInfo info = {
        .class_size = sizeof(PhpBuilderScopeClass),
        .base_init = nullptr,
        .base_finalize = nullptr,
        .class_init = scope_class_init,
        .class_finalize = nullptr,
        .class_data = nullptr,
        .instance_size = sizeof(PhpBuilderScope),
        .n_preallocs = 0,
        .instance_init = scope_instance_init,
        .value_table = nullptr,
    };
    const GType type =
        g_type_register_static(G_TYPE_OBJECT, "PhpGtk4BuilderScope", &info, GTypeFlags(0));
    const GInterfaceInfo iface = {scope_iface_init, nullptr, nullptr};
    g_type_add_interface_static(type, GTK_TYPE_BUILDER_SCOPE, &iface);
    g_once_init_leave(&once, type);
  }
  return static_cast<GType>(once);
}

// The PHP scope on `builder`, installed if the builder does not have one yet (a constructor, or
// set_scope(null)), with `handlers` (may be nullptr: no handler resolves) as its array.
void install_php_scope(GtkBuilder *builder, zval *handlers) {
  GtkBuilderScope *current = gtk_builder_get_scope(builder);
  PhpBuilderScope *scope = nullptr;
  if (current != nullptr && G_OBJECT_TYPE(current) == php_builder_scope_type()) {
    scope = reinterpret_cast<PhpBuilderScope *>(current);
    if (Z_TYPE(scope->handlers) != IS_UNDEF) {
      zval old;
      ZVAL_COPY_VALUE(&old, &scope->handlers);
      ZVAL_UNDEF(&scope->handlers);
      zval_ptr_dtor(&old);
    }
  } else {
    scope = reinterpret_cast<PhpBuilderScope *>(g_object_new(php_builder_scope_type(), nullptr));
    gtk_builder_set_scope(builder, GTK_BUILDER_SCOPE(scope));
    g_object_unref(scope);  // the builder holds it now
  }
  if (handlers != nullptr) ZVAL_COPY(&scope->handlers, handlers);
}

// The PHP scope on `builder` unless it has one already: `$builder->scope = null` has GTK install
// its C scope, and a builder a document built never had ours.
void ensure_php_scope(GtkBuilder *builder) {
  if (G_OBJECT_TYPE(gtk_builder_get_scope(builder)) != php_builder_scope_type())
    install_php_scope(builder, nullptr);
}

// A GtkBuilder document checked before GTK reads it, for what GTK would end the process on:
// - a shortcut trigger (any value of that type: GtkShortcut's `trigger`, GtkAlternativeTrigger's
//   `first`/`second`, a <constant> in an expression) with more '|' alternatives than
//   GtkShortcutTrigger::parse_string() takes - GTK recursed once per '|' and overflowed the stack
//   (up to 4.22), or drops the rest with a warning (4.24);
// - a GtkShortcut pairing a signal action with arguments, which GTK hands to the signal unchecked
//   (GtkShortcut::set_arguments() refuses it); an action bound at run time (<binding>,
//   bind-source) may become one, so it counts as one;
// - a <child> of an object that is no GtkBuildable (a g_assert() in GTK);
// - a GtkNamedAction or GtkSignalAction without its name, and an action value `action()` or
//   `signal()` that builds one (g_assert()s in its constructor);
// - a menu that contains itself through what a PHP subclass answers (menu_is_endless(),
// core/model);
// - a widget inside itself: an object that is a <child> of another one, or the value (inline or by
//   id, an initial value of a bound property too, or a <binding> or bind-source whose path leads
//   to the object through the document's objects, their bindings or what the builder's earlier
//   objects hold) of a property that puts it inside its owner
//   (property_places_widget(), php_gtk4.h), that ends up containing itself - a window as its own
//   `child` ended the process, two buttons as each other's `child` hung it;
// - a window placed the same way inside a widget, or as the `child` of a list's row, cell or header
//   (a factory's template), which GTK aborted on once it was shown.
// A GtkBuilderListItemFactory's `bytes` is a document of its own, which GTK parses whenever the
// factory sets up an item - with GTK's own C scope, which calls whatever C function a name in it
// leads to. So it is checked the same way, and it may hold no type-func, <signal> or <closure>,
// and only type names this builder's scope resolves (registering them, so the C scope finds them
// without a guess). Classes resolve as GTK resolves them, a type-func included
// (scope_type_from_function()). Markup GLib cannot parse is left to GTK, which stops at the same
// place with its own GError - after it has built what comes before, so that part is checked (a
// forward reference GTK sets only after a clean parse is refused all the same).
// shortcut: a resource (add_from_resource(), a factory's `resource`) is not checked - PHP cannot
// register one (GResource is unbound) - and translatable text is checked as written, not as a
// translation catalogue the application installs renders it; check both if either becomes PHP's.
class UiCheck {
 public:
  // `requested`: the ids add_objects_from_*() asks for (GTK builds those objects and what they
  // hold), nullptr for the whole document
  explicit UiCheck(GtkBuilder *builder, int depth = 0, const char *const *requested = nullptr)
      : builder(builder), depth(depth), requested(requested) {}

  // What is wrong with `length` bytes of markup (a noun phrase, "" when nothing) and where
  // ("line N", the line its start tag ends on).
  struct Refusal {
    std::string reason;
    std::string where;
  };

  Refusal refusal(const char *markup, gsize length) {
    static const GMarkupParser parser = {start, end, text, nullptr, nullptr};
    GMarkupParseContext *context =
        g_markup_parse_context_new(&parser, G_MARKUP_TREAT_CDATA_AS_TEXT, this, nullptr);
    g_markup_parse_context_parse(context, markup, static_cast<gssize>(length), nullptr);
    // after a markup error too: GTK may have closed a cycle in the part before it
    if (refused.reason.empty()) place_bound();
    // a PHP getter place_bound() asked threw (Rethrow mode): that is what the call throws
    if (refused.reason.empty() && EG(exception) == nullptr) {
      if (const int line = inside_itself()) {
        refuse(nullptr, "a widget inside itself", line);
      } else if (const int window_line = window_inside()) {
        refuse(nullptr, "a window inside a widget", window_line);
      }
    }
    g_markup_parse_context_free(context);
    return refused;
  }

 private:
  struct Frame {
    std::string element;
    std::string id;                     // <object>/<template>: the name GTK files it under
    GType type = G_TYPE_INVALID;        // <object>/<template>: the class GTK will build
    GType value_type = G_TYPE_INVALID;  // <property>/<binding>/<constant>: the value's type
    std::string name;                   // <property>/<binding>: the property it sets
    bool places = false;                // <property>: puts the widget it names inside its owner
    bool collect = false;               // <property>/<constant>/<lookup>: its text is the value
    // <binding>/<lookup>, bind-source: where the value comes from, an object's id and the
    // properties followed from it; empty when nothing here says (a <closure>)
    std::vector<std::string> path;
    std::string self;    // <binding>: the object its expression is asked for
    bool bound = false;  // <binding>, bind-source: the value comes at run time
    std::string text;
    int line = 0;                  // where its start tag ends
    GType child = G_TYPE_INVALID;  // <property>: the class of the <object> that is its value
    bool has_child = false;
    const char *required = nullptr;  // <object>: a name GTK asserts is set and not empty
    bool required_set = false;
    bool internal = false;          // <child internal-child="...">
    bool skipped = false;           // outside the objects `requested` names: GTK ignores it
    bool requested_object = false;  // <object>: the outermost one `requested` names
    std::vector<GType> columns;     // <object>: a list or tree store's column types, in order
    bool rows = false;              // <object>: a list store that has had a <data> block
    int pair_line = 0;              // <object>: the later of `action` and `arguments`
    // <object>/<template>: the frames of its by-id widget values, which GTK looks up when it
    // constructs the object (constructed())
    std::vector<Frame> by_id;
    bool signal_action = false;  // <object>: a GtkShortcut whose action is (or may be) a signal
    bool arguments = false;      // <object>: a GtkShortcut with arguments
  };

  // GTK parses a factory's document only when an item is set up, one level at a time; this check
  // walks them all at once, on the C stack, so a document nested deeper than this is refused
  static constexpr int max_depth = 8;

  GtkBuilder *builder;
  int depth;
  const char *const *requested;
  std::vector<Frame> stack;
  Refusal refused;
  // in a factory's document: the first type name this builder's scope did not resolve
  mutable std::string unresolved;
  // object id -> what it is placed inside (an enclosing object or template, one whose property it
  // is set to, or one a placing binding sets it as), each with the line that does it; an id with a
  // NUL before it is the builder's earlier object (referenced()), one with \x01 an object reached
  // through one (`held`)
  using Placement = std::pair<std::string, int>;
  using Placements = std::unordered_map<std::string, std::vector<Placement>>;
  using Ids = std::set<std::string>;
  Placements containers;
  // object or template id -> the class of its first declaration in this document
  std::unordered_map<std::string, GType> types;
  // the ids of the objects GTK has constructed so far, which it has filed in the builder
  std::unordered_set<std::string> built;
  // (object id, property) -> what the property holds, placing it or not: an inline <object>'s id,
  // what a by-id widget value names (referenced()) or what a binding sets it to (place_bound())
  std::map<std::pair<std::string, std::string>, Ids> named;
  // the properties bound to a path: the object `owner`'s `property` gets what the path leads to,
  // which a placing one puts inside `owner`
  struct Bound {
    std::string owner;
    std::string property;
    std::vector<std::string> path;
    bool places;
    int line;
  };
  std::vector<Bound> bounds;
  // an object a property of the builder's earlier object holds that the builder does not file under
  // its own id (existing_value()), by the id it stands under here: \x01 and its address, which a
  // document or an exposed name would have to guess; each with a reference
  std::map<std::string, std::unique_ptr<GObject, decltype(&g_object_unref)>> held;
  // (an id existing() resolves, property) -> what existing_value() read: once, the value may run
  // PHP
  std::map<std::pair<std::string, std::string>, Ids> read;
  int anonymous = 0;  // <object>s without an id so far

  // the front of a path that starts at the object a binding is for, which no id spells
  static constexpr std::string_view this_object = "\x02";

  static const char *attribute(const char **names, const char **values, const char *name) {
    for (; *names != nullptr; names++, values++) {
      if (std::strcmp(*names, name) == 0) return *values;
    }
    return nullptr;
  }

  static bool is(const char *element, const char *name) { return std::strcmp(element, name) == 0; }

  GType type_named(const char *name) const {
    if (name == nullptr) return G_TYPE_INVALID;
    const GType type = gtk_builder_get_type_from_name(builder, name);
    if (type == G_TYPE_INVALID && depth > 0 && unresolved.empty()) unresolved = name;
    return type;
  }

  // In a factory's document (parsed with GTK's C scope), what makes that scope call a C function
  // it looks up by name; nullptr for anything else.
  const char *c_scope_lookup(const char *element, const char **names, const char **values) const {
    if (depth == 0) return nullptr;
    if (is(element, "signal")) return "a <signal>, which";
    if (is(element, "closure")) return "a <closure>, whose function";
    if (attribute(names, values, "type-func") != nullptr) return "a type-func, which";
    for (const char *typed : {"constant", "lookup", "closure", "column"}) {
      if (is(element, typed)) type_named(attribute(names, values, "type"));
    }
    return nullptr;
  }

  // the class of an <object>/<template> as GTK resolves it: type-func first, then class (a
  // template's parent when the class is none); whatever type that is, GObject or not
  GType object_type(const char *element, const char **names, const char **values) const {
    GType type = G_TYPE_INVALID;
    if (const char *func = attribute(names, values, "type-func")) {
      GtkBuilderScope *scope = gtk_builder_get_scope(builder);
      type = GTK_BUILDER_SCOPE_GET_IFACE(scope)->get_type_from_function(scope, builder, func);
    } else {
      type = type_named(attribute(names, values, "class"));
      if (is(element, "template") && !G_TYPE_IS_OBJECT(type))
        type = type_named(attribute(names, values, "parent"));
    }
    return type;
  }

  // whether GTK creates this <object> with g_object_new(), which ends the process on an abstract
  // type: not an internal child another object hands out
  bool instantiated(const char *element) const {
    return is(element, "object") && (stack.empty() || !stack.back().internal);
  }

  // the innermost <object> or <template>: a list store whose <columns>/<data> the current element
  // is part of, the owner a <child> or placing <property> puts its <object> in, or the object a
  // <binding> without `object` is asked
  Frame *owning_object() {
    const auto it = std::ranges::find_if(stack.rbegin(), stack.rend(), [](const Frame &frame) {
      return frame.element == "object" || frame.element == "template";
    });
    return it != stack.rend() ? &*it : nullptr;
  }

  // the property `name` of the object the innermost frame builds, into `frame`
  void target_property(const char **names, const char **values, Frame &frame) const {
    const char *name = attribute(names, values, "name");
    if (stack.empty() || stack.back().type == G_TYPE_INVALID || name == nullptr) return;
    auto *klass = static_cast<GObjectClass *>(g_type_class_ref(stack.back().type));
    if (GParamSpec *pspec = g_object_class_find_property(klass, name)) {
      frame.value_type = G_PARAM_SPEC_VALUE_TYPE(pspec);
      frame.name = g_param_spec_get_name(pspec);
      frame.places = phpgtk::property_places_widget(pspec);
    }
    g_type_class_unref(klass);  // a static type's class outlives the reference
  }

  // `inner`: where in a nested document, which `line` (its `bytes`) then locates
  void refuse(GError **error, std::string reason, int line, const std::string &inner = "") {
    refused.reason = std::move(reason);
    refused.where = (inner.empty() ? ""
                                   : inner +
                                         " of the document in the `bytes` of the "
                                         "GtkBuilderListItemFactory at ") +
                    "line " + std::to_string(line);
    // stops the parse here
    g_set_error_literal(error, G_MARKUP_ERROR, G_MARKUP_ERROR_INVALID_CONTENT,
                        refused.reason.c_str());
  }

  // GMarkupParser.start_element
  static void start(GMarkupParseContext *context, const char *element, const char **names,
                    const char **values, gpointer data, GError **error) {
    // GTK reads through a <placeholder> (start_element()/end_element() skip it), and so does this
    if (is(element, "placeholder")) return;
    auto *self = static_cast<UiCheck *>(data);
    Frame frame;
    frame.element = element;
    g_markup_parse_context_get_position(context, &frame.line, nullptr);
    if (is(element, "object") || is(element, "template"))
      frame.id = self->object_id(element, names, values);
    // outside the objects add_objects_from_*() asked for, GTK builds only an <object> that is one
    // of them and reads nothing else (gtkbuilderparser.c)
    if (self->requested != nullptr && !self->inside_requested()) {
      if (!is(element, "object") || g_strv_contains(self->requested, frame.id.c_str()) == FALSE) {
        frame.skipped = true;
        frame.element.clear();  // no owner, <child> or <property> to what GTK builds inside it
        self->stack.push_back(std::move(frame));
        return;
      }
      frame.requested_object = true;
    }
    if (const char *lookup = self->c_scope_lookup(element, names, values)) {
      self->refuse(error,
                   std::string(lookup) +
                       " GTK's own scope (the one a factory's document gets) looks up as any C "
                       "function of that name",
                   frame.line);
      return;
    }
    // GTK constructs an object at its first element other than these, with the properties so far
    if (!self->stack.empty() && !is(element, "property") && !is(element, "binding") &&
        !is(element, "signal")) {
      self->constructed(self->stack.back());
      if (self->unsafe(error, self->stack.back(), true)) return;
    }
    if (is(element, "object") || is(element, "template")) {
      const GType type = self->object_type(element, names, values);
      if (is(element, "object") && attribute(names, values, "constructor") != nullptr) {
        // gtk_buildable_construct_child(), which no GTK 4 class implements: GTK asserts on the
        // missing object
        self->refuse(error, "a constructor=, which no GTK 4 class supports (GTK asserts on it)",
                     frame.line);
        return;
      }
      if (type != G_TYPE_INVALID && self->instantiated(element) &&
          (!G_TYPE_IS_OBJECT(type) || G_TYPE_IS_ABSTRACT(type))) {
        self->refuse(error,
                     std::string("an <object> of class ") + g_type_name(type) +
                         ", which is no GObject class GTK can instantiate",
                     frame.line);
        return;
      }
      frame.type = G_TYPE_IS_OBJECT(type) ? type : G_TYPE_INVALID;
      // the first declaration's: GTK stops at a second one ("Duplicate object ID"), after it has
      // built what comes before
      self->types.try_emplace(frame.id, frame.type);
      // inside its owner as a <child> or as the value of a property that places it
      const Frame *outer = self->owning_object();
      if (outer != nullptr && (self->stack.back().element == "child" || self->stack.back().places))
        self->containers[frame.id].emplace_back(outer->id, frame.line);
      if (g_type_is_a(frame.type, GTK_TYPE_NAMED_ACTION)) frame.required = "action-name";
      if (g_type_is_a(frame.type, GTK_TYPE_SIGNAL_ACTION)) frame.required = "signal-name";
      if (!self->stack.empty() && self->stack.back().element == "property") {
        if (outer != nullptr) self->named[{outer->id, self->stack.back().name}] = {frame.id};
        self->stack.back().child = frame.type;
        self->stack.back().has_child = true;
      }
    } else if (is(element, "property") || is(element, "binding")) {
      self->target_property(names, values, frame);
      if (is(element, "binding")) {  // the object a <lookup> without content means
        const char *object = attribute(names, values, "object");
        const Frame *owner = self->owning_object();
        if (object != nullptr) {
          frame.self = object;
        } else if (owner != nullptr) {
          frame.self = owner->id;
        }
      }
      frame.bound = is(element, "binding") || attribute(names, values, "bind-source") != nullptr;
      // a bound <property> may still carry an initial value, which GTK sets unless it is empty
      frame.collect = !is(element, "binding");
      const char *source = attribute(names, values, "bind-source");
      const char *property = attribute(names, values, "bind-property");
      if (source != nullptr && property != nullptr &&
          self->syncs_at_once(attribute(names, values, "bind-flags"))) {
        frame.path = {source, canonical(property)};
      }
    } else if (is(element, "columns") || is(element, "data")) {
      // each <columns> block replaces the store's column types - until it holds rows: GTK then
      // keeps the old ones (with a CRITICAL), and the cells after it convert by those
      if (Frame *store = self->owning_object()) {
        if (is(element, "data")) {
          store->rows = true;
        } else if (store->rows) {
          self->refuse(error, "a <columns> block after a <data> block, which GTK ignores",
                       frame.line);
          return;
        } else {
          store->columns.clear();
        }
      }
    } else if (is(element, "column") || is(element, "col")) {
      // a GtkListStore/GtkTreeStore: a cell's text converts like a value of its column's type
      if (Frame *store = self->owning_object()) {
        if (is(element, "column")) {
          store->columns.push_back(self->type_named(attribute(names, values, "type")));
        } else if (const char *id = attribute(names, values, "id")) {
          const guint64 column = g_ascii_strtoull(id, nullptr, 10);
          if (column < store->columns.size()) frame.value_type = store->columns[column];
          frame.collect = true;
        }
      }
    } else if (is(element, "lookup")) {
      if (const char *name = attribute(names, values, "name")) frame.name = canonical(name);
      frame.collect = true;
    } else if (is(element, "constant")) {
      // untyped, its text is the id of an object the document builds: no value to check
      frame.value_type = self->type_named(attribute(names, values, "type"));
      // ... but a menu from PHP, as the value of a <binding>
      if (frame.value_type == G_TYPE_INVALID && !self->stack.empty() &&
          self->stack.back().element == "binding" &&
          g_type_is_a(self->stack.back().value_type, G_TYPE_MENU_MODEL)) {
        frame.value_type = self->stack.back().value_type;
      }
      frame.collect = true;
    } else if (is(element, "child") && attribute(names, values, "internal-child") != nullptr) {
      frame.internal = true;
    } else if (is(element, "child") && !self->stack.empty() &&
               self->stack.back().type != G_TYPE_INVALID &&
               g_type_is_a(self->stack.back().type, GTK_TYPE_BUILDABLE) == FALSE &&
               g_type_is_a(self->stack.back().type, G_TYPE_LIST_STORE) == FALSE) {  // GTK appends
      self->refuse(error,
                   std::string("a <child> of a ") + g_type_name(self->stack.back().type) +
                       ", which is no GtkBuildable (GTK aborts on it)",
                   frame.line);
      return;
    }
    if (self->unresolved_name(error, frame.line)) return;
    self->stack.push_back(std::move(frame));
  }

  // the name GTK files an <object>/<template> under (gtkbuilderparser.c), which the document may
  // use: its id, a template's class, or ___object_N___ counting the <object>s without an id, the
  // ones GTK skips too (a <template> counts none)
  std::string object_id(const char *element, const char **names, const char **values) {
    const bool object = is(element, "object");
    const char *id = attribute(names, values, object ? "id" : "class");
    if (id != nullptr || !object) return id != nullptr ? id : "";
    return "___object_" + std::to_string(++anonymous) + "___";
  }

  bool inside_requested() const { return std::ranges::any_of(stack, &Frame::requested_object); }

  // a property name as GObject files it, which a <lookup> or bind-property may spell with '_'
  static std::string canonical(std::string name) {
    std::ranges::replace(name, '_', '-');
    return name;
  }

  // Whether a bind-source binding with these bind-flags sets its target as GTK builds it: without
  // `sync-create` only a later change of the source does.
  bool syncs_at_once(const char *flags) const {
    GValue value = G_VALUE_INIT;
    if (flags == nullptr || gtk_builder_value_from_string_type(builder, G_TYPE_BINDING_FLAGS, flags,
                                                               &value, nullptr) == FALSE) {
      return false;
    }
    const bool syncs = (g_value_get_flags(&value) & G_BINDING_SYNC_CREATE) != 0;
    g_value_unset(&value);
    return syncs;
  }

  // Hands what a finished <constant>, <lookup> or binding (`frame`: a <binding> or bind-source)
  // gets its value from on: to the expression around it, or to `bounds`. A <lookup> without content
  // asks the object the binding is for (`this_object`); a <constant>'s text is an id as it stands,
  // the empty one too (gtkbuilderparser.c).
  void bind_path(Frame frame) {
    if (frame.element == "lookup") {
      if (frame.path.empty())  // the id of an object
        frame.path.emplace_back(stripped(frame.text).empty() ? this_object : frame.text);
      frame.path.push_back(frame.name);
    } else if (frame.element == "constant" &&
               (frame.value_type == G_TYPE_INVALID ||
                g_type_is_a(frame.value_type, G_TYPE_OBJECT) == TRUE)) {
      frame.path = {frame.text};
    } else if (frame.bound && !frame.name.empty() && !frame.path.empty()) {
      if (frame.path.front() == this_object) frame.path.front() = frame.self;
      bounds.push_back(
          {stack.back().id, frame.name, std::move(frame.path), frame.places, frame.line});
      return;
    }
    if (!stack.empty() && (stack.back().element == "lookup" || stack.back().element == "binding"))
      stack.back().path = std::move(frame.path);
  }

  // The values of `bounds` into `named` and their placements into `containers`, as far as the
  // document and the builder's earlier objects tell which object it is, until nothing changes: one
  // binding's value may be what another one's path leads through. Placed only when without a
  // parent: GTK does not place a widget that has one, so such a binding closes no cycle and places
  // no window. What a list store or a page outside its stack, notebook or assistant holds has none
  // yet.
  // shortcut: a path is followed as the objects stand now - a source whose value exists only at run
  // time (a list item's `item`, a <closure>), a property PHP's getter may answer otherwise later
  // and one PHP changes once the document is built are not checked; check them there if GTK ever
  // lets a binding ask.
  void place_bound() {
    Ids parented;
    const auto parents = [this](const std::string &outer) { return in_widget(outer); };
    for (const auto &[id, placements] : containers) {
      if (std::ranges::any_of(placements, parents, &Placement::first)) parented.insert(id);
    }
    // one binding's value or placement may be what another one's path leads through
    for (bool more = true; more && EG(exception) == nullptr;) {
      more = false;
      for (const Bound &bound : bounds) {
        for (const std::string &id : widgets_at(bound.path)) {
          more = named[{bound.owner, bound.property}].insert(id).second || more;
          if (!bound.places || parented.contains(id)) continue;
          auto &outer = containers[id];
          if (std::ranges::find(outer, bound.owner, &Placement::first) != outer.end()) continue;
          outer.emplace_back(bound.owner, bound.line);
          more = true;
        }
      }
    }
  }

  // the objects `path` may lead to; GTK resolves its source once it has built the whole document,
  // the builder's earlier object only when the document built none under the id. A step on an
  // object that exists already reads its property (existing_value(), which may run PHP).
  Ids widgets_at(const std::vector<std::string> &path) {
    Ids ids = referenced(path.front());
    for (auto property = path.begin() + 1; property != path.end(); ++property) {
      Ids next;
      for (const std::string &id : ids) {
        if (const auto it = named.find({id, *property}); it != named.end()) {
          next.insert(it->second.begin(), it->second.end());
        } else if (*property == "parent" || *property == "root" || *property == "widget") {
          next.merge(around(id, *property == "root"));  // `widget`: a controller's
        }
        next.merge(existing_value(id, *property));
      }
      ids = std::move(next);
    }
    return ids;
  }

  // the live object `id` stands for: the builder's earlier object (a NUL id) or one reached through
  // it (a \x01 id, `held`); nullptr for one of this document's
  GObject *existing(const std::string &id) const {
    if (id.starts_with('\0'))
      return depth == 0 ? gtk_builder_get_object(builder, id.c_str() + 1) : nullptr;
    const auto it = held.find(id);
    return it != held.end() ? it->second.get() : nullptr;
  }

  // what the readable object property `property` of existing() of `id` holds now: the builder's
  // earlier object by its NUL id (referenced()), any other by its address (`held`); nothing when
  // the getter threw
  Ids existing_value(const std::string &id, const std::string &property) {
    GObject *object = existing(id);
    if (object == nullptr || EG(exception) != nullptr) return {};  // no PHP after a throw
    const auto [cached, is_new] = read.try_emplace({id, property});
    if (!is_new) return cached->second;
    GParamSpec *pspec = g_object_class_find_property(G_OBJECT_GET_CLASS(object), property.c_str());
    if (pspec == nullptr) return {};
    if (g_type_is_a(pspec->value_type, G_TYPE_OBJECT) == FALSE || (pspec->flags & G_PARAM_READABLE) == 0)
      return {};
    GObject *found = nullptr;
    g_object_get(object, pspec->name, &found, nullptr);
    if (found == nullptr) return {};
    if (EG(exception) != nullptr) {
      g_object_unref(found);
      return {};
    }
    const char *name =
        GTK_IS_BUILDABLE(found) ? gtk_buildable_get_buildable_id(GTK_BUILDABLE(found)) : nullptr;
    if (name != nullptr && gtk_builder_get_object(builder, name) == found) {
      g_object_unref(found);
      return cached->second = {'\0' + std::string(name)};
    }
    std::string address = '\x01' + std::to_string(reinterpret_cast<std::uintptr_t>(found));
    if (!held.try_emplace(address, found, &g_object_unref).second) g_object_unref(found);
    return cached->second = {std::move(address)};
  }

  // what `id` is placed inside: directly, or (`outermost`) where that ends, itself when in nothing
  Ids around(const std::string &id, bool outermost) const {
    Ids found;
    std::vector<std::string> todo{id};
    std::unordered_set<std::string> seen;
    while (!todo.empty()) {
      const std::string at = std::move(todo.back());
      todo.pop_back();
      const auto it = containers.find(at);
      if (it == containers.end() && outermost) found.insert(at);
      if (it == containers.end() || !seen.insert(at).second) continue;
      for (const auto &[outer, line] : it->second) {
        if (outermost) {
          todo.push_back(outer);
        } else {
          found.insert(outer);
        }
      }
    }
    return found;
  }

  // the ids `text` may mean: as it stands or stripped (GTK files an object under an empty id too)
  static Ids ids_in(const std::string &text) { return {text, stripped(text)}; }

  // an action object GTK would construct without the name its constructor asserts on
  // an object in a state GTK cannot survive, when GTK constructs it early (`constructing`: at its
  // first element that is no property) or at its end: an action without the name its constructor
  // asserts on, or a GtkShortcut pairing a signal action with arguments (an object GTK constructed
  // stays in the builder when the parse fails after it)
  bool unsafe(GError **error, const Frame &object, bool constructing) {
    if (object.required != nullptr && !object.required_set) {
      refuse(error,
             std::string("a ") + g_type_name(object.type) + " without a `" + object.required +
                 "` when GTK constructs it, which GTK asserts on",
             object.line);
      return true;
    }
    if (object.signal_action && object.arguments) {
      refuse(
          error,
          std::string("a GtkShortcut that pairs a signal action (or an action bound at run time) "
                      "with arguments") +
              (constructing ? " when GTK constructs it" : "") +
              ", which GTK passes to the signal unchecked",
          object.pair_line);
      return true;
    }
    return false;
  }

  // a type name a factory's document holds that GTK's C scope would guess a function for
  bool unresolved_name(GError **error, int line) {
    if (unresolved.empty()) return false;
    refuse(error,
           "the type name '" + unresolved +
               "', which no GIR file names: GTK's own scope (the one a factory's document gets) "
               "would guess a C function for it",
           line);
    return true;
  }

  // GMarkupParser.text
  static void text(GMarkupParseContext *, const char *text, gsize length, gpointer data,
                   GError **) {
    auto *self = static_cast<UiCheck *>(data);
    if (!self->stack.empty() && self->stack.back().collect)
      self->stack.back().text.append(text, length);
  }

  // GMarkupParser.end_element
  static void end(GMarkupParseContext *, const char *element, gpointer data, GError **error) {
    if (is(element, "placeholder")) return;
    auto *self = static_cast<UiCheck *>(data);
    Frame frame = std::move(self->stack.back());
    self->stack.pop_back();
    if (frame.skipped) return;
    self->constructed(frame);
    self->bind_path(frame);
    if (frame.value_type != G_TYPE_INVALID) {
      self->value(error, frame);
    } else {
      self->unsafe(error, frame, false);
    }
  }

  // `object`'s by-id widget values as GTK resolves them when it constructs `object`
  // (gtk_builder_get_parameters(), before it files `object` in the builder): what each names, and
  // where a placing one puts that.
  void constructed(Frame &object) {
    for (const Frame &value : object.by_id) {
      Ids ids = referenced(value.text);
      if (value.places) {
        for (const std::string &id : ids) containers[id].emplace_back(object.id, value.line);
      }
      named[{object.id, value.name}] = std::move(ids);
    }
    object.by_id.clear();
    if (object.element == "object" || object.element == "template") built.insert(object.id);
  }

  // The objects a by-id value with `text` gets when GTK constructs its object: what this document
  // declares under the id, or the builder's earlier object while GTK has not built the document's
  // yet (`built`), which GTK hands the value rather than the object built later. That one stands
  // under the id with a NUL before it, which no GtkBuilder id holds. Only in the document itself:
  // GTK parses a factory's with a builder of its own.
  Ids referenced(const std::string &text) const {
    Ids ids;
    for (const std::string &id : ids_in(text)) {
      const bool earlier = depth == 0 && !built.contains(id) &&
                           gtk_builder_get_object(builder, id.c_str()) != nullptr;
      ids.insert(earlier ? '\0' + id : id);
    }
    return ids;
  }

  void value(GError **error, const Frame &frame) {
    if (frame.collect && g_type_is_a(frame.value_type, GTK_TYPE_SHORTCUT_ACTION) &&
        std::ranges::any_of(std::array{frame.text, stripped(frame.text)},
                            phpgtk::shortcut_action_unnamed)) {
      refuse(error,
             "a shortcut action `action()` or `signal()` without a name, which GTK asserts on",
             frame.line);
      return;
    }
    if (depth > 0 && frame.collect && frame.value_type == G_TYPE_GTYPE) {
      type_named(frame.text.c_str());
      if (unresolved_name(error, frame.line)) return;
    }
    if (frame.collect && g_type_is_a(frame.value_type, GTK_TYPE_SHORTCUT_TRIGGER) &&
        std::count(frame.text.begin(), frame.text.end(), '|') >= max_trigger_alternatives) {
      refuse(error,
             "a shortcut trigger of more than " + std::to_string(max_trigger_alternatives) +
                 " alternatives ('|')",
             frame.line);
      return;
    }
    // by the id of an object the builder has from PHP: a <menu> of the document cannot loop
    if (frame.collect && g_type_is_a(frame.value_type, G_TYPE_MENU_MODEL)) {
      GObject *menu = gtk_builder_get_object(builder, stripped(frame.text).c_str());
      // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_MENU_MODEL() macro expansion
      if (menu != nullptr && G_IS_MENU_MODEL(menu) && phpgtk::menu_is_endless(G_MENU_MODEL(menu))) {
        refuse(error, "a menu that contains itself or nests more than 1000 deep", frame.line);
        return;
      }
    }
    if (frame.name.empty() || stack.empty()) return;  // a <constant>
    Frame &owner = stack.back();
    // the text is an object's id, a bind-source <property>'s too (GTK sets it before the binding
    // takes over); not when bound and empty: GTK skips that (`prop->bound && text->len == 0`), and
    // a <binding> has no text
    if (!frame.has_child && !(frame.bound && frame.text.empty()) &&
        g_type_is_a(frame.value_type, GTK_TYPE_WIDGET))
      owner.by_id.push_back(frame);
    if (owner.required != nullptr && frame.name == owner.required)
      owner.required_set = !frame.text.empty();
    if (g_type_is_a(owner.type, GTK_TYPE_SHORTCUT) && frame.name == "action") {
      // an <object> as the value: GTK 4.14 parses its internal id as an action string and fails,
      // a GTK that took the object would hand a signal action the arguments all the same
      owner.signal_action =
          frame.bound || (frame.has_child ? frame.child == G_TYPE_INVALID ||
                                                g_type_is_a(frame.child, GTK_TYPE_SIGNAL_ACTION)
                                          : is_signal_action(frame.text));
      owner.pair_line = frame.line;  // document order: the later of the two
    } else if (g_type_is_a(owner.type, GTK_TYPE_SHORTCUT) && frame.name == "arguments") {
      owner.arguments = true;
      owner.pair_line = frame.line;  // document order: the later of the two
    } else if (g_type_is_a(owner.type, GTK_TYPE_BUILDER_LIST_ITEM_FACTORY) &&
               frame.name == "bytes") {
      if (depth == max_depth) {
        refuse(error,
               "GtkBuilderListItemFactory documents nested more than " + std::to_string(max_depth) +
                   " deep",
               frame.line);
        return;
      }
      Refusal inner = UiCheck(builder, depth + 1).refusal(frame.text.data(), frame.text.size());
      if (!inner.reason.empty()) refuse(error, std::move(inner.reason), frame.line, inner.where);
    }
  }

  // The line of a placement that closes a cycle in `containers` (an object inside itself), 0 when
  // none does: a depth-first walk outwards, iterative because a document may nest deeply.
  int inside_itself() const {
    std::unordered_map<std::string, int> state;  // 1: on the current path, 2: done
    for (const auto &entry : containers) {
      const std::string &start = entry.first;
      if (state[start] != 0) continue;
      state[start] = 1;
      std::vector<std::pair<const std::string *, std::size_t>> path{{&start, 0}};
      while (!path.empty()) {
        auto &[node, next] = path.back();
        const auto it = containers.find(*node);
        if (it == containers.end() || next == it->second.size()) {
          state[*node] = 2;
          path.pop_back();
          continue;
        }
        const auto &[outer, line] = it->second[next++];
        int &seen = state[outer];
        if (seen == 1) return line;
        if (seen == 0) {
          seen = 1;
          path.emplace_back(&outer, 0);
        }
      }
    }
    return 0;
  }

  // The first line that puts a window (type_of()) inside a widget or a list's row, cell or header
  // (in_widget()), 0 when none does: GTK aborted once it was shown there (gtk_css_node_validate(),
  // its CSS node had a parent).
  int window_inside() const {
    int first = 0;
    for (const auto &[id, placements] : containers) {
      if (g_type_is_a(type_of(id), GTK_TYPE_ROOT) == FALSE) continue;
      for (const auto &[outer, line] : placements) {
        if (in_widget(outer) && (first == 0 || line < first)) first = line;
      }
    }
    return first;
  }

  // Whether `id` is a widget or ends up in one through objects that are none (a GtkStackPage's
  // `child` goes into its stack). A list's row, cell or header (GtkListItem, GtkColumnViewCell,
  // GtkListHeader) counts as one: GTK puts its `child` into the widget it shows for it.
  bool in_widget(const std::string &id) const {
    std::vector<std::string> todo{id};
    std::unordered_set<std::string> seen;
    while (!todo.empty()) {
      const std::string at = std::move(todo.back());
      todo.pop_back();
      if (!seen.insert(at).second) continue;
      const GType type = type_of(at);
      if (g_type_is_a(type, GTK_TYPE_WIDGET) == TRUE ||
          g_type_is_a(type, GTK_TYPE_LIST_ITEM) == TRUE ||
          g_type_is_a(type, GTK_TYPE_LIST_HEADER) == TRUE) {
        return true;
      }
      if (const auto it = containers.find(at); it != containers.end()) {
        for (const auto &[outer, line] : it->second) todo.push_back(outer);
      }
    }
    return false;
  }

  // the class `id` stands for in this document: its first declaration here, else the object the
  // builder already has under it (referenced()'s earlier object and what existing_value() reached
  // too; none in a factory's document, which GTK parses with a builder of its own)
  GType type_of(const std::string &id) const {
    if (const auto it = types.find(id); it != types.end()) return it->second;
    GObject *object = existing(id);
    if (object == nullptr && depth == 0 && !id.starts_with('\0'))
      object = gtk_builder_get_object(builder, id.c_str());
    return object != nullptr ? G_OBJECT_TYPE(object) : G_TYPE_INVALID;
  }

  static std::string stripped(const std::string &text) {
    std::string copy = text;
    g_strstrip(copy.data());
    copy.resize(std::strlen(copy.c_str()));
    return copy;
  }

  // what GTK's own parser makes of an action string, as the builder hands it over or stripped
  static bool is_signal_action(const std::string &text) {
    return std::ranges::any_of(std::array{text, stripped(text)}, [](const std::string &candidate) {
      GtkShortcutAction *action = gtk_shortcut_action_parse_string(candidate.c_str());
      const bool signal = action != nullptr && GTK_IS_SIGNAL_ACTION(action);
      if (action != nullptr) g_object_unref(action);
      return signal;
    });
  }
};

// The document a builder method is about to hand GTK: false with a ValueError on argument `arg`,
// worded for the argument (`file`: it names the document rather than holding it), or with what a
// PHP answer the check asked for threw (Rethrow mode). `requested`: the ids add_objects_from_*()
// asks for, nullptr for the whole document.
bool ui_acceptable(GtkBuilder *builder, const char *markup, gsize length, uint32_t arg,
                   const char *const *requested = nullptr, bool file = false) {
  ensure_php_scope(builder);
  const UiCheck::Refusal refused = UiCheck(builder, 0, requested).refusal(markup, length);
  if (EG(exception) != nullptr) return false;  // what a PHP answer the check asked for threw
  if (refused.reason.empty()) return true;
  zend_argument_value_error(arg, "must %s %s (%s)",
                            file ? "name a file that does not hold" : "not hold",
                            refused.reason.c_str(), refused.where.c_str());
  return false;
}

// ui_acceptable() for a file GTK will read; a missing or unreadable one is left to GTK's GError.
// Not a regular file (a FIFO hands the check one document and GTK the next): refused. Nor GTK's
// binary precompiled form ("GBU\0...", gtkbuilderprecompile.c), which no markup check sees and
// whose replay aborts on a malformed record.
// shortcut: GTK reads the file again after this check, so a regular file another process rewrites
// in between is GTK's to read unchecked; read it once and hand GTK the bytes if that matters (the
// builder would lose the file's directory, which relative paths in the document resolve against).
bool ui_file_acceptable(GtkBuilder *builder, const char *filename, uint32_t arg,
                        const char *const *requested = nullptr) {
  ensure_php_scope(builder);
  if (g_file_test(filename, G_FILE_TEST_EXISTS) == TRUE &&
      g_file_test(filename, G_FILE_TEST_IS_REGULAR) == FALSE) {
    zend_argument_value_error(arg, "must name a regular file");
    return false;
  }
  char *contents = nullptr;
  gsize length = 0;
  if (g_file_get_contents(filename, &contents, &length, nullptr) == FALSE) return true;
  constexpr std::string_view precompiled{"GBU\0", 4};
  if (std::string_view(contents, length).starts_with(precompiled)) {
    g_free(contents);
    zend_argument_value_error(arg, "must not name a precompiled GtkBuilder document");
    return false;
  }
  const bool ok = ui_acceptable(builder, contents, length, arg, requested, true);
  g_free(contents);
  return ok;
}

}  // namespace
