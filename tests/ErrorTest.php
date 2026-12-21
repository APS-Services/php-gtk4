<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GLib;
use Gtk4\GListStore;
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkEntry;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use PhpGtk4\Tests\Subclass\ThrowingDestructObject;

/** src/core/error: the C++/PHP exception boundary. */
final class ErrorTest extends GtkTestCase
{
    /**
     * It exercises the no-handler fallback itself - the reported warning *is* the assertion.
     */
    protected function toleratesGtkCriticals(): bool
    {
        return true;
    }

    public function testHandlerReceivesTheThrowableObject(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \DomainException('typed', 7);
        });
        $got = null;
        Gtk::set_exception_handler(function (\Throwable $e, string $origin) use (&$got): void {
            $got = $e;
        });
        $w->set_title('x');
        self::assertInstanceOf(\DomainException::class, $got);
        self::assertSame(7, $got->getCode());
        self::assertSame(__FILE__, $got->getFile(), 'file/line/trace survive the boundary');
    }

    public function testExceptionInHandlerIsRoutedToExceptionHandler(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \RuntimeException('boom', 42);
        });
        $got = $this->captureHandlerException(fn() => $w->set_title('x'));
        self::assertSame(['boom', 'notify::title', 42], $got);
    }

    public function testErrorNotJustExceptionIsCaught(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \Error('undefined_function_xyz');  // \Error, not \Exception
        });
        $got = $this->captureHandlerException(fn() => $w->set_title('x'));
        self::assertNotNull($got);
        self::assertStringContainsString('undefined_function_xyz', $got[0]);
        self::assertSame('notify::title', $got[1]);
    }

    public function testTypeErrorFromWrongHandlerSignatureIsCaught(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (int $mustBeInt): void {
            // never reached: 'title' is a string
        });
        $got = $this->captureHandlerException(fn() => $w->set_title('x'));
        self::assertNotNull($got);
        self::assertStringContainsString('must be of type int', $got[0]);
    }

    public function testExceptionDoesNotPropagateToEmitter(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \RuntimeException('boom');
        });
        // No handler installed: falls back to an E_WARNING. Must not throw here.
        $w->set_title('x');
        self::assertSame('x', $w->get_title(), 'emitter continues after the failing handler');
    }

    public function testEmissionContinuesAfterFailingHandler(): void
    {
        $w = $this->window();
        $second = false;
        $w->connect('notify::title', function (): void {
            throw new \RuntimeException('first fails');
        });
        $w->connect('notify::title', function () use (&$second): void {
            $second = true;
        });
        $this->captureHandlerException(fn() => $w->set_title('x'));
        self::assertTrue($second, 'a failing handler must not stop emission');
    }

    public function testFailingReturnValueHandlerDoesNotVeto(): void
    {
        $w = $this->window();
        $w->present();
        $w->connect('close-request', function (): bool {
            throw new \RuntimeException('x');
        });
        $this->captureHandlerException(fn() => $w->close());
        self::assertFalse($w->get_property('visible'), 'failed handler must not block default behaviour');
    }

    public function testNullRemovesHandler(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \RuntimeException('boom');
        });
        $calls = 0;
        Gtk::set_exception_handler(function () use (&$calls): void {
            $calls++;
        });
        $w->set_title('a');
        Gtk::set_exception_handler(null);
        $w->set_title('b');  // now goes to the warning fallback instead
        self::assertSame(1, $calls);
    }

    public function testNonCallableExceptionHandlerIsRejected(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageMatches('/must be a valid callback or null/');
        self::opaque([Gtk::class, 'set_exception_handler'])('not_a_function_at_all');
    }

    public function testThrowingExceptionHandlerFallsBackWithoutCrashing(): void
    {
        $w = $this->window();
        $w->connect('notify::title', function (): void {
            throw new \RuntimeException('inner');
        });
        Gtk::set_exception_handler(function (): void {
            throw new \LogicException('handler itself is broken');
        });
        $w->set_title('x');  // reported twice; process must survive
        self::assertSame('x', $w->get_title());
    }

    /**
     * A handle freed while a Throwable unwinds the frame of a main loop callback (a local of the
     * function that threw) raised nothing itself: the Throwable stays the frame's and its catch
     * runs. Its release took it to the exception boundary as a __destruct's, and the catch never ran.
     */
    public function testAHandleFreedWhileACallbackUnwindsLeavesItsThrowable(): void
    {
        $caught = null;
        GLib::idle_add(function () use (&$caught): bool {
            try {
                (function (): void {
                    $entry = new GtkEntry();
                    throw new \RuntimeException("the frame's own, past {$entry->get_text()}");
                })();
            } catch (\RuntimeException $e) {
                $caught = $e->getMessage();
            }
            return false;
        });
        while ($caught === null && GLib::main_context_iteration(false)) {
            // until the callback ran
        }
        self::assertSame("the frame's own, past ", $caught);
    }

    /**
     * A handle whose own __destruct throws, freed by a callback's deferred release inside a dispatch
     * (the closure of an idle that already ended, released after the next callback ran): its Throwable
     * goes to the boundary as the __destruct's. It counted as already in flight, stayed pending inside
     * GLib and surfaced later from wherever PHP next returned - or, in Rethrow mode, kept the loop
     * from ever quitting.
     */
    public function testAHandlesOwnDestructorThrowingInADeferredReleaseIsReported(): void
    {
        $handle = new ThrowingDestructObject();
        // the closure holds the handle's last reference; false (a GObject has signals) ends the idle
        GLib::idle_add(static fn(): bool => $handle->list_signals() === []);
        unset($handle);
        $ran = false;
        GLib::idle_add(static function () use (&$ran): bool {
            $ran = true;
            return false;
        });
        $escaped = null;
        $captured = $this->captureHandlerException(static function () use (&$ran, &$escaped): void {
            try {
                while (!$ran && GLib::main_context_iteration(false)) {
                    // until the second idle ran
                }
            } catch (\RuntimeException $e) {
                $escaped = $e->getMessage();
            }
        });
        self::assertNull($escaped);
        self::assertSame(['from __destruct', '__destruct', 0], $captured);
    }

    /**
     * A widget that went with a handle GTK let go of is released by the main loop. A __destruct() its
     * signal handler held, and that throws there, stayed pending: no callback ran any more.
     */
    public function testAThrowingDestructOfASparedWidgetGoesToTheBoundary(): void
    {
        $told = [];
        Gtk::set_exception_handler(static function (\Throwable $e, string $origin) use (&$told): void {
            $told[] = "$origin: {$e->getMessage()}";
        });
        try {
            $tree = new GtkBox(GtkOrientation::Vertical, 0);
            $tree->append($holder = new class (GtkOrientation::Vertical, 0) extends GtkBox {
                public ?GtkLabel $label = null;
            });
            $holder->label = new GtkLabel('spared');
            $throws = new class {
                public function __destruct()
                {
                    throw new \RuntimeException('from __destruct');
                }
            };
            $holder->label->connect('notify::label', static fn(): object => $throws);
            unset($throws, $holder, $tree);
            self::assertSame([], $told);
            GLib::idle_add(static function () use (&$told): void {
                $told[] = 'the next callback';
            });
            self::pumpUntil(static function () use (&$told): bool {
                return count($told) > 1;
            });
        } finally {
            Gtk::set_exception_handler(null);
        }
        self::assertSame(['__destruct: from __destruct', 'the next callback'], $told);
    }

    /** Two releases that overlap in fibers: a widget let go of afterwards goes at once again. */
    public function testReleasesThatOverlapInFibersEnd(): void
    {
        $release = static fn(): \Fiber => new \Fiber(static function (): void {
            $store = new GListStore(GtkLabel::class);
            $store->append(new class ('x') extends GtkLabel {
                public function __destruct()
                {
                    \Fiber::suspend();
                }
            });
            $store->remove_all();
        });
        [$first, $second] = [$release(), $release()];
        $first->start();
        $second->start();
        $first->resume();
        $second->resume();
        self::assertTrue($first->isTerminated() && $second->isTerminated());
        $gone = false;
        $label = new GtkLabel('y');
        $label->connect('destroy', static function () use (&$gone): void {
            $gone = true;
        });
        unset($label);
        self::assertTrue($gone);
    }

    /**
     * A handle whose __destruct throws, freed by PHP code inside a loop callback (an unset(), a local
     * of a frame that unwinds): the Throwable propagates to that code's catch like any destructor's,
     * chained onto the one in flight. The boundary took it away from the running frame.
     */
    public function testAHandlesOwnDestructorThrowingInPhpCodeReachesItsCatch(): void
    {
        $caught = [];
        GLib::idle_add(static function () use (&$caught): bool {
            try {
                $handle = new ThrowingDestructObject();
                unset($handle);
            } catch (\RuntimeException $e) {
                $caught[] = $e->getMessage();
            }
            try {
                (static function (): void {
                    $handle = new ThrowingDestructObject();
                    throw new \LogicException("the frame's own", \count($handle->list_signals()));
                })();
            } catch (\RuntimeException $e) {
                $caught[] = $e->getMessage() . ' <- ' . $e->getPrevious()?->getMessage();
            }
            return false;
        });
        $captured = $this->captureHandlerException(static function () use (&$caught): void {
            while ($caught === [] && GLib::main_context_iteration(false)) {
                // until the callback ran
            }
        });
        self::assertNull($captured);
        self::assertSame(['from __destruct', "from __destruct <- the frame's own"], $caught);
    }
}
