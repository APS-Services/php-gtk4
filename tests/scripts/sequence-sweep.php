<?php

declare(strict_types=1);

/*
 * The child of SequenceSweepTest: runs the cases of one sweep from a position on, but those named
 * in <dir>/skip, logging `BEGIN <position> <key>` before and `END` after each to <dir>/log, so the
 * parent knows which case ended or hung the process and where the next child resumes.
 *
 *   php -dextension=gtk4.so sequence-sweep.php <relation|sequence|nesting> <dir> <from>
 */

use PhpGtk4\Tests\GtkInstances;
use PhpGtk4\Tests\SequenceSweepTest;

require __DIR__ . '/../../vendor/autoload.php';

if (!Gtk4\Gtk::init()) {
    exit(77);
}
// GTK's complaints are RobustnessTest's to gate; here only the process surviving counts
set_error_handler(static fn(): bool => true);

[$sweep, $dir, $from] = [$argv[1] ?? '', $argv[2] ?? '', (int) ($argv[3] ?? 0)];
$skip = array_flip(file("$dir/skip", FILE_IGNORE_NEW_LINES) ?: []);
$log = fopen("$dir/log", 'a');
if ($log === false) {
    exit(2);
}
foreach (SequenceSweepTest::cases($sweep) as $i => [$key, $run]) {
    if ($i < $from || isset($skip[$key])) {
        continue;
    }
    fwrite($log, "BEGIN $i $key\n");
    fflush($log);
    $run();
    GtkInstances::release();
    gc_collect_cycles();
    // what the case left for the loop (a queued resize, an idle) runs inside the case too
    for ($n = 0; $n < 20 && Gtk4\GLib::main_context_iteration(false); $n++) {
        gc_collect_cycles();
    }
    // and what the X server answers: an X error GDK ends the process over arrives asynchronously
    Gtk4\GdkDisplay::get_default()?->sync();
    fwrite($log, "END\n");
    fflush($log);
}
fwrite($log, "DONE\n");
