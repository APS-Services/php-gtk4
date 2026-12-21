<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * exit(), and a fatal error that unwinds the same way, inside PHP that GTK called
 * (tests/scripts/exit.php, one fresh process per case): the engine carries both as an internal
 * object that is no Throwable, and the exception boundary took it for an uncaught exception -
 * a warning, and the application went on. With the loop still running and PHP no longer able
 * to, an exhausted memory limit left a process that never ended.
 */
final class ExitTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int}> */
    public static function endings(): iterable
    {
        yield 'exit in a signal handler' => ['signal', 'exit', 'log', 7];
        yield 'exit in a signal handler, rethrow mode' => ['signal', 'exit', 'rethrow', 7];
        yield 'exit in a main loop callback' => ['idle', 'exit', 'log', 7];
        yield 'exit in a main loop callback, rethrow mode' => ['idle', 'exit', 'rethrow', 7];
        yield 'exit in the finally of a dropped fiber' => ['fiber', 'exit', 'log', 7];
        yield 'exit in a context iteration' => ['iteration', 'exit', 'log', 7];
        yield 'exit in a nested loop' => ['nested', 'exit', 'log', 7];
        yield 'exit in a nested loop, rethrow mode' => ['nested', 'exit', 'rethrow', 7];
        yield 'exit in a nested loop after a throw' => ['nested-after-throw', 'exit', 'rethrow', 7];
        yield 'exit in a nested loop before a throw' => ['nested-before-throw', 'exit', 'rethrow', 7];
        yield 'exit in a vfunc' => ['vfunc', 'exit', 'log', 7];
        yield 'a vfunc that throws after the exit' => ['vfunc-after-exit', 'exit', 'log', 7];
        yield 'a vfunc that throws after the exit, rethrow mode' => ['vfunc-after-exit', 'exit', 'rethrow', 7];
        yield 'exit in the exception handler' => ['handler', 'exit', 'log', 7];
        yield 'exit in the exception handler, rethrow mode' => ['handler', 'exit', 'rethrow', 7];
        yield 'memory limit in a main loop callback' => ['idle', 'memory', 'log', 255];
        yield 'memory limit in a signal handler, rethrow mode' => ['signal', 'memory', 'rethrow', 255];
        yield 'compile error in a main loop callback' => ['idle', 'fatal', 'log', 255];
        yield 'compile error in a signal handler' => ['signal', 'fatal', 'log', 255];
        // gtk4.diagnostics=fatal: reported without the engine's bailout, it unwinds like exit()
        yield 'fatal critical in a signal handler' => ['signal', 'critical', 'log', 255];
        yield 'fatal critical in a main loop callback' => ['idle', 'critical', 'log', 255];
        yield 'fatal critical in a main loop callback, rethrow mode' => ['idle', 'critical', 'rethrow', 255];
        yield 'fatal critical in a context iteration' => ['iteration', 'critical', 'log', 255];
        yield 'fatal critical in a nested loop' => ['nested', 'critical', 'log', 255];
        yield 'fatal critical in a nested loop after a throw' => ['nested-after-throw', 'critical', 'rethrow', 255];
        yield 'fatal critical in a vfunc' => ['vfunc', 'critical', 'log', 255];
    }

    #[DataProvider('endings')]
    public function testTheProcessEndsWhereTheScriptDoes(string $where, string $how, string $mode, int $code): void
    {
        if ($how === 'memory' && getenv('USE_ZEND_ALLOC') === '0') {
            self::markTestSkipped('no memory limit without the Zend allocator (the sanitizer runs)');
        }
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // Output goes to a file, not a pipe: a read from a pipe blocks on Windows whatever the
        // stream is told, and the deadline is the point - a child that never ends fails the test,
        // not the suite.
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-exit');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                '-dgtk4.diagnostics=' . ($how === 'critical' ? 'fatal' : 'warning'),
                __DIR__ . '/scripts/exit.php', $where, $how, $mode],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 30.0;
        do {
            usleep(20_000);   // poll: proc_get_status() has nothing to block on
            $status = proc_get_status($child);
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($child, 9);
        }
        proc_close($child);
        $out = (string) file_get_contents($log);
        unlink($log);

        self::assertFalse($status['running'], "the process never ended:\n$out");
        if ($status['exitcode'] === 77) {
            self::markTestSkipped('no display');
        }
        self::assertStringContainsString('ending', $out);
        self::assertStringNotContainsString('WENT ON', $out);
        if (str_contains($where, 'throw')) {
            self::assertSame(1, substr_count($out, 'handler: RuntimeException'), "reported once:\n$out");
        }
        self::assertStringNotContainsString('A CALLBACK RAN AFTER THE END', $out);
        self::assertStringNotContainsString('UnwindExit', $out, 'an exit is no exception to report');
        self::assertStringNotContainsString('uncaught', strtolower($out));
        self::assertStringContainsString('shutdown function ran', $out);
        self::assertSame($code, $status['exitcode'], $out);
    }
}
