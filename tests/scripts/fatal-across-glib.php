<?php

/**
 * An engine fatal (a compile error) inside PHP that GLib called from the main loop, with no other PHP in between:
 * the longjmp of the bailout skipped GLib's frames and left the loop running, its context acquired and, for a
 * signal, the emission on the dropped stack. Run by ShutdownTest as `fatal-across-glib.php <case>`:
 *
 *   callback  a GLib::idle_add() callback
 *   signal    a GtkDrawingArea `resize` handler, which GTK emits while it lays the window out
 *   vfunc     a GtkWidget subclass's vfunc_snapshot(), which GTK calls while it draws the window
 *   handler   the handler of Gtk::set_exception_handler(), told of what a callback threw, sets a label whose
 *             `notify` handler hits it: the Throwable gets its warning, once
 *   handler-unregisters  the same, from a handler that first unregisters itself: still once
 *
 * Each ends with the fatal's message and exit code 255; the shutdown function runs and finds the loop stopped, and
 * GTK still works there (a second window is laid out and destroyed).
 *
 *   destructor  the opposite: a callback emits a signal whose handler's result dies in a fatal __destruct(),
 *               PHP below the emission's GLib frames that no call_php() of its own guards. The callback's must
 *               not take it for its own (it would go on with the emission's frames gone): the fatal goes on to
 *               the engine as before, and the shutdown function finds the loop still running.
 *   throwable-destructor  the same for a Throwable the handler throws, whose __destruct() runs when it is reported
 */

declare(strict_types=1);

use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\GSimpleAction;
use Gtk4\Gtk;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkLabel;
use Gtk4\GtkSnapshot;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

/** Draws nothing: its snapshot ends in the fatal. */
final class Fatal extends GtkWidget
{
    public function vfunc_snapshot(GtkSnapshot $snapshot): void
    {
        eval('function strlen() {}');
    }
}

/** Dies in a fatal once reported and released. */
final class FatalThrowable extends RuntimeException
{
    public function __destruct()
    {
        eval('function strlen() {}');
    }
}

/** Dies in a fatal. */
final class FatalDestructor
{
    public function __destruct()
    {
        eval('function strlen() {}');
    }
}

$case = $argv[1] ?? '';
$loop = new GMainLoop();
$window = new GtkWindow();
$window->set_default_size(40, 40);
register_shutdown_function(static function () use ($loop): void {
    echo 'shutdown: the loop ' . ($loop->is_running() ? 'runs' : 'stopped') . "\n";
    $again = new GtkWindow();
    $again->present();
    GLib::main_context_iteration(false);
    $again->destroy();
    echo "shutdown: GTK works\n";
});
switch ($case) {
    case 'callback':
        GLib::idle_add(static function (): bool {
            eval('function strlen() {}');
            return false;
        });
        break;
    case 'signal':
        $area = new GtkDrawingArea();
        $area->connect('resize', static function (): void {
            eval('function strlen() {}');
        });
        $window->set_child($area);
        $window->present();
        break;
    case 'vfunc':
        $window->set_child(new Fatal());
        $window->present();
        break;
    case 'handler':
    case 'handler-unregisters':
        Gtk::set_exception_handler(static function (Throwable $e, string $origin) use ($case): void {
            if ($case === 'handler-unregisters') {
                Gtk::set_exception_handler(null);
            }
            $label = new GtkLabel();
            $label->connect('notify::label', static function (): void {
                eval('function strlen() {}');
            });
            $label->set_label('told');
            echo "NOT REACHED\n";
        });
        GLib::idle_add(static function (): bool {
            throw new RuntimeException('idle');
        });
        break;
    case 'destructor':
    case 'throwable-destructor':
        $action = new GSimpleAction('fatal', null);
        $action->connect('activate', $case === 'destructor'
            ? static fn(): FatalDestructor => new FatalDestructor()
            : static fn() => throw new FatalThrowable('reported'));
        GLib::idle_add(static function () use ($action): bool {
            $action->activate(null);
            echo "NOT REACHED\n";
            return false;
        });
        break;
    default:
        exit(2);
}
// a fatal that never comes must not hang the test
GLib::timeout_add(10000, static function (): bool {
    echo "NO FATAL\n";
    exit(3);
});
$loop->run();
echo "NOT REACHED\n";
