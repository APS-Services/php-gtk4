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
 *            are reported once each, before the shutdown function's own code; a GTK message there
 *            still reaches the handler it sets
 *   shutdown-bailout  the script exit()s right after the burst, which waits for request shutdown;
 *            there the handler hits the compile error at the second report: the rest still arrive
 *   shutdown-throw    the same burst, but the handler throws at every report: each exception is
 *            reported once, after its report
 *   fiber    the burst runs in a fiber, whose handler suspends it at the first report, and the script
 *            then hits a compile error: the fiber, and the flush in it, never go on, and the rest of
 *            the burst is reported at request shutdown, once each
 *   fatal-bailout  under gtk4.diagnostics=fatal one call queues a GTK warning and a critical behind
 *            it; the handler hits a compile error at the warning: the critical waits as a warning, and
 *            the shutdown function runs to its end
 *
 * Each report prints `report <line>`; the burst's refusals stand on lines 2 to n + 1 of the file
 * the script writes ($file).
 */

declare(strict_types=1);

use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\Gtk;
use Gtk4\GtkBuilder;
use Gtk4\GtkEntry;

[$case, $n] = [$argv[1] ?? '', (int) ($argv[2] ?? 0)];
if (!Gtk::init()) {
    exit(77);
}
$texture = GdkTexture::new_from_bytes((string) base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
));
// n refusals, one per line, each caught: no safe point between them sees no exception, so all wait. The
// shutdown cases exit() right after them, and nothing is reported while an exit unwinds; they register no
// shutdown function, so no PHP runs after it and the burst waits for RSHUTDOWN.
$atShutdown = str_starts_with($case, 'shutdown-');
$file = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-burst');
file_put_contents($file, "<?php unlink(__FILE__);\n" . str_repeat(
    "try { \\Gtk4\\GdkCursor::new_from_texture(\$texture, 1000, 1000, null); } catch (\\Error) {}\n",
    $n,
) . ($atShutdown ? "exit();\n" : ''));

$entry = new GtkEntry();
if (!$atShutdown) {
    register_shutdown_function(static function () use ($case, $entry): void {
        echo "shutdown function ran\n";
        if ($case === 'bailout') {
            // the bailout took the handler along: a new one gets what GTK says now
            set_error_handler(static function (int $severity, string $message): bool {
                echo "late report: $message\n";
                return true;
            });
            $entry->get_chars(1, 0);
        }
    });
}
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
    } elseif (($case === 'bailout' || $case === 'shutdown-bailout') && $reports === 2) {
        eval('function declared_twice() {} function declared_twice() {}');
    } elseif ($case === 'fatal-bailout' || ($case === 'fiber' && $reports === 1)) {
        $case === 'fiber' ? Fiber::suspend() : eval('function declared_twice() {} function declared_twice() {}');
    } elseif ($case === 'shutdown-throw') {
        throw new ErrorException("stop $line");
    }
    return true;
});

try {
    if ($case === 'fiber') {
        // the handler suspends the fiber at the first report, in the middle of a flush that never ends
        $fiber = new Fiber(static function () use ($file, $texture): void {
            include $file;
            $point = hrtime(true);
        });
        $fiber->start();
        eval('function declared_twice() {} function declared_twice() {}');
    } elseif ($case === 'fatal-bailout') {
        // one call: a GTK warning, then a critical, an E_ERROR now
        ini_set('gtk4.diagnostics', 'fatal');
        new GtkBuilder()->add_from_string('<interface><object class="GtkStack"><property name="visible-child-name">'
            . 'none</property></object><object class="GtkScrolledWindow"><property name="max-content-height">10'
            . '</property><property name="min-content-height">20</property></object></interface>');
    } else {
        include $file;
        $point = hrtime(true);  // the safe point after a call: the burst is reported
    }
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
