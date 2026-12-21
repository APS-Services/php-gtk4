<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Callables attached to C objects that outlive the request (display, armed
 * sources) must be released in RSHUTDOWN, not after Zend is gone. Runs
 * tests/scripts/shutdown.php in a fresh process and checks it exits cleanly.
 */
final class ShutdownTest extends TestCase
{
    public function testProcessExitsCleanlyWithLiveCallbacks(): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        $cmd = sprintf(
            '%s -n -dextension=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($so),
            escapeshellarg(__DIR__ . '/scripts/shutdown.php'),
        );
        $out = [];
        exec($cmd, $out, $rc);
        $output = implode("\n", $out);
        self::assertSame(0, $rc, "exit code $rc:\n$output");
        self::assertStringContainsString('shutdown ok', $output);
        self::assertStringNotContainsString('never', $output);
        self::assertStringNotContainsString('Segmentation', $output);
        self::assertStringNotContainsString('CRITICAL', $output);
    }

    /** Windows that go with the handles, while rows their column views lost are still held (issue 161). */
    public function testExitWithRowsAColumnViewLost(): void
    {
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        exec(sprintf(
            '%s -n -dextension=%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($so),
            escapeshellarg(__DIR__ . '/scripts/orphan-row.php'),
        ), $out, $rc);
        if ($rc === 77) {
            self::markTestSkipped('no display');
        }

        self::assertSame(0, $rc, "exit code $rc:\n" . implode("\n", $out));
        self::assertSame('done', end($out));
        self::assertStringNotContainsString('CRITICAL', implode("\n", $out));
    }

    /**
     * gtk_init() starts Pango's fontconfig thread even when it finds no display, and the CLI frees
     * its environment as it exits: a thread still loading the configuration then read freed memory
     * in getenv() (a SIGSEGV now and then on a cold font cache). MSHUTDOWN waits for the load. A
     * FIFO as the configuration file holds the thread there until the test writes one, so the
     * child has to be alive after its last line - and exit cleanly once the configuration comes.
     * A process it forked meanwhile has no such thread and would wait forever: it ends at once.
     *
     * @param list<string> $arguments
     */
    #[TestWith([[], "bool(false)\nexiting"])]
    #[TestWith([['fork'], "bool(false)\nchild ended\nexiting"], 'a forked child does not wait')]
    public function testExitWaitsForTheFontconfigLoad(array $arguments, string $expected): void
    {
        if (!function_exists('posix_mkfifo') || !function_exists('pcntl_fork')) {
            self::markTestSkipped('needs posix_mkfifo() and pcntl_fork()');
        }
        $so = getenv('GTK4_SO') ?: './gtk4.so';
        $fifo = sys_get_temp_dir() . '/php-gtk4-fonts-' . getmypid() . '-' . uniqid() . '.conf';
        self::assertTrue(posix_mkfifo($fifo, 0o600));
        // the parent's environment (the asan stage preloads libasan through it), minus the display
        $env = array_diff_key(getenv(), ['DISPLAY' => true, 'WAYLAND_DISPLAY' => true]);
        $env['FONTCONFIG_FILE'] = $fifo;
        $env['GDK_BACKEND'] = 'x11';
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, __DIR__ . '/scripts/font-wait.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($child);
        try {
            // non-blocking, against a deadline: a child that hangs fails the test instead of the suite
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $out = '';
            $deadline = microtime(true) + 30.0;
            while (!str_contains($out, 'exiting') && !feof($pipes[1]) && microtime(true) < $deadline) {
                $out .= (string) fread($pipes[1], 8192);
                usleep(20_000);   // poll: proc_get_status() has nothing to block on
            }
            self::assertStringContainsString($expected, $out, 'the script did not reach its last line');
            // n (non-blocking) opens only once fontconfig's thread has the other end: what is written
            // to a FIFO nobody reads yet is gone with its writer, and the thread would wait forever
            $deadline = microtime(true) + 30.0;
            while (($writer = @fopen($fifo, 'wn')) === false && microtime(true) < $deadline
                && proc_get_status($child)['running']) {
                usleep(20_000);
            }
            self::assertIsResource($writer, 'exited before fontconfig opened its configuration, or it never did');
            self::assertNull(self::exitCode($child, 0.5), 'exited while fontconfig was still loading');
            fwrite($writer, '<?xml version="1.0"?><fontconfig></fontconfig>');
            fclose($writer);
            self::assertSame(0, self::exitCode($child, 30.0), (string) stream_get_contents($pipes[2]));
        } finally {
            if (proc_get_status($child)['running']) {
                proc_terminate($child, 9);
            }
            proc_close($child);
            unlink($fifo);
        }
    }

    /**
     * The exit code of $process once it ends within $seconds, null while it still runs (polled:
     * proc_get_status() reports the code once, to the first call that finds the process gone).
     *
     * @param resource $process
     */
    private static function exitCode($process, float $seconds): ?int
    {
        for ($deadline = microtime(true) + $seconds; microtime(true) < $deadline; usleep(50_000)) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return $status['exitcode'];
            }
        }
        return null;
    }

    /**
     * dl() registers every class at runtime, where OPcache leaves the enum case names
     * un-interned; the engine freed them with the wrong allocator when it unloaded the
     * module ("zend_mm_heap corrupted", src/core/enums.h). The Windows PHP bundles load
     * the extension this way.
     */
    public function testDlUnderOpcacheExitsCleanly(): void
    {
        $module = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // dl() takes a bare file name from extension_dir. A bare GTK4_SO (=gtk4, the installed
        // module) already is one, and dl() adds the platform's suffix to it.
        $extDir = (string) ini_get('extension_dir');
        if (strpbrk($module, '/\\') !== false) {
            $so = (string) realpath($module);
            self::assertFileExists($so);
            [$extDir, $module] = [dirname($so), basename($so)];
        }
        // No ! " or % in the code: Windows' escapeshellarg() blanks them.
        $code = 'dl(' . var_export($module, true) . ');'
            . " echo Gtk4\\GtkAlign::from(Gtk4\\GtkAlign::Center->value)->name, ' ',"
            . " count(Gtk4\\ExceptionMode::cases()), ' ', is_array(opcache_get_status()) ? 'opcache' : '-';";
        $cmd = sprintf(
            // OPcache is built in since PHP 8.5, so -n leaves it there to enable.
            '%s -n -d opcache.enable_cli=1 -d enable_dl=1 -d %s -r %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg('extension_dir=' . $extDir),
            escapeshellarg($code),
        );
        $out = [];
        exec($cmd, $out, $rc);
        $output = implode("\n", $out);
        self::assertSame(0, $rc, "exit code $rc:\n$output");
        self::assertSame('Center 2 opcache', $output);
    }
}
