<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GObject;
use Gtk4\GtkLabel;

/** src/core/gsignal: connect(), marshalling of signal args, return values. */
final class SignalTest extends GtkTestCase
{
    public function testHandlerReceivesObjectAndSignalArgs(): void
    {
        $w = $this->window();
        $args = [];
        $context = 'captured with use()';
        $w->connect('notify::title', function (...$a) use (&$args, $context): void {
            $args = [...$a, $context];
        });
        $w->set_title('x');

        self::assertCount(3, $args);
        self::assertSame($w, $args[0]);
        self::assertInstanceOf(\Gtk4\GParamSpec::class, $args[1]);
        self::assertSame('title', $args[1]->get_name());
        self::assertSame('captured with use()', $args[2]);
    }

    /**
     * A method callable whose object is a reference ([&$target, 'method']): the connection keeps the
     * object itself, so reassigning the variable neither frees it nor changes what the handler is.
     */
    public function testAMethodCallableWhoseObjectIsAReferenceKeepsTheObject(): void
    {
        $target = new class {
            public int $calls = 0;

            public function hit(): void
            {
                $this->calls++;
            }
        };
        $weak = \WeakReference::create($target);
        $handler = [&$target, 'hit'];
        $label = new GtkLabel('x');
        $label->connect('notify::label', $handler);
        $target = null;
        unset($handler);

        $alive = $weak->get();
        self::assertNotNull($alive, 'the connection keeps the handler\'s object alive');
        $label->set_label('y');
        self::assertSame(1, $alive->calls);
    }

    public function testExtraArgumentsAreRejected(): void
    {
        // php-gtk3 style user data is gone: closures capture context with use().
        $this->expectException(\ArgumentCountError::class);
        self::opaque([$this->window(), 'connect'])('notify::title', fn() => null, 'userdata');
    }

    public function testConnectReturnsUsableHandlerId(): void
    {
        $w = $this->window();
        $calls = 0;
        $id = $w->connect('notify::title', function () use (&$calls): void {
            $calls++;
        });
        self::assertGreaterThan(0, $id);

        $w->set_title('a');
        $w->handler_disconnect($id);
        $w->set_title('b');
        self::assertSame(1, $calls);

        $w->handler_disconnect($id);  // second disconnect is a no-op, not a GLib critical
    }

    public function testConnectAfterRunsAfterNormalHandlers(): void
    {
        $w = $this->window();
        $order = [];
        $w->connect_after('notify::title', function () use (&$order): void {
            $order[] = 'after';
        });
        $w->connect('notify::title', function () use (&$order): void {
            $order[] = 'normal';
        });
        $w->set_title('x');
        self::assertSame(['normal', 'after'], $order);
    }

    public function testDetailedSignalOnlyFiresForItsDetail(): void
    {
        $w = $this->window();
        $n = 0;
        $w->connect('notify::title', function () use (&$n): void {
            $n++;
        });
        $w->set_property('resizable', false);
        $w->set_title('x');
        self::assertSame(1, $n);
    }

    public function testUndetailedNotifyFiresForEveryProperty(): void
    {
        $w = $this->window();
        $props = [];
        $w->connect('notify', function (GObject $o, \Gtk4\GParamSpec $pspec) use (&$props): void {
            $props[] = $pspec->get_name();
        });
        $w->set_property('resizable', false);
        $w->set_title('x');
        self::assertSame(['resizable', 'title'], $props);
    }

    public function testBooleanReturnValueStopsDefaultHandler(): void
    {
        $w = $this->window();
        $w->present();
        $w->connect('close-request', fn() => true);  // "handled": veto the close
        $w->close();
        self::assertTrue($w->get_property('visible'), 'returning true from close-request must veto');
    }

    public function testFalseReturnValueLetsDefaultHandlerRun(): void
    {
        $w = $this->window();
        $w->present();
        $w->connect('close-request', fn() => false);
        $w->close();
        self::assertFalse($w->get_property('visible'));
    }

    public function testEmitDeliversArgumentsAndReturnValue(): void
    {
        $w = $this->window();
        $w->present();
        $w->connect('close-request', fn() => true);
        self::assertTrue($w->emit('close-request'), 'handler return value comes back');
        self::assertTrue($w->get_property('visible'), 'the veto really applied');
    }

