<?php

/**
 * PHP that GTK calls once the script is over and that throws or exits there: a `destroy` handler of a
 * widget that goes with the global variables, and a vfunc of a row the request shutdown makes visible
 * again by clearing its list box's filter func. No PHP code runs below them any more, and Zend ended
 * the process over the Throwable, GTK's frames in between and the exception handler skipped. Run by
 * ShutdownTest as `script-end.php <case>`, one process per case.
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GLib;
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkLabel;
use Gtk4\GtkListBox;
use Gtk4\GtkListBoxRow;
use Gtk4\GtkOrientation;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

/** Throws, or exits, when GTK maps it. */
final class ThrowingRow extends GtkListBoxRow
{
    public function vfunc_map(): void
    {
        parent::vfunc_map();
        $GLOBALS['case'] === 'shutdown-exit' ? exit(4) : throw new RuntimeException('mapped');
    }
}

/** Keeps two widgets by its properties. */
final class Holder extends GtkBox
{
    public ?GtkLabel $spared = null;
    public ?GtkLabel $fatal = null;
}

/** Ends in a fatal error when it goes: not the memory limit, which a sanitizer run does not have. */
final class FatalLabel extends GtkLabel
{
    public function __destruct()
    {
        eval('function strlen() {}');
    }
}

$case = $argv[1] ?? '';
if ($case !== 'no-handler') {
    Gtk::set_exception_handler(static function (Throwable $e, string $origin): void {
        echo "$origin: {$e->getMessage()}\n";
    });
}
switch ($case) {
    case 'globals':
    case 'rethrow':
    case 'no-handler':
    case 'exit':
        // Zend destroys the globals last to first
        $last = new GtkLabel('last');
        $last->connect('destroy', static function (): void {
            echo "last destroyed\n";
        });
        $first = new GtkLabel('first');
        $first->connect('destroy', static function () use ($case): void {
            $case === 'exit' ? exit(3) : throw new RuntimeException('first destroyed');
        });
        if ($case === 'rethrow') {
            Gtk::set_exception_mode(ExceptionMode::Rethrow);
        }
        break;
    case 'fatal':   // while GTK lets go of a tree, after a widget in it was spared (core/object)
        $tree = new GtkBox(GtkOrientation::Vertical, 0);
        $tree->append($holder = new Holder(GtkOrientation::Vertical, 0));
        $holder->fatal = new FatalLabel('fatal');
        $holder->spared = new GtkLabel('spared');
        $holder->spared->connect('destroy', static function (): void {
            echo "spared destroyed\n";
        });
        unset($holder);
        break;
    case 'shutdown':
    case 'shutdown-exit':
    case 'shutdown-rethrow':
        $box = new GtkListBox();
        $box->append(new ThrowingRow());
        $box->set_filter_func(static fn(GtkListBoxRow $row): bool => false);
        $window = new GtkWindow();
        $window->set_child($box);
        $window->present();
        for ($i = 0; $i < 500 && !$box->get_mapped(); $i++) {
            GLib::main_context_iteration(false) || usleep(1000);
        }
        if ($case === 'shutdown-rethrow') {
            Gtk::set_exception_mode(ExceptionMode::Rethrow);
        }
        break;
    default:
        fwrite(STDERR, "unknown case\n");
        exit(2);
}
echo "end of script\n";
