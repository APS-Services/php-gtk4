<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GLib;
use Gtk4\Gtk;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;
use PHPUnit\Framework\TestCase;

abstract class GtkTestCase extends TestCase
{
    /** @var list<GtkWindow> */
    private array $windows = [];

    /** @var list<\Gtk4\GtkWidget> the toplevels alive before the test (earlier ones may leak) */
    private array $toplevels = [];

    private bool $latched = false;

    /**
     * Opaque flag for callbacks: PHPStan cannot see that a by-reference
     * closure variable changes when GTK invokes the handler later.
     */
    protected function latch(): \Closure
    {
        $this->latched = false;
        return function (): void {
            $this->latched = true;
        };
    }

    protected function latched(): bool
    {
        return $this->latched;
    }

    /**
     * Run the default main context until $until() holds or $seconds have passed; whether it
     * held. The deadline is generous on purpose: it only costs time when the test fails anyway.
     * The loop blocks in the context instead of sleeping, so an event is handled the moment it
     * arrives. A 10 ms tick wakes it, to look at state that changes outside the loop (a GDBus
     * worker thread) and to keep the deadline: a blocking iteration nothing wakes never returns.
     * A fixed sleep or a count of iterations instead is what is too short on a loaded runner.
     */
    public static function pumpUntil(callable $until, float $seconds = 20.0): bool
    {
        $deadline = microtime(true) + $seconds;
        $tick = null;   // only once there is something to wait for
        try {
            while (!$until()) {
                if (microtime(true) >= $deadline) {
                    return false;
                }
                $tick ??= GLib::timeout_add(10, static fn(): bool => true);
                GLib::main_context_iteration(true);
            }
            return true;
        } finally {
            if ($tick !== null) {
                GLib::source_remove($tick);
            }
        }
    }

    /**
     * Run the default main context for $seconds: only for a wait that is about time itself (no
     * event to come, pacing input); a wait for something to happen is {@see pumpUntil()}.
     */
    public static function pumpFor(float $seconds): void
    {
        self::pumpUntil(static fn(): bool => false, $seconds);
    }

    /**
     * Hide a callable's identity from static analysis so tests can pass
     * deliberately wrong arguments through it.
     */
    protected static function opaque(callable $c): callable
    {
        return $c;
    }

    /**
     * A toplevel lives until it is destroyed, whoever drops the handle: one a test leaves
     * behind stays for every later test, in whatever state the test put it, and GTK walks every
     * toplevel on a theme or setting change (that walk crashed the suite on a swept one). Every
     * window a test builds goes through window() or ownWindow(); one GTK opens (a dialog a
     * method shows) is the test's to close. Destroyed here, so one leak fails one test, not
     * every test after it; the class names are what tearDown() fails with.
     *
     * @return list<string>
     */
    private function destroyLeftToplevels(): array
    {
        $left = array_values(array_filter(
            GtkWindow::list_toplevels(),
            fn(\Gtk4\GtkWidget $w): bool => !in_array($w, $this->toplevels, true),
        ));
        $this->toplevels = [];
        foreach ($left as $w) {
            if ($w instanceof GtkWindow) {
                $w->destroy();
            }
        }
        return array_map(get_class(...), $left);
    }

    protected function window(): GtkWindow
    {
        return $this->ownWindow(new GtkWindow());
    }

    /**
     * A window the test built itself, destroyed in tearDown() like window()'s: GTK keeps a
     * toplevel alive until it is destroyed, whoever drops the handle, so one a test forgets
     * stays for every later test.
     *
     * @template T of GtkWindow
     * @param T $w
     * @return T
     */
    protected function ownWindow(GtkWindow $w): GtkWindow
    {
        $this->windows[] = $w;
        return $w;
    }

    /**
     * Allocate $widget the way its parent would: measure it first and never below the minimum
     * it reports. A GTK built with consistency checks (gvsbuild's, which the Windows jobs use)
     * warns on either - "Allocating size to GtkBox ... without calling gtk_widget_measure()",
     * "Allocation height too small" - and GtkTestCase fails the test on a GTK warning.
     */
    protected function allocate(GtkWidget $widget, int $width, int $height): void
    {
        [$minWidth] = $widget->measure(GtkOrientation::Horizontal, -1);
        $width = max($width, $minWidth);
        [$minHeight] = $widget->measure(GtkOrientation::Vertical, $width);
        $widget->allocate($width, max($height, $minHeight));
    }

