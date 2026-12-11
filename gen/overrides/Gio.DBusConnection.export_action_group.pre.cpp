/**
 * Exports $action_group on $connection at $object_path.
 *
 * A group holding an action whose parameter type has no D-Bus form (a maybe type, `mi`) is a
 * ValueError: GLib ended the process describing it to the first client that asked. A PHP group
 * that names such a type later, from get_action_parameter_type(), has the answer refused (a
 * ValueError for the exception handler) and its action described without a parameter.
 */
if (!group_exportable(G_ACTION_GROUP(action_group_o), 2)) RETURN_THROWS();
