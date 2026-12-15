/**
 * Set the icon theme this object looks names up in.
 *
 * GTK refuses it on the theme a display owns - `g_return_if_fail (!self->is_display_singleton)`,
 * a CRITICAL that changes nothing - because that one follows the desktop's setting. There is no
 * public predicate for it, but the singleton is by definition the theme its own display answers
 * with, so that is what this compares. A theme of one's own (`new GtkIconTheme()`) is free.
 */
GdkDisplay *display = gtk_icon_theme_get_display(self);
if (display != nullptr && gtk_icon_theme_get_for_display(display) == self) {
  zend_throw_exception(spl_ce_LogicException,
                       "Gtk4\\GtkIconTheme::set_theme_name(): the theme of a display follows "
                       "the desktop setting; make one of your own to point it elsewhere",
                       0);
  RETURN_THROWS();
}
