<?php

declare(strict_types=1);

// ShutdownTest::testExitWaitsForTheFontconfigLoad(): a Gtk::init() without a display, which still
// starts Pango's fontconfig thread, then an immediate exit. With `fork`, a child exits first: it
// inherits Pango's "loading" state but not the thread, so it must not wait for the load.
var_dump(Gtk4\Gtk::init());
if (($argv[1] ?? '') === 'fork') {
    $child = pcntl_fork();
    if ($child === 0) {
        return;  // ends like any script: through MSHUTDOWN
    }
    $status = -1;
    $ended = $child > 0 && pcntl_waitpid($child, $status) === $child && is_int($status)
        && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
    echo $ended ? "child ended\n" : "child died\n";
}
echo "exiting\n";
