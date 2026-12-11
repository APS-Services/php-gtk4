/**
 * Sets the arguments to pass when activating the shortcut.
 *
 * Arguments for a shortcut whose action is a signal action are a LogicException: GTK would pass
 * them to the signal unchecked.
 */
if (!signal_action_without_arguments(gtk_shortcut_get_action(self),
                                     args != nullptr && Z_TYPE_P(args) != IS_NULL, "set_arguments()")) {
  RETURN_THROWS();
}
