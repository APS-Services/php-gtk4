/**
 * Requests a hint about the valid range of values for the state of the named action within
 * $action_group.
 *
 * A GApplication only has its actions once it is registered (from `startup` on); before
 * that GLib CRITICALs and answers a default that reads like "no such action" rather than
 * "ask me later", so this refuses with a `LogicException` instead. Every other action
 * group answers at any time.
 */
if (!action_group_is_queryable(self, "get_action_state_hint")) RETURN_THROWS();
