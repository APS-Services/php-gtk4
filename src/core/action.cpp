#include "action.h"
#include "callback.h"
#include "globals.h"
#include "model.h"

#include "variant.h"

#include <algorithm>
#include <cstring>
#include <ranges>
#include <string>

namespace phpgtk {

namespace {

// qdata key of a widget's inserted groups: GHashTable prefix -> GActionGroup (a ref of ours;
// the muxer holds its own).
GQuark inserted_groups_quark() {
  static GQuark q = g_quark_from_static_string("php-gtk4-inserted-action-groups");
  return q;
}

// The parameter type of `action` in `group`; nullptr when the group has no such action.
const GVariantType *group_parameter_type(GActionGroup *group, const char *action) {
  if (g_action_group_has_action(group, action) == FALSE) return nullptr;
  return g_action_group_get_action_parameter_type(group, action);
}

// What answers to an action name on a widget: the parameter type it declares, and for a class
// action the widget that has it and the class that installed it.
struct Resolved {
  const GVariantType *type = nullptr;
  GtkWidget *widget = nullptr;
  GType owner = 0;
};

// Resolves `name` from `widget` the way GTK's action muxer does: the class actions of the
// widget and of every ancestor (gtk_widget_class_query_action), a group inserted under the
// name's prefix on any of them, and at a window the application window itself ("win.") and its
// registered application ("app."). An empty answer when nothing answers to the name: the value
// is then converted by inference and GTK reports the unknown action as it always did.
Resolved resolve(GtkWidget *widget, const char *name) {
  const char *dot = std::strchr(name, '.');
  const std::string prefix = dot != nullptr ? std::string(name, dot - name) : std::string();
  const char *unprefixed = dot != nullptr ? dot + 1 : nullptr;
  for (GtkWidget *w = widget; w != nullptr; w = gtk_widget_get_parent(w)) {
    GtkWidgetClass *klass = GTK_WIDGET_GET_CLASS(w);
    for (guint i = 0;; i++) {
      GType owner = 0;
      const char *action_name = nullptr;
      const GVariantType *parameter_type = nullptr;
      const char *property_name = nullptr;
      if (gtk_widget_class_query_action(klass, i, &owner, &action_name, &parameter_type,
                                        &property_name) == FALSE) {
        break;
      }
      if (std::strcmp(action_name, name) == 0) {
        return {.type = parameter_type, .widget = w, .owner = owner};
      }
    }
    if (unprefixed == nullptr) continue;
    if (auto *groups =
            static_cast<GHashTable *>(g_object_get_qdata(G_OBJECT(w), inserted_groups_quark()))) {
      // a group without the action does not stop GTK: it goes on to the parent
      auto *group = static_cast<GActionGroup *>(g_hash_table_lookup(groups, prefix.c_str()));
      if (group != nullptr && g_action_group_has_action(group, unprefixed) == TRUE) {
        return {.type = group_parameter_type(group, unprefixed)};
      }
    }
    // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WINDOW() macro expansion
    if (!GTK_IS_WINDOW(w)) continue;
    // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_ACTION_GROUP() macro expansion
    if (prefix == "win" && G_IS_ACTION_GROUP(w)) {
      return {.type = group_parameter_type(G_ACTION_GROUP(w), unprefixed)};
    }
    if (prefix == "app") {
      GtkApplication *app = gtk_window_get_application(GTK_WINDOW(w));
      if (app != nullptr && g_application_get_is_registered(G_APPLICATION(app)) == TRUE) {
        return {.type = group_parameter_type(G_ACTION_GROUP(app), unprefixed)};
      }
    }
  }
  return {};
}

// GtkText's and GtkTextView's `misc.insert-emoji` opens the emoji chooser on a native the widget
// does not have until it is realized - a SIGSEGV, as their `insert-emoji` signal is (EMIT_GUARDS
// in gen/gir/config.php). Only that class action: a nearer group of the same name is not GTK's.
bool class_action_allowed(const Resolved &found, const char *name, const char *caller) {
  if (found.widget == nullptr || std::strcmp(name, "misc.insert-emoji") != 0) return true;
  if (found.owner != GTK_TYPE_TEXT && found.owner != GTK_TYPE_TEXT_VIEW) return true;
  if (gtk_widget_get_realized(found.widget) == TRUE) return true;
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "%s: %s's %s needs the widget realized (in a shown window)", caller,
                          G_OBJECT_TYPE_NAME(found.widget), name);
  return false;
}
}  // namespace

