/**
 * Queries the type of the parameter that must be given when activating the named action within
 * $action_group.
 *
 * A GApplication only has its actions once it is registered (from `startup` on); before
 * that GLib CRITICALs and answers a default that reads like "no such action" rather than
 * "ask me later", so this refuses with a `LogicException` instead. Every other action
 * group answers at any time.
 */
if (!action_group_is_queryable(self, "get_action_parameter_type")) RETURN_THROWS();
