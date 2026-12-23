<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\GApplication;
use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\GSimpleAction;
use Gtk4\Gtk;

/** Gtk4\GMainLoop + Gtk4\GLib idle/timeout sources. */
final class MainLoopTest extends GtkTestCase
{
    public function testIdleCallbackRunsAndLoopQuits(): void
    {
        $loop = new GMainLoop();
        $ran = false;
        GLib::idle_add(function () use (&$ran, $loop): bool {
            $ran = true;
            $loop->quit();
            return false;
        });
        self::assertFalse($loop->is_running());
        $loop->run();
        self::assertTrue($ran);
        self::assertFalse($loop->is_running());
    }

    /**
     * Zend unwinds a dropped fiber like an exit(): that ends the loops it runs itself, here an
     * application's held one (its `activate` runs outside a dispatch, so the fiber may suspend
     * there), and not the loop whose callback dropped it.
     */
    public function testAFiberDroppedInACallbackDoesNotEndTheLoop(): void
    {
        $loop = new GMainLoop();
        $ran = [];
        GLib::idle_add(function () use ($loop, &$ran): void {
            $action = new GSimpleAction('a');
            $action->connect('activate', static fn() => \Fiber::suspend());
            $signal = new \Fiber(static fn() => $action->emit('activate', null));
            $signal->start();
            unset($signal);
            $ran[] = 'signal dropped';
            $app = new GApplication(sprintf('org.phpgtk4.tests.mainloop.p%d', getmypid()), 1 << 5);
            $app->connect('activate', static function () use ($app): void {
                $app->hold();
                \Fiber::suspend();
            });
            $running = new \Fiber(static fn(): int => $app->run([]));
            $running->start();
            $ran[] = $running->isSuspended() ? 'suspended in activate' : 'not suspended';
            unset($running);
            $ran[] = 'application dropped';
            GLib::timeout_add(1, function () use ($loop, &$ran): bool {
                $ran[] = 'outer still runs';
                $loop->quit();
                return false;
            });
        });
        $loop->run();
        self::assertSame(
            ['signal dropped', 'suspended in activate', 'application dropped', 'outer still runs'],
            $ran,
        );
    }