// The groups insert_action_group() put on a widget, by prefix: GTK's muxer cannot be asked.
void remember_inserted_group(GtkWidget *widget, const char *prefix, GActionGroup *group) {
  auto *groups =
      static_cast<GHashTable *>(g_object_get_qdata(G_OBJECT(widget), inserted_groups_quark()));
  if (groups == nullptr) {
    if (group == nullptr) return;
    groups = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, g_object_unref);
    g_object_set_qdata_full(G_OBJECT(widget), inserted_groups_quark(), groups,
                            reinterpret_cast<GDestroyNotify>(g_hash_table_unref));
  }
  if (group == nullptr) {
    g_hash_table_remove(groups, prefix);
  } else {
    g_hash_table_insert(groups, g_strdup(prefix), g_object_ref(group));
  }
}

// Resolve, refuse what crashes, convert to the declared type.
bool widget_action_parameter(GtkWidget *widget, const char *name, zval *args, uint32_t arg_num,
                             const char *caller, GVariant **parameter) {
  *parameter = nullptr;
  const Resolved found = resolve(widget, name);
  if (!class_action_allowed(found, name, caller)) return false;
  const bool null_given = args == nullptr || Z_TYPE_P(args) == IS_NULL;
  if (found.type != nullptr && null_given && g_variant_type_is_maybe(found.type) == FALSE) {
    zend_argument_value_error(arg_num, "is required: action '%s' takes a parameter of type %s",
                              name, g_variant_type_peek_string(found.type));
    return false;
  }
  if (!null_given || found.type != nullptr) {  // null for a maybe type is its Nothing, not "none"
    zval null_arg;
    ZVAL_NULL(&null_arg);
    *parameter = php_to_variant(null_given ? &null_arg : args, found.type);
    if (*parameter == nullptr) return false;
    g_variant_ref_sink(*parameter);
  }
  return true;
}

// Refuses a GtkSignalAction that would get PHP's arguments.
bool signal_action_without_arguments(GtkShortcutAction *action, bool has_args, const char *caller) {
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_SIGNAL_ACTION() macro expansion
  if (!has_args || action == nullptr || !GTK_IS_SIGNAL_ACTION(action)) return true;
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "%s: signal(%s) takes no arguments from PHP - GTK passes them to the "
                          "signal unchecked; emit() it instead",
                          caller, gtk_signal_action_get_signal_name(GTK_SIGNAL_ACTION(action)));
  return false;
}