    /**
     * Whether this class is allowed to trip GLib preconditions.
     *
     * A GTK CRITICAL is how GTK says "PHP handed me something I refuse", so on an ordinary test
     * it means a missing guard at the boundary - the binding should have raised a PHP error
     * before reaching GTK. Only the suites whose job is to hand GTK bad values on purpose
     * (RobustnessTest's sweep, ArgumentGuardTest's pinned cases) and the ones that exercise the
     * uncaught-handler report itself (ErrorTest) may answer true.
     */
    protected function toleratesGtkCriticals(): bool
    {
        return false;
    }

    /** @var list<string> substrings passed to expectsGtkCritical() by the running test */
    private array $expectedCriticals = [];

    /** @var list<string> GLib CRITICAL/WARNING text, collected by the setUp() handler */
    private array $diagnostics = [];

    /** @var list<string> GLib MESSAGE text (E_NOTICE): advice, absorbed but never fatal */
    private array $notices = [];

    /**
     * Declare that *this* test deliberately provokes the GLib precondition whose message contains
     * $substring - the complaint is the behaviour under test, not a missing guard. Prefer fixing
     * the boundary; use this only where the point is what GTK does when its own rule is broken.
     *
     * The substring is asserted both ways in tearDown(): a critical that matches no declaration
     * fails the test, and a declaration that nothing matched fails it too, so neither a *new*
     * complaint nor a stale expectation can hide here. Call it once per distinct message.
     */
    protected function expectsGtkCritical(string $substring): void
    {
        $this->expectedCriticals[] = $substring;
    }

    /**
     * `gtk4.diagnostics` defaults to `warning`, so GLib's own messages arrive as E_WARNINGs we
     * collect here - the suite gates on exactly what a shipped build does. GTK's advice
     * (`G_LOG_LEVEL_MESSAGE` -> E_NOTICE, "GtkDialog mapped without a transient parent") is
     * collected too so it stays out of the run's output, but it never fails a test:
     * {@see takeGtkNotices()} is how a test that cares asserts one.
     */
    protected function setUp(): void
    {
        $this->toplevels = GtkWindow::list_toplevels();
        $this->diagnostics = [];
        $this->notices = [];
        set_error_handler(function (int $severity, string $message): bool {
            if ($severity === E_NOTICE) {
                $this->notices[] = $message;
            } else {
                $this->diagnostics[] = $message;
            }
            return true;
        }, E_WARNING | E_NOTICE);
    }

    /**
     * The GTK advice collected so far, and clear it.
     *
     * @return list<string>
     */
    protected function takeGtkNotices(): array
    {
        $taken = $this->notices;
        $this->notices = [];
        return $taken;
    }

    /**
     * The GLib CRITICAL/WARNING text collected so far, without clearing it - for a suite that
     * answers `toleratesGtkCriticals()` and gates on its own terms ({@see RobustnessTest}).
     *
     * @return list<string>
     */
    protected function gtkCriticals(): array
    {
        return array_values(array_unique($this->diagnostics));
    }

    /**
     * GTK reporting about the *machine* rather than about the value it was handed: the same call
     * is silent on a desktop and a complaint on a headless runner, so neither the gate below nor
     * an expectsGtkCritical() can hold it - it would fail in one environment or the other.
     * RobustnessTest::gateAgainstPinnedList() filters its sweeps the same way, for the same
     * reason. Only what is genuinely environmental belongs here, with the test that met it.
     * {@see GtkInstances::webView()} filters with it too, where no test's handler runs yet.
     */
    public const array ENVIRONMENTAL = [
        // No notification daemon on a CI runner, so GtkPrintOperation cannot deliver the
        // "printing finished" notification it sends when the job completes (PrintTest).
        'unable to send notifications through org.freedesktop.Notifications',
        // The same shape on Windows, where GIO's backend has no actions at all: a notification
        // with a button is delivered without it rather than refused (NotificationTest).
        'Notification actions are unsupported by this Windows backend',
        // The suite runs with GL off (tests/run.sh, ci.sh's GL_OFF), and WebKit says so once per
        // process, when its first web view asks GTK for GL (the WebKit* tests, GtkInstances).
        'Disabled hardware acceleration because GTK failed to initialize GL',
    ];

