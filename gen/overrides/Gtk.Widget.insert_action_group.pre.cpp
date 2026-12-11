/**
 * Inserts $group into $widget.
 *
 * Passing `null` removes the group inserted under $name.
 */
// GTK reads the group's action list the moment it is inserted, and walks the result
// without checking it: a group that answers NULL there is a SIGSEGV inside the action
// muxer, not a warning. One group PHP can build does exactly that - an unregistered
// GApplication (g_action_group_list_actions() is a g_return_val_if_fail until `startup`).
// The handle is in the wrong state for the call: a LogicException. (A PHP class
// implementing GActionGroup always answers: its list_actions slot is a thunk that yields
// an empty list rather than NULL when PHP cannot be asked.)
// NOLINTNEXTLINE(bugprone-assignment-in-if-condition) G_IS_APPLICATION() macro expansion
if (group_o != nullptr && G_IS_APPLICATION(group_o) &&
    g_application_get_is_registered(G_APPLICATION(group_o)) == FALSE) {
  zend_throw_exception_ex(spl_ce_LogicException, 0,
                          "%s(): the application is not registered yet - its actions exist "
                          "from the `startup` signal on",
                          ZSTR_VAL(EX(func)->common.function_name));
  RETURN_THROWS();
}
