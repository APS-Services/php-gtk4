<?php

/**
 * A burst of deferred GLib diagnostics (src/core/diagnostics.cpp) whose assertion is the process's own
 * output: a fatal one, or an engine fatal in the error handler, ends the script. Run by DiagnosticsTest as
 * `diagnostics-burst.php <case> <n>`, under gtk4.diagnostics=warning.
 *
 *   reentry  the error handler makes GTK refuse a call again for every report: that goes to GLib's
 *            writer, the burst still arrives once each, in order
 *   fatal    the handler switches to gtk4.diagnostics=fatal at the first report and throws; the next
 *            refusal is an E_ERROR, reported before the n - 1 warnings still waiting
 *   bailout  the handler hits a compile error (the engine's longjmp) at the second report: the rest
 *            are reported at request shutdown, once each
 *
 * Each report prints `report <line>`; the burst's refusals stand on lines 2 to n + 1 of the file
 * the script writes ($file).
 */

declare(strict_types=1);

use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\Gtk;
use Gtk4\GtkEntry;

[$case, $n] = [$argv[1] ?? '', (int) ($argv[2] ?? 0)];
if (!Gtk::init()) {
    exit(77);
}
$texture = GdkTexture::new_from_bytes((string) base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
));
// n refusals, one per line, each caught: no safe point between them sees no exception, so all wait
$file = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-burst');
file_put_contents($file, "<?php\n" . str_repeat(
    "try { \\Gtk4\\GdkCursor::new_from_texture(\$texture, 1000, 1000, null); } catch (\\Error) {}\n",
    $n,
));
register_shutdown_function(static function () use ($file): void {
    unlink($file);
    echo "shutdown function ran\n";
});

$entry = new GtkEntry();
$reports = 0;
set_error_handler(static function (int $severity, string $message, string $at, int $line) use (
    $case,
    $entry,
    $file,
    &$reports,
): bool {
    echo 'report ', $at === $file ? $line : "$at:$line", "\n";
    ++$reports;
    if ($case === 'reentry') {
        $entry->get_chars(1, 0);  // refused again, from inside the handler
    } elseif ($case === 'fatal' && $reports === 1) {
        ini_set('gtk4.diagnostics', 'fatal');
        throw new ErrorException('stop the flush');
    } elseif ($case === 'bailout' && $reports === 2) {
        eval('function declared_twice() {} function declared_twice() {}');
    }
    return true;
});

try {
    include $file;
    $point = hrtime(true);  // the safe point after a call: the burst is reported
} catch (ErrorException) {
    echo "the handler threw\n";
}
if ($case === 'fatal') {
    try {
        // an E_ERROR now, recorded behind the waiting warnings, with this Error in flight
        GdkCursor::new_from_texture($texture, 1000, 1000, null);
    } catch (Error) {
        echo "WENT ON\n";
    }
}
echo "done after $reports report(s)\n";
