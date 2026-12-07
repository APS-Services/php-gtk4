--TEST--
A GtkApplication that never calls Gtk::init() builds widgets once registered (startup opens the display)
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--FILE--
<?php
use Gtk4\GApplicationFlags;
use Gtk4\GtkApplication;
use Gtk4\GtkWindow;

// NON_UNIQUE: registered locally, no session bus needed; register() runs `startup`, and GTK's
// startup is what calls gtk_init() for an application
$app = new GtkApplication(null, GApplicationFlags::NON_UNIQUE);
$app->connect('startup', function (): void {
    echo (new GtkWindow())::class, " in startup\n";
});
var_dump($app->register(null));
echo (new GtkWindow())::class, " after\n";
?>
--EXPECT--
Gtk4\GtkWindow in startup
bool(true)
Gtk4\GtkWindow after
