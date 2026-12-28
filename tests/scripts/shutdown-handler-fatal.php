<?php

/**
 * The handler of Gtk::set_exception_handler() ends in an engine fatal while the request shutdown asks it about a
 * Throwable still parked: one a nested main loop C drives deferred, and a compile error in the next callback of that
 * loop ended the script. Zend ended the process there with exit code 1 (zend_deactivate_modules()). Run by
 * ShutdownTest as `shutdown-handler-fatal.php <case>`:
 *
 *   parked  the handler leaves a GTK refusal waiting for the shutdown's report, then hits a compile error: the
 *           Throwable gets its warning, the refusal is reported, the exit code is 255
 *   signal  the handler emits a signal whose handler hits the compile error: the longjmp skips GLib's frames, and
 *           the engine ends the process with exit code 1, as before; going on crashed in the next `notify` emission
 *   replace the handler is an object's method whose __destruct() sets another handler when the next one replaces
 *           it: each goes once
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\Gtk;
use Gtk4\GtkButton;
use Gtk4\GtkEntry;

if (!Gtk::init()) {
    exit(77);
}

/** What Zend frees only after RSHUTDOWN: an entry, whose dispose emits `notify`. */
final class Kept
{
    public static ?GtkEntry $entry = null;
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
Gtk::set_exception_mode(ExceptionMode::Rethrow);
$calls = 0;
Gtk::set_exception_handler(static function (Throwable $e, string $origin) use ($case, $texture, &$calls): void {
    echo "handler: $origin: {$e->getMessage()}\n";
    if ($origin !== 'request shutdown' || ++$calls > 1) {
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
GLib::idle_add(static function (): bool {
    GLib::timeout_add(0, static function (): bool {
        throw new DomainException('parked');
    });
    GLib::timeout_add(0, static function (): bool {
        eval('function declared_twice() {} function declared_twice() {}');
        return false;
    });
    Gtk::testing_iterate_nested(3);
    return false;
});
new GMainLoop()->run();
