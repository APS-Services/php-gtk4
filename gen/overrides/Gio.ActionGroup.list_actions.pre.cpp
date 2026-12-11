/**
 * The names of the actions in this group.
 *
 * A GApplication only has its actions once it is registered (from `startup` on); before that
 * GLib CRITICALs and answers an empty list, which reads like "no actions" rather than "ask me
 * later". Every other action group answers at any time.
 */
if (!action_group_is_queryable(self, "list_actions")) RETURN_THROWS();
