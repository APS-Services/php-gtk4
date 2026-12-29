<?php

/**
 * The handler of Gtk::set_exception_handler() ends in an engine fatal while the request shutdown has it report a
 * Throwable: a row's vfunc_map() threw it when the shutdown cleared its list box's filter func. Zend
 * ended the process there with exit code 1 (zend_deactivate_modules()). Run by ShutdownTest as
 * `shutdown-handler-fatal.php <case>`:
 *
 *   parked  the handler leaves a GTK refusal waiting for the shutdown's report, then hits a compile error: the
 *           Throwable gets its warning, the refusal is reported, the exit code is 255
 *   signal  the handler emits a signal whose handler hits the compile error: it goes on as an exit from there, GLib's
 *           frames return, and the shutdown ends with 255; the longjmp used to skip them, and going on crashed in the
 *           next `notify` emission
 *   replace the handler is an object's method whose __destruct() sets another handler when the next one replaces
 *           it: each goes once
 */

declare(strict_types=1);

use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\GLib;
use Gtk4\Gtk;
use Gtk4\GtkButton;
use Gtk4\GtkEntry;
use Gtk4\GtkListBox;
use Gtk4\GtkListBoxRow;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

/** What Zend frees only after RSHUTDOWN: an entry, whose dispose emits `notify`. */
final class Kept
{
    public static ?GtkEntry $entry = null;
}

/** Throws when GTK maps it. */
final class ThrowingRow extends GtkListBoxRow
{
    public function vfunc_map(): void
    {
        parent::vfunc_map();
        throw new RuntimeException('mapped');
    }
}

/** A handler that sets another one when it goes. */
final class Logger
{
    public function __construct(private readonly string $name) {}

    public function log(Throwable $e, string $origin): void {}

    public function __destruct()
    {
        echo "{$this->name} goes\n";
        if ($this->name === 'first') {
            Gtk::set_exception_handler([new Logger('second'), 'log']);
        }
    }
}

$case = $argv[1] ?? '';
Kept::$entry = new GtkEntry();
if ($case === 'replace') {
    Gtk::set_exception_handler([new Logger('first'), 'log']);
    Gtk::set_exception_handler(null);  // the first goes, and sets the second, which goes at the shutdown
    echo "end of script\n";
    return;
}
$texture = GdkTexture::new_from_bytes((string) base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
));
$calls = 0;
Gtk::set_exception_handler(static function (Throwable $e, string $origin) use ($case, $texture, &$calls): void {
    echo "handler: $origin: {$e->getMessage()}\n";
    if ($origin !== 'GtkWidget::vfunc_map' || ++$calls > 1) {
        return;
    }
    if ($case === 'signal') {
        $button = new GtkButton();
        $button->connect('clicked', static function (): void {
            eval('function strlen() {}');
        });
        $button->emit('clicked');
        echo "NOT REACHED\n";
    }
    try {
        GdkCursor::new_from_texture($texture, 1000, 1000, null);  // refused, and waits: no safe point follows
    } catch (Error) {
    }
    eval('function strlen() {}');
});
// a row GTK maps again when the request shutdown clears its list box's filter func: the handler hears of what it
// throws during RSHUTDOWN
$box = new GtkListBox();
$box->append(new ThrowingRow());
$box->set_filter_func(static fn(GtkListBoxRow $row): bool => false);
$window = new GtkWindow();
$window->set_child($box);
$window->present();
for ($i = 0; $i < 500 && !$box->get_mapped(); $i++) {
    GLib::main_context_iteration(false) || usleep(1000);
}
echo "end of script\n";
