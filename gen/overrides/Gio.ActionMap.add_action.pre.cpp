/**
 * Adds an action to the $action_map.
 *
 * An action whose parameter type has no D-Bus form (a maybe type, `mi`) is a ValueError on a map
 * that exports its actions over D-Bus, an application or an application window: GLib ended the
 * process describing it.
 */
if (!action_fits_map(G_OBJECT(self), G_ACTION(action_o), 1)) RETURN_THROWS();
