<?php

declare(strict_types=1);

// PHPUnit bootstrap. Tests must run inside a process that has the gtk4
// extension (and not gtk3) loaded and a display: use tests/run.sh, which
// wraps `bin/php-gtk4 vendor/bin/phpunit` in xvfb-run.
require __DIR__ . '/../vendor/autoload.php';

// The pre-push gate runs this suite from a git hook, and git hands its hooks the repository by
// environment. CommitLintTest and ReleaseNotesTest build scratch repositories with `cd <tmp> && git
// ...`, which with an inherited GIT_DIR configured and committed into the checkout itself (a stray
// `user.name = test` in .git/config). Nothing in the suite wants the hook's repository.
foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_COMMON_DIR'] as $var) {
    putenv($var);
}

// ci.sh's leaks stage reads this process's LeakSanitizer report, not its children's: 'x' keeps the
// first writer (a test that runs PHPUnit itself starts this file again).
if (($pidFile = getenv('GTK4_MAIN_PID_FILE')) !== false && ($pidHandle = @fopen($pidFile, 'x')) !== false) {
    fwrite($pidHandle, (string) getmypid());
    fclose($pidHandle);
}

if (!extension_loaded('gtk4')) {
    fwrite(STDERR, "gtk4 extension not loaded - run tests via ./tests/run.sh (or bin/php-gtk4 vendor/bin/phpunit)\n");
    exit(1);
}
if (extension_loaded('gtk3')) {
    fwrite(STDERR, "gtk3 is loaded in this process; libgtk-3/libgtk-4 cannot coexist - use ./tests/run.sh\n");
    exit(1);
}
if (!Gtk4\Gtk::init()) {
    fwrite(STDERR, "Gtk::init() failed - no display. Use ./tests/run.sh (xvfb-run)\n");
    exit(1);
}
