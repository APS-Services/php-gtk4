/**
 * public function advance(): bool
 * Moves the iterator to the frame the current time falls in; true when that is another frame
 * than before, so the caller has a new {@see get_pixbuf()} to show.
 *
 * GdkPixbuf's time argument is a GTimeVal, which GLib deprecated and php-gtk4 does not bind: the
 * iterator always advances to the current time.
 */
ZEND_METHOD(Gtk4_GdkPixbufAnimationIter, advance) {
  ZEND_PARSE_PARAMETERS_NONE();
  GdkPixbufAnimationIter *self = PHPGTK_SELF(GdkPixbufAnimationIter, GDK_TYPE_PIXBUF_ANIMATION_ITER);
  RETURN_BOOL(gdk_pixbuf_animation_iter_advance(self, nullptr));  // nullptr: now
}
