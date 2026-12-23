--TEST--
gtk4.diagnostics=fatal inside a main loop callback: run() is unwound and quit, not jumped over
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--INI--
gtk4.diagnostics=fatal
--FILE--
<?php
use Gtk4\ExceptionMode;
use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\Gtk;
use Gtk4\GtkEntry;

Gtk::init();
$loop = new GMainLoop();
$entry = new GtkEntry();
register_shutdown_function(function () use ($loop): void {
    // Before the fix the engine's bailout jumped over run() and its GLib frames: the loop stayed "running" and
    // its entry in the binding's loop registry stayed behind, so this throw counted as one from
    // a nested loop nobody runs and was parked instead of propagating.
    var_dump($loop->is_running());
    Gtk::set_exception_mode(ExceptionMode::Rethrow);
    GLib::idle_add(function (): bool {
        throw new LogicException('after the fatal');
    });
    try {
        // not one iteration: a source of GTK's own can be ready and run before the idle
        while (GLib::main_context_iteration(false)) {
        }
        echo "not rethrown\n";
    } catch (LogicException $e) {
        echo 'rethrown: ', $e->getMessage(), "\n";
    }
});
GLib::idle_add(function () use ($entry): bool {
    $entry->get_chars(1, 0);
    echo "never reached: the callback went on\n";
    return false;
});
$loop->run();
echo "never reached: the script went on\n";
?>
--EXPECTF--
Fatal error: Gtk: gtk_editable_get_chars: assertion 'end_pos == -1 || end_pos >= start_pos' failed in %sdiagnostics-fatal-loop.php on line %d
bool(false)
rethrown: after the fatal
