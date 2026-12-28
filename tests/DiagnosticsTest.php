<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GdkCursor;
use Gtk4\GdkTexture;
use Gtk4\Gtk;
use Gtk4\GtkButton;
use Gtk4\GtkEntry;
use Gtk4\GtkWindow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GLib's own diagnostics reported as PHP errors (src/core/diagnostics.cpp).
 *
 * The reporting itself cannot happen where GLib logs - the writer runs inside GTK frames -
 * so what is worth pinning here is that it happens at all, that it names the PHP line that
 * caused it rather than wherever the message was recorded, and that `gtk4.diagnostics`
 * decides. `fatal`, which ends the process, is asserted in tests/phpt instead.
 */
final class DiagnosticsTest extends GtkTestCase
{
    /** Every test here provokes a GLib precondition on purpose; that is the subject. */
    protected function toleratesGtkCriticals(): bool
    {
        return true;
    }

    /** @var list<array{string,string,int}> */
    private array $seen = [];

    /**
     * Collect diagnostics as [message, file, line] for the duration of $body. GtkTestCase's
     * own handler stays underneath, so anything not collected here still fails the test.
     */
    private function collect(callable $body): void
    {
        $this->seen = [];
        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->seen[] = [$message, $file, $line];
            return true;
        }, E_WARNING);
        try {
            $body();
        } finally {
            restore_error_handler();
        }
    }

    public function testGlibCriticalBecomesAWarningAtTheCallingLine(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');
        $this->collect(function () use ($entry): void {
            $entry->get_chars(1, 0);
            $expectedLine = __LINE__ - 1;
            self::assertCount(1, $this->seen);
            [$message, $file, $line] = $this->seen[0];
            self::assertStringContainsString('gtk_editable_get_chars', $message);
            self::assertStringContainsString("assertion 'end_pos", $message);
            self::assertSame(__FILE__, $file);
            self::assertSame($expectedLine, $line);
        });
    }

    /**
     * A call that records GTK's complaint and then throws: the complaint is reported once the
     * exception is caught, still at the line that made the call. zend_error() runs no handler
     * while an exception is in flight, so reporting it there lost it.
     */
    public function testACriticalBeforeAThrowIsReportedAfterTheCatch(): void
    {
        $texture = GdkTexture::new_from_bytes((string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        ));
        $this->collect(function () use ($texture): void {
            $expectedLine = __LINE__ + 2;
            try {
                GdkCursor::new_from_texture($texture, 1000, 1000, null);
                self::fail('a cursor whose hotspot lies outside its texture');
            } catch (\Error $e) {
                // an internal call: the first safe point after the catch, where the report lands
                self::assertStringContainsString(
                    'Gtk4\\GdkCursor::new_from_texture(): GTK refused to create the object',
                    $e->getMessage(),
                );
            }
            self::assertCount(1, $this->seen);
            [$message, $file, $line] = $this->seen[0];
            self::assertStringContainsString('gdk_cursor_new_from_texture', $message);
            self::assertSame(__FILE__, $file);
            self::assertSame($expectedLine, $line);
        });
    }

    /**
     * An error handler that throws on the first of two waiting reports (a framework's
     * ErrorException) leaves the second for the safe point after its catch: with an exception in
     * flight the engine runs no handler, and the report was lost.
     */
    public function testAHandlerThatThrowsDoesNotLoseTheNextReport(): void
    {
        $texture = GdkTexture::new_from_bytes((string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        ));
        $seen = [];
        set_error_handler(function (int $severity, string $message) use (&$seen): bool {
            $seen[] = $message;
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            try {
                // two refusals, both caught: their CRITICALs wait in one queue
                try {
                    GdkCursor::new_from_texture($texture, 1000, 1000, null);
                } catch (\Error) {
                }
                try {
                    GdkCursor::new_from_texture($texture, 2000, 2000, null);
                } catch (\Error) {
                }
                $point = strlen('a safe point: the first report, and the handler throws');
                self::fail('the handler did not throw');
            } catch (\ErrorException $e) {
                self::assertStringContainsString('gdk_cursor_new_from_texture', $e->getMessage());
            }
            $point = strlen('the next safe point: the second report');
        } catch (\ErrorException) {
            // the second one throws as well, from here
        } finally {
            restore_error_handler();
        }
        self::assertCount(2, $seen);
    }

    /**
     * A burst: refusals that each throw and are caught, with no safe point between them that sees no
     * exception in flight, all wait in one queue. They arrive at the next safe point once each, in the
     * order GTK made them, at the line of their own call; a handler that throws in the middle stops the
     * flush, and the rest follow at the safe point after its catch.
     */
    public function testABurstArrivesInOrderAtTheLinesThatCausedIt(): void
    {
        $n = 50;
        $texture = GdkTexture::new_from_bytes((string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        ));
        $file = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-burst');
        // one refusal per line from line 2 on; \count() is an opcode, no call: still no safe point
        file_put_contents($file, "<?php\n" . str_repeat(
            "try { \\Gtk4\\GdkCursor::new_from_texture(\$texture, 1000, 1000, null); } catch (\\Error) {}\n",
            $n,
        ) . "\$queued = \\count(\$seen);\n");
        $seen = [];
        $queued = -1;
        set_error_handler(function (int $severity, string $message, string $at, int $line) use (&$seen): bool {
            self::assertStringContainsString('gdk_cursor_new_from_texture', $message);
            $seen[] = [$at, $line];
            if (\count($seen) === 20) {
                throw new \ErrorException('stops the flush');
            }
            return true;
        }, E_WARNING);
        try {
            try {
                include $file;
                $point = hrtime(true);  // the safe point after a call: reports 1 to 20
            } catch (\ErrorException) {
            }
            $point = hrtime(true);  // the next one: the 30 still waiting
        } finally {
            restore_error_handler();
            unlink($file);
        }
        self::assertSame(0, $queued, 'reported before the burst reached a safe point');
        self::assertSame(array_map(static fn(int $line): array => [$file, $line], range(2, $n + 1)), $seen);
    }

    /**
     * The burst's cases that end the process, each in a child (tests/scripts/diagnostics-burst.php):
     * GTK refusing again inside the error handler, a fatal one recorded behind waiting warnings, an
     * engine fatal inside the error handler (shutdown-bailout: while request shutdown reports the burst;
     * fatal-bailout: with a fatal one behind), a handler that throws at request shutdown (shutdown-throw), and
     * one that suspends its fiber in the middle of the burst (fiber).
     *
     * @return iterable<string, array{string, list<string>, int}>
     */
    public static function burstEndings(): iterable
    {
        $burst = ['report 2', 'report 3', 'report 4', 'report 5', 'report 6'];
        // on GLib's writer every time, not back into the queue: no report of its own, no loop
        yield 'reentry' => ['reentry', [...$burst, 'done after 5 report(s)'], 0];
        // the E_ERROR goes first, the four warnings after it: the first fatal ends the script
        yield 'fatal' => ['fatal', [$burst[0], 'the handler threw', 'Fatal error: Gdk: gdk_cursor_new_from_texture',
            ...\array_slice($burst, 1)], 255];
        // reported once each at the next safe point, by PHP itself: the bailout took the handler along; a
        // GTK message after it reaches the handler set then
        yield 'bailout' => ['bailout', [$burst[0], $burst[1], 'Fatal error: Cannot redeclare function',
            'line 4', 'line 5', 'line 6', 'shutdown function ran', 'late report: Gtk: gtk_editable_get_chars'], 255];
        // the same in RSHUTDOWN: the rest still arrive, and the process ends the way a fatal error ends it
        yield 'shutdown-bailout' => ['shutdown-bailout', [$burst[0], $burst[1],
            'Fatal error: Cannot redeclare function', 'line 4', 'line 5', 'line 6'], 255];
        // each exception the handler throws in RSHUTDOWN is reported, once, after the report it threw in
        $thrown = array_map(static fn(string $report): array => [$report, 'Fatal error: Uncaught ErrorException: stop '
            . substr($report, 7)], $burst);
        yield 'shutdown-throw' => ['shutdown-throw', array_merge(...$thrown), 255];
        // the suspended flush keeps its guard: request shutdown still reports the rest, by PHP itself (the
        // suspended report holds the handler), and ends
        yield 'fiber' => ['fiber', [$burst[0], 'Fatal error: Cannot redeclare function', 'shutdown function ran',
            'line 3', 'line 4', 'line 5', 'line 6'], 255];
        // the critical behind the warning the handler bailed out at is a warning now: no second fatal error
        // ends the shutdown function
        yield 'fatal-bailout' => ['fatal-bailout', ['report ', 'Fatal error: Cannot redeclare function',
            'Warning: Gtk: gtk_scrolled_window_set_min_content_height', 'shutdown function ran'], 255];
    }

    /** @param list<string> $expected what the child prints, in this order */
    #[DataProvider('burstEndings')]
    public function testABurstThatEndsTheProcess(string $case, array $expected, int $code): void
    {
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-burst');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                __DIR__ . '/scripts/diagnostics-burst.php', $case, '5'],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 30.0;
        do {
            usleep(20_000);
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
        $at = 0;
        foreach ($expected as $line) {
            $found = strpos($out, $line, $at);
            self::assertNotFalse($found, "'$line' after offset $at:\n$out");
            $at = $found + \strlen($line);
        }
        self::assertStringNotContainsString('WENT ON', $out);
        // five reports in all, by the handler (from any file) or by PHP: none twice, none of an entry
        // already taken; what GTK says at startup (no accessibility bus, say) is no report of the burst
        if ($case !== 'fatal-bailout') {
            self::assertSame(5, preg_match_all('/^(report |Warning: Gdk: gdk_cursor_new_from_texture)/m', $out), $out);
        }
        if ($case === 'reentry') {
            self::assertSame(5, substr_count($out, 'gtk_editable_get_chars'), $out);
        }
        $printed = ['bailout' => 3, 'shutdown-bailout' => 3, 'fiber' => 4, 'fatal-bailout' => 1][$case] ?? null;
        if ($printed !== null) {
            // every warning PHP prints after the bailout, whatever its text: an entry already taken would come
            // back with none ("Warning:  in Unknown on line 0"), which the count above does not see
            $after = substr($out, (int) strpos($out, 'Cannot redeclare'));
            self::assertSame($printed, preg_match_all('/^Warning:/m', $after), $out);
        }
        if ($case === 'fatal-bailout') {
            self::assertStringNotContainsString('Fatal error: Gtk', $out);
        }
        if ($case === 'bailout') {
            self::assertSame(1, substr_count($out, 'late report:'), $out);
        }
        if ($case === 'shutdown-throw') {
            self::assertSame(5, substr_count($out, 'Uncaught ErrorException'), $out);
        }
        self::assertSame($code, $status['exitcode'], $out);
    }

    /**
     * The handler of Gtk::set_exception_handler() replaces php-gtk4's warning, so it decides what a shared
     * log gets: the example in docs/INSTALL.md (gtk4.diagnostics), run as it stands there, forwards origin
     * and type, and neither the message nor the exception's fields.
     */
    public function testTheDocsExceptionHandlerForwardsOriginAndType(): void
    {
        $docs = (string) file_get_contents(__DIR__ . '/../docs/INSTALL.md');
        $found = preg_match('/```php\n(use Gtk4\\\\Gtk;\n\nGtk::set_exception_handler\(.*?)```/s', $docs, $example);
        self::assertSame(1, $found, 'the example in docs/INSTALL.md');
        $log = new class {
            /** @var list<array{string, array<string, mixed>}> */
            public array $entries = [];

            /** @param array<string, mixed> $context */
            public function error(string $message, array $context): void
            {
                $this->entries[] = [$message, $context];
            }
        };
        eval($example[1]);  // our own docs, with $log in scope
        // what a shared log must not see, in a private field
        $declined = new class ('not for the log', 'tok_4242') extends \RuntimeException {
            public function __construct(string $message, private readonly string $token)
            {
                parent::__construct($message);
            }

            public function token(): string
            {
                return $this->token;
            }
        };
        $button = new GtkButton();
        $button->connect('clicked', static function () use ($declined): never {
            throw $declined;
        });
        $this->collect(static function () use ($button): void {
            $button->emit('clicked');
        });

        self::assertSame([], $this->seen, 'the handler replaces the warning');
        self::assertCount(1, $log->entries);
        self::assertSame('clicked', $log->entries[0][1]['origin']);
        self::assertSame($declined::class, $log->entries[0][1]['type']);
        self::assertStringNotContainsString('not for the log', serialize($log->entries));
        self::assertStringNotContainsString($declined->token(), serialize($log->entries));
    }

    /** The domain GLib logged under is kept, so the message says who complained. */
    public function testMessageCarriesTheGlibDomain(): void
    {
        $entry = new GtkEntry();
        $this->collect(function () use ($entry): void {
            $entry->get_chars(5, 1);
        });
        self::assertNotSame([], $this->seen);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9-]+: /', $this->seen[0][0]);
    }

    /** GTK keeps running: `warning` reports and returns, it does not abort the call. */
    public function testTheCallStillReturnsItsDeclaredType(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');
        $this->collect(function () use ($entry): void {
            self::assertSame('', $entry->get_chars(1, 0));
            self::assertSame('hello', $entry->get_chars(0, -1));
        });
    }

    /** A message raised while a PHP signal handler runs belongs to the handler's line. */
    public function testAttributionInsideASignalHandler(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');
        $win = $this->window();
        $line = 0;
        $win->connect('notify::title', function () use ($entry, &$line): void {
            $entry->get_chars(1, 0);
            $line = __LINE__ - 1;
        });
        $this->collect(function () use ($win): void {
            $win->set_title('x');
        });
        self::assertCount(1, $this->seen);
        self::assertSame(__FILE__, $this->seen[0][1]);
        self::assertSame($line, $this->seen[0][2]);
    }

    /** php-gtk4's own report of an uncaught handler exception is an E_WARNING, never fatal. */
    public function testUncaughtHandlerExceptionIsReportedAsAWarning(): void
    {
        $win = new GtkWindow();
        $win->connect('notify::title', function (): void {
            throw new \RuntimeException('boom');
        });
        $this->collect(function () use ($win): void {
            $win->set_title('x');
        });
        $win->destroy();
        self::assertCount(1, $this->seen);
        self::assertStringContainsString('uncaught RuntimeException', $this->seen[0][0]);
        self::assertStringContainsString('boom', $this->seen[0][0]);
    }

    public function testOffDropsTheMessageEntirely(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');
        $previous = (string) ini_get('gtk4.diagnostics');
        self::assertSame('warning', $previous, 'warning is the default the suite runs at');
        ini_set('gtk4.diagnostics', 'off');
        try {
            $this->collect(function () use ($entry): void {
                self::assertSame('', $entry->get_chars(1, 0));
            });
            self::assertSame([], $this->seen);
        } finally {
            ini_set('gtk4.diagnostics', $previous);
        }
    }

    /**
     * `off` silences GLib, not the script: an exception a handler threw and nothing caught is
     * still reported. Dropping it left the application running in a state the script never saw.
     */
    public function testOffStillReportsAnUncaughtHandlerException(): void
    {
        $win = $this->window();
        $win->connect('notify::title', function (): void {
            throw new \RuntimeException('not lost under off');
        });
        $previous = (string) ini_get('gtk4.diagnostics');
        ini_set('gtk4.diagnostics', 'off');
        try {
            $this->collect(function () use ($win): void {
                $win->set_title('x');
            });
        } finally {
            ini_set('gtk4.diagnostics', $previous);
        }
        self::assertCount(1, $this->seen);
        self::assertStringContainsString('uncaught RuntimeException', $this->seen[0][0]);
        self::assertStringContainsString('not lost under off', $this->seen[0][0]);
    }

    /**
     * Under `off` too, what the error handler raises while a report is handed to it goes to GLib's
     * writer, not into the queue being flushed: queued, it would come straight back to the handler.
     */
    public function testOffDoesNotFeedTheErrorHandlerWhatItRaises(): void
    {
        $win = $this->window();
        $win->connect('notify::title', function (): void {
            throw new \RuntimeException('again');
        });
        $calls = 0;
        $previous = (string) ini_get('gtk4.diagnostics');
        ini_set('gtk4.diagnostics', 'off');
        set_error_handler(function () use ($win, &$calls): bool {
            if (++$calls < 5) {  // bounded: the loop this guards against has no end
                $win->set_title("title $calls");
            }
            return true;
        }, E_WARNING);
        try {
            $win->set_title('x');
        } finally {
            restore_error_handler();
            ini_set('gtk4.diagnostics', $previous);
        }
        self::assertSame(1, $calls);
    }

    /**
     * G_DEBUG=fatal-criticals is the developer's choice and GLib aborts at the first critical, but
     * no longer in silence, as when the writer recorded the message for a safe point the process
     * never reached.
     */
    public function testAFatalGlibMessageIsPrintedBeforeGlibAborts(): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-fatal');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-r',
                '$e = Gtk4\Gtk::init() ? new Gtk4\GtkEntry() : exit(77); $e->get_chars(1, 0); echo "WENT ON";'],
            ChildOutput::to($log),
            $pipes,
            null,
            ['G_DEBUG' => 'fatal-criticals'] + getenv(),
        );
        self::assertIsResource($child);
        // a deadline, as in ExitTest: a crash dialog (Windows) must fail the test, not stall the suite
        $deadline = microtime(true) + 30.0;
        do {
            usleep(20_000);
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
        self::assertStringNotContainsString('WENT ON', $out);
        self::assertStringContainsString("gtk_editable_get_chars: assertion 'end_pos", $out);
    }

    /** An unknown mode is refused, so a typo cannot silently pick a policy. */
    public function testUnknownModeIsRefused(): void
    {
        self::assertFalse(@ini_set('gtk4.diagnostics', 'louder'));
        self::assertSame('warning', ini_get('gtk4.diagnostics'));
    }

    /** The report reaches a handler that only asked for E_WARNING, i.e. it is one. */
    public function testSeverityIsEWarning(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');
        $severity = 0;
        set_error_handler(function (int $s) use (&$severity): bool {
            $severity = $s;
            return true;
        });
        try {
            $entry->get_chars(1, 0);
        } finally {
            restore_error_handler();
        }
        self::assertSame(E_WARNING, $severity);
    }
}
