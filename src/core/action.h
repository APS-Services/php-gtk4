// Widget actions activated from PHP: GtkWidget::activate_action() and a GtkNamedAction's
// activate() resolve `prefix.name` the way GTK's action muxer does (private API), so the
// argument converts to the type the action declares and a class action GTK crashes on in the
// widget's present state is refused first.
#pragma once
#include "php_gtk4.h"

#include <string_view>

namespace phpgtk {

// insert_action_group(): remember the group under `prefix`, or forget it (group == nullptr).
void remember_inserted_group(GtkWidget *widget, const char *prefix, GActionGroup *group);
// The parameter for activating `name` from `widget`: `args` (PHP argument `arg_num` of `caller`,
// nullptr for none) converted to the type the action declares, into `*parameter` (a reference
// the caller unrefs; nullptr for none). False with an exception pending when the argument does
// not fit or the action is refused. The caller activates: GtkWidget's way or the named action's.
bool widget_action_parameter(GtkWidget *widget, const char *name, zval *args, uint32_t arg_num,
                             const char *caller, GVariant **parameter);
// A signal action takes no arguments from PHP: GTK hands them to the signal unchecked, where
// emit() checks them first (GtkFlowBox::move-cursor aborts on a step it does not handle). False
// with a LogicException naming `caller` when `action` would get arguments that way: from
// GtkShortcutAction::activate() or from the GtkShortcut that pairs them (its setters and its
// `action`/`arguments` property writes).
bool signal_action_without_arguments(GtkShortcutAction *action, bool has_args, const char *caller);

// The most '|' alternatives a shortcut trigger string may hold (GtkShortcutTrigger::parse_string(),
// and the trigger values a GtkBuilder document hands the same parser): up to GTK 4.22 GTK parses
// each one a recursion level deeper, and a long enough string overflowed the stack; from 4.24 it
// takes 20 with a warning and drops the rest.
inline constexpr std::ptrdiff_t max_trigger_alternatives = 20;

// An action string GTK's parser turns into a named or signal action with an empty name, which the
// action's constructor g_assert()s against (GtkShortcutAction::parse_string(), and the action
// values a GtkBuilder document hands the same parser).
inline bool shortcut_action_unnamed(std::string_view text) {
  return text == "action()" || text == "signal()";
}

// write_property (core/object) and GObject::set_property(): the rule above for a GtkShortcut's
// `action`/`arguments` write of `value`, a widget property refused that would put its owner inside
// itself (a LogicException), and no change to what a running sort, filter or create callback
// iterates (callback_allows_change()); true otherwise. False with an exception pending.
bool property_write_allowed(GObject *obj, const GParamSpec *spec, const GValue *value,
                            const char *caller);

// D-Bus export describes every action's parameter type as a D-Bus signature, and GLib aborts on
// one that is not (a maybe type: `m` has no D-Bus form). An application and an application
// window export their actions: false with a ValueError on argument `arg_num` when `action`
// cannot go into `map` for that (or a PHP action's getter threw); an admitted action is marked as
// with mark_exported().
bool action_fits_map(GObject *map, GAction *action, uint32_t arg_num);
// GDBusConnection::export_action_group(): the same for every action `group` holds, and false
// as well when asking the group threw (a PHP group).
bool group_exportable(GActionGroup *group, uint32_t arg_num);
// An exported group or action: a PHP one's parameter type answer (get_action_parameter_type(),
// get_parameter_type()) is held to the same rule from now on (subtype_keep_variant_type()), since
// GLib asks again whenever it describes an action.
void mark_exported(GObject *obj);
// The ValueError for a PHP group's or action's answer `type` when `obj` is exported and D-Bus has
// no form for it; false then.
bool exported_parameter_type_ok(GObject *obj, const char *origin, const char *type);

}  // namespace phpgtk
