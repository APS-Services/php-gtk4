// Widget actions activated from PHP: GtkWidget::activate_action() and a GtkNamedAction's
// activate() resolve `prefix.name` the way GTK's action muxer does (private API), so the
// argument converts to the type the action declares and a class action GTK crashes on in the
// widget's present state is refused first.
#pragma once
#include "php_gtk4.h"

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
// write_property (core/object): the rule above for a GtkShortcut's `action`/`arguments` write of
// `value`; true for every other property.
bool property_write_allowed(GObject *obj, const GParamSpec *spec, const GValue *value,
                            const char *caller);

}  // namespace phpgtk