    protected function tearDown(): void
    {
        restore_error_handler();
        foreach ($this->windows as $w) {
            $w->destroy();
        }
        $this->windows = [];
        Gtk::set_exception_handler(null);
        $leaked = $this->destroyLeftToplevels();
        $this->failOnGtkComplaints();
        if ($leaked !== []) {
            self::fail('this test left toplevels behind: ' . implode(', ', $leaked));
        }
    }

    /** The GTK-complaint gate of tearDown(): see expectsGtkCritical(). */
    private function failOnGtkComplaints(): void
    {

        $logs = array_values(array_filter(
            array_unique($this->diagnostics),
            static function (string $log): bool {
                foreach (self::ENVIRONMENTAL as $substring) {
                    if (str_contains($log, $substring)) {
                        return false;
                    }
                }
                return true;
            },
        ));
        $expected = $this->expectedCriticals;
        $this->diagnostics = [];
        $this->notices = [];
        $this->expectedCriticals = [];
        if ($this->toleratesGtkCriticals()) {
            return;
        }

        $unexpected = array_values(array_filter($logs, static function (string $log) use ($expected): bool {
            foreach ($expected as $substring) {
                if (str_contains($log, $substring)) {
                    return false;
                }
            }
            return true;
        }));
        if ($unexpected !== []) {
            self::fail(
                'GTK complained during this test - the binding should have refused the value '
                . "before GTK saw it:\n  " . implode("\n  ", $unexpected),
            );
        }

        $unmatched = array_values(array_filter($expected, static function (string $substring) use ($logs): bool {
            foreach ($logs as $log) {
                if (str_contains($log, $substring)) {
                    return false;
                }
            }
            return true;
        }));
        if ($unmatched !== []) {
            self::fail(
                'expectsGtkCritical() declared a complaint GTK never made - drop it, or fix the '
                . "substring:\n  " . implode("\n  ", $unmatched),
            );
        }
    }

    /**
     * Run a callback that throws inside a signal handler and return what the
     * exception handler received: [message, origin, code] or null.
     *
     * @return array{0:string,1:string,2:int}|null
     */
    protected function captureHandlerException(callable $trigger): ?array
    {
        $captured = null;
        Gtk::set_exception_handler(function (\Throwable $e, string $origin) use (&$captured): void {
            $captured = [$e->getMessage(), $origin, $e->getCode()];
        });
        $trigger();
        Gtk::set_exception_handler(null);
        return $captured;
    }

    /**
     * Every Throwable the exception handler receives while $trigger runs, in order.
     *
     * @return list<array{class-string<\Throwable>, string, string}> class, message, origin
     */
    protected function captureHandlerExceptions(callable $trigger): array
    {
        $captured = [];
        Gtk::set_exception_handler(static function (\Throwable $e, string $origin) use (&$captured): void {
            $captured[] = [$e::class, $e->getMessage(), $origin];
        });
        try {
            $trigger();
        } finally {
            Gtk::set_exception_handler(null);
        }
        return $captured;
    }

    /**
     * Run $body as the body of a zero-parameter closure compiled without this file's strict_types
     * (eval'd code has none): the weak coercion paths, from a frame that has no parameters.
     *
     * @param array<string, mixed> $vars bound into the closure by name
     */
    protected function weakly(string $body, array $vars = []): mixed
    {
        $use = $vars === [] ? '' : ' use ($' . implode(', $', array_keys($vars)) . ')';
        $factory = eval('return static function (array $vars) { extract($vars); '
            . "return static function ()$use { $body }; };");
        self::assertIsCallable($factory);
        $run = $factory($vars);
        self::assertIsCallable($run);
        return $run();
    }
}
