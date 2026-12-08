/**
 * public function get_iter(): GdkPixbufAnimationIter
 * An iterator at the animation's first frame, starting now. Call
 * {@see GdkPixbufAnimationIter::advance()} as time passes and show
 * {@see GdkPixbufAnimationIter::get_pixbuf()}; {@see GdkPixbufAnimationIter::get_delay_time()} says
 * when the frame changes next.
 *
 * GdkPixbuf's start time is a GTimeVal, which GLib deprecated and php-gtk4 does not bind: the
 * iterator always starts at the current time.
 */
ZEND_METHOD(Gtk4_GdkPixbufAnimation, get_iter) {
  ZEND_PARSE_PARAMETERS_NONE();
  GdkPixbufAnimation *self = PHPGTK_SELF(GdkPixbufAnimation, GDK_TYPE_PIXBUF_ANIMATION);
  GObject *iter = G_OBJECT(gdk_pixbuf_animation_get_iter(self, nullptr));  // nullptr: now
  wrap_new(iter, return_value);
  g_object_unref(iter);  // the handle took its own reference
}
