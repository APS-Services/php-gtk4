/**
 * Sets the new action for $self to be $action.
 *
 * A signal action on a shortcut that has arguments is a LogicException: GTK would pass them to
 * the signal unchecked.
 */
if (!signal_action_without_arguments(action_o != nullptr ? GTK_SHORTCUT_ACTION(action_o) : nullptr,
                                     gtk_shortcut_get_arguments(self) != nullptr, "set_action()")) {
  RETURN_THROWS();
}
