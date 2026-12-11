/**
 * Tries to parse the given string into an action: `nothing`, `activate`, `mnemonic-activate`,
 * `action(NAME)` or `signal(NAME)`; null when $string is none of them.
 *
 * An empty NAME is null too: GTK builds the named or signal action anyway, and its constructor
 * g_assert()s a non-empty name - a Gtk-ERROR that ends the process.
 */
if (phpgtk::shortcut_action_unnamed(ZSTR_VAL(string))) RETURN_NULL();