    public function testEmitRejectsWrongArgumentCount(): void
    {
        $this->expectException(\ArgumentCountError::class);
        $this->window()->emit('close-request', 'extra');
    }

    public function testEmitUnknownSignalThrows(): void
    {
        $this->expectException(\ValueError::class);
        $this->window()->emit('no-such-signal');
    }

    public function testUnknownSignalThrows(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage("unknown signal 'no-such-signal' on GtkWindow");
        $this->window()->connect('no-such-signal', fn() => null);
    }

    public function testNonCallableHandlerThrows(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageMatches('/must be a valid callback|must be of type callable/');
        self::opaque([$this->window(), 'connect'])('notify::title', 'definitely_not_a_function');
    }

    public function testMissingArgumentsAreRejected(): void
    {
        // PHP 8 semantics for internal functions: ArgumentCountError, not a warning.
        $this->expectException(\ArgumentCountError::class);
        self::opaque([$this->window(), 'connect'])('notify::title');
    }

    public function testHandlerOnDestroyedWindowStillWorksWhileHandleLives(): void
    {
        $w = $this->window();
        $w->destroy();
        $n = 0;
        $w->connect('notify::title', function () use (&$n): void {
            $n++;
        });
        $w->set_title('x');
        self::assertSame(1, $n);
    }

    public function testManyHandlersAndDisconnectsDoNotLeakOrCrash(): void
    {
        $w = $this->window();
        $ids = [];
        for ($i = 0; $i < 500; $i++) {
            $pad = str_repeat('x', 100);
            $ids[] = $w->connect('notify::title', fn() => $pad);
        }
        foreach ($ids as $id) {
            $w->handler_disconnect($id);
        }
        $w->set_title('x');
        self::assertSame('x', $w->get_title());
    }
    /** list_signals(): the class', the ancestors' and the interfaces' signals, with their shape. */
    public function testListSignalsDescribesEverySignal(): void
    {
        $button = new \Gtk4\GtkButton();

        $signals = $button->list_signals();

        self::assertSame(
            ['params' => [], 'return' => null, 'action' => true, 'detailed' => false],
            $signals['clicked'],
        );
        self::assertSame(['GParam'], $signals['notify']['params']);   // GObject's, via the chain
        self::assertTrue($signals['notify']['detailed']);
        self::assertSame('gboolean', $signals['query-tooltip']['return']);
        self::assertSame(['gint', 'gint', 'gboolean', 'GtkTooltip'], $signals['query-tooltip']['params']);
    }

    /**
     * A handler without a return statement is the common case; its null must not reach the
     * return value's conversion, which refused it from a strict caller and, from a weak one,
     * handed it to Zend's weak parser (a deprecation naming parameter #0 of the running function).
     */
    public function testAHandlerThatReturnsNothingAnswersTheSignalsDefault(): void
    {
        $w = $this->window();
        $w->connect('close-request', static function (): void {
            // no return statement
        });
        $reports = [];
        set_error_handler(static function (int $no, string $message) use (&$reports): bool {
            $reports[] = $message;
            return true;
        });
        try {
            $strict = $w->emit('close-request');
            $weak = $this->weakly("return \$w->emit('close-request');", ['w' => $w]);
        } finally {
            restore_error_handler();
        }
        self::assertFalse($strict);
        self::assertFalse($weak);
        self::assertSame([], $reports);
    }

    /** A handler that returns by reference hands back a reference: its null is still no answer. */
    public function testAByReferenceHandlerThatReturnsNullAnswersTheSignalsDefault(): void
    {
        $w = $this->window();
        $w->connect('close-request', static function &(): ?bool {
            $answer = null;
            return $answer;
        });
        $reports = [];
        set_error_handler(static function (int $no, string $message) use (&$reports): bool {
            $reports[] = $message;
            return true;
        });
        try {
            $answered = $w->emit('close-request');
        } finally {
            restore_error_handler();
        }
        self::assertFalse($answered);
        self::assertSame([], $reports);
    }
}