// The same for a property write: a GtkShortcut's `action` or `arguments`; a widget property that
// would put a window or the widget itself inside it (property_places_widget(), php_gtk4.h), and a
// list row's `child` that is or holds a window (NO_WINDOW_CHILD, gen/gir/config.php); a wrapping
// list model's `model` that would be the model itself or one built on it, which GTK followed
// forever (model_reaches(), the setters' check in gen/gir/config.php); and a menu that contains
// itself (menu_is_endless(), core/model).
bool property_write_allowed(GObject *obj, const GParamSpec *spec, const GValue *value,
                            const char *caller) {
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_WIDGET() macro expansion
  if (GTK_IS_WIDGET(obj) && property_places_widget(spec) && g_value_get_object(value) != nullptr) {
    auto *widget = static_cast<GtkWidget *>(g_value_get_object(value));
    if (would_contain_itself(GTK_WIDGET(obj), widget)) {
      zend_throw_exception_ex(spl_ce_LogicException, 0,
                              "%s: the widget given is this %s or one of its ancestors", caller,
                              G_OBJECT_TYPE_NAME(obj));
      return false;
    }
    if (GTK_IS_ROOT(widget)) {
      zend_value_error("%s: the widget given must not be a window", caller);
      return false;
    }
  }
  const bool list_child =
      (GTK_IS_LIST_ITEM(obj) || GTK_IS_LIST_HEADER(obj)) && g_strcmp0(spec->name, "child") == 0;
  auto *row_child = list_child ? static_cast<GtkWidget *>(g_value_get_object(value)) : nullptr;
  if (row_child != nullptr && holds_window(row_child)) {
    zend_value_error("%s: the child must not be a window or hold one", caller);
    return false;
  }
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_LIST_MODEL() macro expansion
  if (G_IS_LIST_MODEL(obj) && g_strcmp0(spec->name, "model") == 0 && G_VALUE_HOLDS_OBJECT(value) &&
      model_reaches(static_cast<GObject *>(g_value_get_object(value)), obj)) {
    zend_value_error("%s: the model must not be this %s or a model built on it", caller,
                     G_OBJECT_TYPE_NAME(obj));
    return false;
  }
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_MENU_MODEL() macro expansion
  if (G_VALUE_HOLDS(value, G_TYPE_MENU_MODEL) && g_value_get_object(value) != nullptr &&
      menu_is_endless(G_MENU_MODEL(g_value_get_object(value)))) {
    if (EG(exception) == nullptr) {  // what a PHP answer threw stands
      zend_value_error(
          "%s: the menu must not contain itself or nest more than 1000 deep, through its own links "
          "or those of a menu in it",
          caller);
    }
    return false;
  }
  if (!callback_allows_change(obj, caller))
    return false;  // a property write changes it like a setter
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) GTK_IS_SHORTCUT() macro expansion
  if (!GTK_IS_SHORTCUT(obj)) return true;
  GtkShortcut *shortcut = GTK_SHORTCUT(obj);
  if (g_strcmp0(spec->name, "action") == 0) {
    return signal_action_without_arguments(
        static_cast<GtkShortcutAction *>(g_value_get_object(value)),
        gtk_shortcut_get_arguments(shortcut) != nullptr, caller);
  }
  if (g_strcmp0(spec->name, "arguments") == 0) {
    return signal_action_without_arguments(gtk_shortcut_get_action(shortcut),
                                           g_value_get_variant(value) != nullptr, caller);
  }
  return true;
}

namespace {
// qdata on a group export_action_group() exported.
GQuark exported_quark() {
  static const GQuark q = g_quark_from_static_string("php-gtk4-exported-action-group");
  return q;
}

// The parameter type of an action, when D-Bus cannot describe it: a string the caller frees.
char *unexportable_type(const GVariantType *type) {
  if (type == nullptr) return nullptr;
  char *str = g_variant_type_dup_string(type);
  if (g_variant_is_signature(str) == TRUE) {
    g_free(str);
    return nullptr;
  }
  return str;
}

// A preflight question about one object's parameter type D-Bus cannot carry: the answer itself,
// or the one the thunk refused for that object (exported_parameter_type_ok() leaves it here instead
// of raising, so the mark stays on during the question and a description GLib runs meanwhile - a
// PHP getter pumping the loop - is still refused). Only the object asked about: another one's
// refusal during the question is that one's own error, raised as usual. The caller frees.
class Preflight {
 public:
  explicit Preflight(GObject *target) {
    GTK4_G(preflights)
        .push_back({.target = target, .fiber = EG(active_fiber), .refused = &refused});
  }
  // Not always the newest: the answer may suspend its fiber, and another one's began since.
  ~Preflight() {
    std::erase_if(GTK4_G(preflights),
                  [this](const PreflightEntry &e) { return e.refused == &refused; });
  }
  Preflight(const Preflight &) = delete;
  Preflight &operator=(const Preflight &) = delete;
  Preflight(Preflight &&) = delete;
  Preflight &operator=(Preflight &&) = delete;