    /**
     * A fiber that suspends in a callback of a loop it runs itself, resumed from a callback of a
     * later loop, left GLib the source it had freed (GLib puts back the source it dispatched
     * before when a dispatch returns): the next GTask hung on it. So the suspend is refused; checked
     * in a child process (tests/scripts/fiber-loop.php), as a build without the refusal hangs there.
     */
    public function testAFiberCannotSuspendInACallbackOfItsOwnLoop(): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // a file, not a pipe: a read from a pipe blocks on Windows whatever the stream is told
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-fiber-loop');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                __DIR__ . '/scripts/fiber-loop.php'],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 20.0;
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
        self::assertSame(0, $status['exitcode'], "the process ended with {$status['exitcode']}"
            . ($status['signaled'] ? " (signal {$status['termsig']})" : '') . ":\n$out");
        self::assertSame([
            'FiberError: Cannot suspend in a callback of a main loop the fiber runs itself: GLib would be left '
                . 'with a freed source - start a Fiber in the callback for work that suspends',
            'the fiber ended',
            'done',
        ], explode("\n", trim($out)));
    }

    /** The same for a loop the fiber drives with main_context_iteration(). */
    public function testAFiberCannotSuspendInACallbackOfItsOwnIteration(): void
    {
        $fiber = new \Fiber(static function (): string {
            $result = 'no callback ran';
            GLib::idle_add(static function () use (&$result): void {
                try {
                    \Fiber::suspend();
                    $result = 'suspended';
                } catch (\FiberError) {
                    $result = 'refused';
                }
            });
            while ($result === 'no callback ran' && GLib::main_context_iteration(true)) {
            }
            return $result;
        });
        $fiber->start();
        while ($fiber->isSuspended()) {
            $fiber->resume();
        }
        self::assertSame('refused', $fiber->getReturn());
    }

    /** Not caught in Rethrow mode, the refusal ends the fiber's loop and comes out of start(). */
    public function testTheRefusalLeavesTheFibersLoopInRethrowMode(): void
    {
        $loop = new GMainLoop();
        $fiber = new \Fiber(static function () use ($loop): void {
            GLib::idle_add(static fn() => \Fiber::suspend());
            $loop->run();
        });
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $fiber->start();
            self::fail('the suspend went through');
        } catch (\FiberError $e) {
            self::assertStringStartsWith('Cannot suspend in a callback of a main loop', $e->getMessage());
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }
        self::assertTrue($fiber->isTerminated());
        self::assertFalse($loop->is_running());
    }

    /**
     * What such a callback may still do: start a fiber that suspends, which a later loop resumes;
     * and a fiber whose loop returned suspends as any other.
     */
    public function testAFibersLoopMayStartFibersThatSuspend(): void
    {
        $first = new GMainLoop();
        $later = new GMainLoop();
        $inner = null;
        $fiber = new \Fiber(static function () use ($first, &$inner): mixed {
            GLib::idle_add(static function () use ($first, &$inner): void {
                $first->quit();  // first: a refusal below fails the test instead of hanging it
                $inner = new \Fiber(static fn(): mixed => \Fiber::suspend('inner suspended'));
                $inner->start();
            });
            $first->run();
            return \Fiber::suspend('outer suspended');
        });
        self::assertSame('outer suspended', $fiber->start());
        self::assertInstanceOf(\Fiber::class, $inner);
        GLib::idle_add(static function () use ($fiber, $inner, $later): void {
            $later->quit();
            $inner->resume('inner');
            $fiber->resume('outer');
        });
        $later->run();
        self::assertSame('inner', $inner->getReturn());
        self::assertSame('outer', $fiber->getReturn());
    }

    /**
     * The depth a fiber may suspend at is the one of its last resume: resumed in a callback, it
     * suspends there again; resumed outside any, it may not suspend in a callback of its own loop.
     */
    public function testAFiberSuspendsAtTheDepthOfItsLastResume(): void
    {
        $fiber = new \Fiber(static function (): string {
            \Fiber::suspend('outside');
            try {
                \Fiber::suspend('in a callback');
            } catch (\FiberError) {
                return 'refused in a callback';
            }
            $own = new GMainLoop();
            $result = 'no callback ran';
            GLib::idle_add(static function () use ($own, &$result): void {
                $own->quit();
                try {
                    \Fiber::suspend('in its own loop');
                    $result = 'suspended in its own loop';
                } catch (\FiberError) {
                    $result = 'refused in its own loop';
                }
            });
            $own->run();
            return $result;
        });
        self::assertSame('outside', $fiber->start());
        $later = new GMainLoop();
        $got = null;
        GLib::idle_add(static function () use ($fiber, $later, &$got): void {
            $later->quit();
            $got = $fiber->resume();
        });
        $later->run();
        self::assertSame('in a callback', $got);
        while ($fiber->isSuspended()) {
            $fiber->resume();
        }
        self::assertSame('refused in its own loop', $fiber->getReturn());
    }

    public function testTimeoutRepeatsWhileReturningTrue(): void
    {
        $loop = new GMainLoop();
        $ticks = 0;
        GLib::timeout_add(1, function () use (&$ticks, $loop): bool {
            $ticks++;
            if ($ticks === 3) {
                $loop->quit();
                return false;
            }
            return true;
        });
        $loop->run();
        self::assertSame(3, $ticks);
    }

    public function testMissingReturnRemovesSource(): void
    {
        $loop = new GMainLoop();
        $calls = 0;
        GLib::idle_add(function () use (&$calls): void {
            $calls++;
        });
        GLib::timeout_add(20, function () use ($loop): bool {
            $loop->quit();
            return false;
        });
        $loop->run();
        self::assertSame(1, $calls, 'a void callback runs once (null -> remove)');
    }

    public function testSourceRemoveLeavesSourcesPhpDidNotCreate(): void
    {
        // GDK's display source is among the first ids of the process: removing it stopped every
        // event, so no window got input any more.
        foreach (range(1, 64) as $id) {
            self::assertFalse(GLib::source_remove($id), "source $id is not PHP's");
        }
    }

    public function testSourceRemove(): void
    {
        $loop = new GMainLoop();
        $calls = 0;
        $id = GLib::timeout_add(1, function () use (&$calls): bool {
            $calls++;
            return true;
        });
        self::assertTrue(GLib::source_remove($id));
        self::assertFalse(GLib::source_remove($id), 'second removal reports false');
        GLib::timeout_add(15, function () use ($loop): bool {
            $loop->quit();
            return false;
        });
        $loop->run();
        self::assertSame(0, $calls);
    }

    public function testMainContextIterationDispatchesWithoutRun(): void
    {
        $latch = $this->latch();
        GLib::idle_add(function () use ($latch): bool {
            $latch();
            return false;
        });
        // One non-blocking iteration dispatches the ready sources of the highest priority only: a
        // source another test left pending (seen on Windows) runs ahead of this idle (priority 200).
        $dispatched = false;
        for ($i = 0; $i < 20 && !$this->latched(); $i++) {
            $dispatched = GLib::main_context_iteration(false) || $dispatched;
        }
        self::assertTrue($dispatched, 'an iteration that dispatched answers true');
        self::assertTrue($this->latched(), 'the idle ran without run()');
        // Drain whatever else is ready, then a non-blocking iteration dispatches nothing.
        for ($i = 0; $i < 20; $i++) {
            GLib::main_context_iteration(false);
        }
        self::assertFalse(GLib::main_context_iteration(false));
    }

    public function testMainContextIterationPropagatesInLogModeAsNothing(): void
    {
        $seen = null;
        Gtk::set_exception_handler(function (\Throwable $e) use (&$seen): void {
            $seen = $e;
        });
        GLib::idle_add(static function (): bool {
            throw new \LogicException('logged');
        });
        // Log mode: handler, no propagation. Not one iteration: a source another test left pending
        // can run first (Windows), and the idle then threw into the next test (testReentrantRunIsRefused).
        // Non-blocking: once the idle ran, a blocking iteration would wait forever if the handler missed it.
        for ($i = 0; $i < 20 && $seen === null; $i++) {
            GLib::main_context_iteration(false);
        }
        Gtk::set_exception_handler(null);
        self::assertInstanceOf(\LogicException::class, $seen);
    }

    public function testNegativeIntervalRejected(): void
    {
        $this->expectException(\ValueError::class);
        GLib::timeout_add(-1, fn() => false);
    }

    public function testReentrantRunIsRefused(): void
    {
        $loop = new GMainLoop();
        $inner = null;
        GLib::idle_add(function () use ($loop, &$inner): bool {
            try {
                $loop->run();
            } catch (\LogicException $e) {
                $inner = $e;
            }
            $loop->quit();
            return false;
        });
        $loop->run();
        self::assertInstanceOf(\LogicException::class, $inner);
    }

    public function testExceptionInSourceIsReportedWithOrigin(): void
    {
        $loop = new GMainLoop();
        GLib::idle_add(function () use ($loop): bool {
            $loop->quit();
            throw new \RuntimeException('tick failed');
        });
        $got = $this->captureHandlerException(fn() => $loop->run());
        self::assertSame(['tick failed', 'GLib::idle_add', 0], $got);
    }

    public function testLoopStaysAliveWhileRunningWithoutPhpHandle(): void
    {
        $quit = null;
        $run = function () use (&$quit): void {
            $loop = new GMainLoop();
            $quit = static fn() => $loop->quit();
            GLib::idle_add(function () use (&$quit): bool {
                ($quit)();
                return false;
            });
            $loop->run();
        };
        $run();
        self::assertNotNull($quit);
    }

    public function testTheProgramNameIsGLibs(): void
    {
        // GLib has none until something sets it (GDK falls back to the binary's name for the
        // X11 class); what is set is what is read
        GLib::set_prgname('org.phpgtk4.suite');
        self::assertSame('org.phpgtk4.suite', GLib::get_prgname());

        $this->expectException(\ValueError::class);
        GLib::set_prgname('');
    }
}
