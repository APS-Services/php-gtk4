--TEST--
A GLib CRITICAL raised by a call that then throws, uncaught: reported before PHP's uncaught fatal
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--FILE--
<?php
use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\Gtk;

Gtk::init();
$texture = GdkTexture::new_from_bytes(base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
));
// GTK refuses a hotspot outside the texture with a CRITICAL and no cursor, which throws. While the
// Error is in flight the report waits (it would run no error handler), and goes out at the first
// safe point without one: where PHP reports the uncaught Error.
GdkCursor::new_from_texture($texture, 1000, 1000, null);
echo "never reached\n";
?>
--EXPECTF--
Warning: Gdk: gdk_cursor_new_from_texture: assertion '0 <= hotspot_x && hotspot_x < gdk_texture_get_width (texture)' failed in %sdiagnostics-uncaught-throw.php on line 13

Fatal error: Uncaught Error: Gtk4\GdkCursor::new_from_texture(): GTK refused to create the object (GTK's own diagnostic, if it gave one, says why) in %sdiagnostics-uncaught-throw.php:13
Stack trace:
#0 %sdiagnostics-uncaught-throw.php(13): Gtk4\GdkCursor::new_from_texture(Object(Gtk4\GdkMemoryTexture), 1000, 1000, NULL)
#1 {main}
  thrown in %sdiagnostics-uncaught-throw.php on line 13