  template <typename Query>
  char *unexportable(Query query) {
    refused.clear();
    const GVariantType *answer = query();
    if (refused.empty()) return unexportable_type(answer);
    return g_strdup(refused.c_str());
  }

  // the innermost preflight of this fiber, if it asks about obj: where its refusal goes
  static std::string *capturing(const GObject *obj) {
    for (const PreflightEntry &e : std::views::reverse(GTK4_G(preflights))) {
      if (e.fiber == EG(active_fiber)) return e.target == obj ? e.refused : nullptr;
    }
    return nullptr;
  }

 private:
  std::string refused;
};

}  // namespace

// add_action(): refuses an action an exporting map would abort on (action.h).
bool action_fits_map(GObject *map, GAction *action, uint32_t arg_num) {
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_APPLICATION() macro expansion
  if (!G_IS_APPLICATION(map) && !GTK_IS_APPLICATION_WINDOW(map)) return true;
  Preflight preflight(G_OBJECT(action));
  char *type = preflight.unexportable([action] { return g_action_get_parameter_type(action); });
  const bool answered = EG(exception) == nullptr;  // a PHP action's getter threw (Rethrow mode)
  if (answered && type != nullptr) {
    zend_argument_value_error(arg_num,
                              "cannot go into a %s: it exports its actions over D-Bus, and the "
                              "parameter type %s of '%s' has no D-Bus form (a maybe type)",
                              G_OBJECT_TYPE_NAME(map), type, g_action_get_name(action));
  }
  const bool ok = answered && type == nullptr;
  g_free(type);
  // admitted: GLib asks the action again whenever it describes it, a PHP one is held to the rule
  if (ok) mark_exported(G_OBJECT(action));
  return ok;
}

// export_action_group(): refuses a group holding such an action (action.h).
bool group_exportable(GActionGroup *group, uint32_t arg_num) {
  // their actions passed action_fits_map() on the way in, and an unregistered application
  // cannot even list them (a GLib CRITICAL)
  // NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_APPLICATION() macro expansion
  if (G_IS_APPLICATION(group) || GTK_IS_APPLICATION_WINDOW(group)) return true;
  Preflight preflight(G_OBJECT(group));
  char **names = g_action_group_list_actions(group);
  bool ok = EG(exception) == nullptr;  // a PHP group's list_actions() threw (Rethrow mode)
  for (char **name = names; ok && *name != nullptr; name++) {
    char *type = preflight.unexportable(
        [group, name] { return g_action_group_get_action_parameter_type(group, *name); });
    ok = EG(exception) == nullptr;
    if (ok && type != nullptr) {
      zend_argument_value_error(arg_num,
                                "holds '%s', whose parameter type %s has no D-Bus form (a maybe "
                                "type): exporting it would end the process",
                                *name, type);
      ok = false;
    }
    g_free(type);
  }
  g_strfreev(names);
  return ok;
}

// An exported action or group: held to the rule from now on (action.h).
void mark_exported(GObject *obj) {
  // shortcut: the mark outlives unexport_action_group() and remove_action(); an action or group
  // exported once is held to the rule for good, which only matters to a script that re-uses it
  // unexported with a maybe type
  g_object_set_qdata(obj, exported_quark(), obj);  // any non-null marker
}

// A PHP action's or group's parameter type answer, checked against its export (action.h).
bool exported_parameter_type_ok(GObject *obj, const char *origin, const char *type) {
  if (g_object_get_qdata(obj, exported_quark()) == nullptr ||
      g_variant_is_signature(type) == TRUE) {
    return true;
  }
  if (std::string *refused = Preflight::capturing(obj)) {  // reported as the preflight's ValueError
    *refused = type;
    return false;
  }
  zend_value_error(
      "%s(): Return value %s has no D-Bus form (a maybe type), and the action is "
      "exported over D-Bus, which would end the process describing it",
      origin, type);
  return false;
}

}  // namespace phpgtk
