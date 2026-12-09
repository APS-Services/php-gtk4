--TEST--
gtk4.diagnostics=fatal: a CRITICAL from a call that then throws is a fatal at once, not after the catch
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--INI--
gtk4.diagnostics=fatal
--FILE--
<?php
use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\Gtk;

Gtk::init();
$texture = GdkTexture::new_from_bytes(base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
));
try {
    // A fatal report runs no error handler, so nothing makes it wait for the catch: the engine
    // reports the Error it interrupts, then the CRITICAL, at this line.
    GdkCursor::new_from_texture($texture, 1000, 1000, null);
} catch (Error) {
    echo "never caught\n";
}
?>
--EXPECTF--
Warning: Uncaught Error: Gtk4\GdkCursor::new_from_texture(): GTK refused to create the object (GTK's own diagnostic, if it gave one, says why) in %sdiagnostics-fatal-throw.php:13
Stack trace:
#0 %sdiagnostics-fatal-throw.php(13): Gtk4\GdkCursor::new_from_texture(Object(Gtk4\GdkMemoryTexture), 1000, 1000, NULL)
#1 {main}
  thrown in %sdiagnostics-fatal-throw.php on line 13

Fatal error: Gdk: gdk_cursor_new_from_texture: assertion '0 <= hotspot_x && hotspot_x < gdk_texture_get_width (texture)' failed in %sdiagnostics-fatal-throw.php on line 13
