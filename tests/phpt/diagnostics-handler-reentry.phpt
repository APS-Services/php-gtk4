--TEST--
A report raised inside the error handler it is handed to - GLib's or php-gtk4's own - goes to GLib's writer, not back to the handler
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--FILE--
<?php
use Gtk4\Gtk;
use Gtk4\GtkButton;
use Gtk4\GtkEntry;

Gtk::init();
$entry = new GtkEntry();
$entry->set_text('hello');
$calls = 0;
set_error_handler(function (int $severity, string $message) use ($entry, &$calls): bool {
    if (++$calls > 3) {
        echo "the handler is fed its own complaint\n";
        exit(1);
    }
    $entry->get_chars(1, 0);   // GTK refuses this again, from inside the handler
    return true;
});
$entry->get_chars(1, 0);
$point = strlen('a safe point');
restore_error_handler();
echo "handler ran $calls time(s)\n";

// php-gtk4's own report: a signal handler that throws in Log mode is reported as a warning
$button = new GtkButton();
$button->connect('clicked', fn() => throw new RuntimeException('boom'));
$calls = 0;
set_error_handler(function (int $severity, string $message) use ($button, &$calls): bool {
    if (++$calls > 3) {
        echo "the handler is fed its own report\n";
        exit(1);
    }
    $button->emit('clicked');   // reported again, from inside the handler
    return true;
});
$button->emit('clicked');
$point = strlen('a safe point');
restore_error_handler();
echo "handler ran $calls time(s)\n";

// the same under `off`, which silences GLib, not php-gtk4: on stderr, not dropped and not looping
ini_set('gtk4.diagnostics', 'off');
$calls = 0;
set_error_handler(function (int $severity, string $message) use ($button, &$calls): bool {
    if (++$calls > 3) {
        echo "the handler is fed its own report under off\n";
        exit(1);
    }
    $button->emit('clicked');
    return true;
});
$button->emit('clicked');
$point = strlen('a safe point');
restore_error_handler();
echo "handler ran $calls time(s)\n";
?>
--EXPECTF--
%A(%s): Gtk-CRITICAL **: %s: gtk_editable_get_chars: assertion 'end_pos == -1 || end_pos >= start_pos' failed
handler ran 1 time(s)
%A** (process:%d): WARNING **: %s: php-gtk4: uncaught RuntimeException in 'clicked' handler: boom
handler ran 1 time(s)
%A** (process:%d): WARNING **: %s: php-gtk4: uncaught RuntimeException in 'clicked' handler: boom
handler ran 1 time(s)
