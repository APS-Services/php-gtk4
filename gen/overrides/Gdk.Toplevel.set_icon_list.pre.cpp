/**
 * Sets a list of icons for the surface.
 *
 * One of these will be used to represent the surface in iconic form. The icon may be shown in
 * window lists or task bars. Which icon size is shown depends on the window manager. The window
 * manager can scale the icon but setting several size icons can give better image quality.
 * $surfaces is a list of {@see GdkTexture} (different sizes of the same icon); an empty list unsets
 * the icons. GTK 4 dropped `gtk_window_set_icon()`, so this and {@see GtkWindow::set_icon_name()}
 * are what remain for a window's own icon.
 */
