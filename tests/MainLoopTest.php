<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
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

    /** Zend unwinds a dropped fiber like an exit(): that ends the loops it runs itself, no other. */
    public function testAFiberDroppedInACallbackDoesNotEndTheLoop(): void
    {
        $loop = new GMainLoop();
        $inner = new GMainLoop();
        $ran = [];
        GLib::idle_add(function () use ($loop, $inner, &$ran): void {
            $action = new GSimpleAction('a');
            $action->connect('activate', static fn() => \Fiber::suspend());
            $signal = new \Fiber(static fn() => $action->emit('activate', null));
            $signal->start();
            unset($signal);
            $ran[] = 'signal dropped';
            $nested = new \Fiber(static fn() => $inner->run());
            GLib::idle_add(static function (): void {
                \Fiber::suspend();
            });
            $nested->start();
            unset($nested);
            $ran[] = $inner->is_running() ? 'inner still runs' : 'inner ended';
            GLib::timeout_add(1, function () use ($loop, &$ran): bool {
                $ran[] = 'outer still runs';
                $loop->quit();
                return false;
            });
        });
        $loop->run();
        self::assertSame(['signal dropped', 'inner ended', 'outer still runs'], $ran);
    }

    /**
     * The loop of a suspended fiber ends before the one started after it, which a throw still ends.
     * All of it inside a callback of a third loop: GLib puts back the source it was dispatching
     * before, here one that is gone, and is only right again when that callback returns.
     */
    public function testAFibersLoopMayEndBeforeALaterOne(): void
    {
        $around = new GMainLoop();
        $result = null;
        GLib::idle_add(static function () use ($around, &$result): void {
            $result = self::endAFibersLoopFirst();
            $around->quit();
        });
        $around->run();
        self::assertSame(['from the later loop', true], $result);
    }

    /** @return array{string, bool} what ended the later loop, and whether the fiber had ended */
    private static function endAFibersLoopFirst(): array
    {
        $first = new GMainLoop();
        $later = new GMainLoop();
        $fiber = new \Fiber(static function () use ($first): void {
            GLib::idle_add(static function (): void {
                \Fiber::suspend();
            });
            $first->run();
        });
        $fiber->start();
        GLib::idle_add(static function () use ($fiber, $first, $later): void {
            $first->quit();
            $fiber->resume();
            GLib::idle_add(static fn() => throw new \RuntimeException('from the later loop'));
            GLib::timeout_add(5000, static function () use ($later): bool {
                $later->quit();
                return false;
            });
        });
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $later->run();
            return ['its own quit()', $fiber->isTerminated()];
        } catch (\RuntimeException $e) {
            return [$e->getMessage(), $fiber->isTerminated()];
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }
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
