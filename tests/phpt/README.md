# `tests/phpt` — process-level tests (`make test`)

php-src's `run-tests.php` harness, run by `./ci.sh --only=phpt` (or
`GSK_RENDERER=cairo xvfb-run -a -s "-screen 0 1280x1024x24 -noreset" make test TESTS=tests/phpt`;
without `-noreset` Xvfb resets whenever the last test process disconnects, and a test that
connects just then fails).

This is the **second** harness. The primary suite is PHPUnit in `tests/*.php`
(`./ci.sh --only=test`) and every new class/method is tested there — see the
definition of done in CLAUDE.md. Only put a test here when it asserts something
PHPUnit structurally cannot reach, because each test is its own process and the
harness compares the process's whole stdout **and stderr**:

| category | why not PHPUnit |
| --- | --- |
| a GLib `CRITICAL` under `gtk4.diagnostics=fatal` | it is an `E_ERROR`, so it ends the process - PHPUnit cannot survive one (`src/core/diagnostics.cpp`) |
| uncaught fatals, exit codes | the throwable that escapes would kill the PHPUnit runner itself |
| RSHUTDOWN teardown output | request shutdown happens after the last PHPUnit assertion can run |
| `--ENV--` / `--INI--` dependent startup | `tests/bootstrap.php` fixes the environment before any test runs |
| segfault isolation | a crash aborts the whole PHPUnit run; run-tests names the test and continues |

Not here: a case whose assertion is the process's exit code, or that it ends at all. run-tests.php
compares output only, so those run `tests/scripts/` in a child process from PHPUnit (`ExitTest`:
`exit()` and fatal errors inside a GTK callback; `ShutdownTest`: teardown, the fontconfig wait, `dl()`).

`make test` builds its `tmp-php.ini` by stripping every `extension=` line from the
scanned ini dir and re-adding only `modules/gtk4.so`, so php-gtk3 is filtered out
here without `bin/php-gtk4` (`extension-isolation.phpt` guards that).

Tests that need a display carry a `--SKIPIF--` guard on `DISPLAY`.

What is here, by the rule above:

| test | the thing PHPUnit cannot reach |
| ---- | ------------------------------ |
| `error-log-signal`, `error-log-callback`, `error-log-async-callback`, `error-handler-throws` | the uncaught-handler warning text, including which method an exception is blamed on |
| `error-rethrow-fatal`, `error-rethrow-mainloop` | a Throwable that escapes, and the exit code it leaves |
| `shutdown-teardown`, `shutdown-subtype`, `shutdown-io-watch`, `shutdown-borrowed-owner` | what request shutdown does with closures, a live PHP subclass, an armed I/O watch and a handle that holds its owner |
| `variant-recursion-guard` | two inputs that used to be a SIGSEGV |
| `vfunc-native-index-bounds` | native `vfunc_*()` calls with an index outside the menu or text, which used to be a SIGSEGV or an abort |
| `application-run-argv-tostring` | a GLib warning raised while an exception is pending, which Zend never hands to a PHP error handler |
| `init-no-display`, `widget-no-display`, `widget-display-from-application`, `ini-directives`, `extension-isolation` | startup that depends on `--INI--`/`--ENV--`, on no display at all, or on who opens it |
| `debug-info-boxed` | `var_dump()` output of a handle |
| `diagnostics-fatal` | `gtk4.diagnostics=fatal` raises an `E_ERROR`, which ends the process mid-script |
| `diagnostics-fatal-loop` | the same `E_ERROR` in a main loop callback: `run()` is unwound and its loop quit, not jumped over, so the shutdown functions find the loop state intact |
| `diagnostics-fatal-throw` | the same `E_ERROR` from a call that then throws: it ends the process at once, before any catch block runs |
| `diagnostics-handler-reentry` | a `CRITICAL` raised inside the error handler it is reported to goes to GLib's own writer, so the expected output is the process' stderr |
| `diagnostics-uncaught-throw` | a `CRITICAL` from a call that throws uncaught is reported before PHP's own uncaught fatal, an order only the whole process' output shows |
| `diagnostics-modes`, `diagnostics-stderr` | the mode an `--INI--` picks before the first line runs, and `gtk4.diagnostics=stderr`, whose whole output *is* the process' stderr |
| `diagnostics-off-ini` | `gtk4.diagnostics=off` in an `--INI--`, which PHP's ini scanner turns into the empty string long before the extension sees it |
| `vfunc-unbound-warning` | a warning emitted once per GType, at the registration only a fresh process still has ahead of it |
