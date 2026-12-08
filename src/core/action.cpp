#include "action.h"

#include "variant.h"

#include <cstring>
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
// does not have until it is realized - a SIGSEGV, as their `insert-emoji` signal is (emit_rules
// in core/gsignal). Only that class action: a nearer group of the same name is not GTK's.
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

// The same for a property write: a GtkShortcut's `action` or `arguments`.
bool property_write_allowed(GObject *obj, const GParamSpec *spec, const GValue *value,
                            const char *caller) {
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

}  // namespace phpgtk
