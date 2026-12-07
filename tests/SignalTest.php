<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplicationFlags;
use Gtk4\GObject;
use Gtk4\GtkApplication;
use Gtk4\GtkButton;
use Gtk4\GtkDirectionType;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkPaned;
use Gtk4\GtkPopover;
use Gtk4\GtkText;
use Gtk4\GtkTextView;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;
use PHPUnit\Framework\Attributes\TestWith;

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

    /**
     * GTK emits these itself while it changes the state their class handlers assert: emitting
     * one by hand aborted the process (map on an unrealized widget, unrealize on a mapped one) or
     * crashed it (unrealize on a window, show on a popover, window-added or startup on an
     * application that was never started).
     */
    #[TestWith(['realize', 'bare', 'GtkWidget::realize is run by GTK (realize())'])]
    #[TestWith(['unrealize', 'window', 'GtkWidget::unrealize is run by GTK'])]
    #[TestWith(['unrealize', 'mapped', 'GtkWidget::unrealize is run by GTK'])]
    #[TestWith(['map', 'bare', 'GtkWidget::map is run by GTK'])]
    #[TestWith(['map', 'window', 'GtkWidget::map is run by GTK'])]
    #[TestWith(['unmap', 'mapped', 'GtkWidget::unmap is run by GTK'])]
    #[TestWith(['show', 'popover', 'GtkWidget::show is run by GTK (set_visible())'])]
    #[TestWith(['hide', 'mapped', 'GtkWidget::hide is run by GTK'])]
    #[TestWith(['window-added', 'application', 'GtkApplication::window-added is run by GTK (add_window())'])]
    #[TestWith(['window-removed', 'application', 'GtkApplication::window-removed is run by GTK'])]
    #[TestWith(['startup', 'application', 'GApplication::startup is run by GTK (register(), run())'])]
    #[TestWith(['shutdown', 'application', 'GApplication::shutdown is run by GTK'])]
    public function testASignalGtkRunsItselfIsNotEmittedByHand(string $signal, string $target, string $message): void
    {
        $object = match ($target) {
            'bare' => new GtkLabel('x'),
            'window' => $this->window(),
            'popover' => new GtkPopover(),
            'application' => new GtkApplication(null, GApplicationFlags::NON_UNIQUE),
            default => $this->shownChild(new GtkButton()),
        };
        $args = str_starts_with($signal, 'window-') ? [new GtkWindow()] : [];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("emit(): $message");
        $object->emit($signal, ...$args);
    }

    /**
     * Keybinding signals whose class handlers need the widget realized: on one that is not they
     * aborted (GtkPaned, also in a window that was never shown) or crashed (the emoji chooser of
     * GtkText and GtkTextView).
     */
    #[TestWith(['paned'])]
    #[TestWith(['text'])]
    #[TestWith(['textview'])]
    public function testAKeybindingSignalNeedsTheWidgetRealized(string $kind): void
    {
        [$widget, $signal, $args] = match ($kind) {
            'paned' => [new GtkPaned(GtkOrientation::Horizontal), 'cycle-handle-focus', [true]],
            'text' => [new GtkText(), 'insert-emoji', []],
            default => [new GtkTextView(), 'insert-emoji', []],
        };
        if ($widget instanceof GtkPaned) {
            $widget->set_start_child(new GtkLabel('a'));
            $widget->set_end_child(new GtkLabel('b'));
        }
        $unshown = $this->window();
        $unshown->set_child($widget);   // a root, but nothing realized
        try {
            $widget->emit($signal, ...$args);
            self::fail("$signal was emitted on an unrealized widget");
        } catch (\LogicException $e) {
            self::assertStringContainsString("::$signal needs the widget realized", $e->getMessage());
        }
        $unshown->set_child(null);

        $this->shownChild($widget);
        $widget->emit($signal, ...$args);   // in a window: GTK runs it
        $this->addToAssertionCount(1);
    }

    /**
     * move-focus forwards to the widget's window and GtkPopover's activate-default reads the
     * window's focus widget: on a widget in no window - for activate-default also in one where
     * nothing has focus - GTK went on with NULL (CRITICALs).
     */
    #[TestWith(['move-focus'])]
    #[TestWith(['activate-default'])]
    public function testASignalThatReadsTheWindowNeedsOne(string $signal): void
    {
        $widget = $signal === 'move-focus' ? new GtkButton() : new GtkPopover();
        $args = $signal === 'move-focus' ? [GtkDirectionType::TabForward] : [];
        try {
            $widget->emit($signal, ...$args);
            self::fail("$signal was emitted on a widget in no window");
        } catch (\LogicException $e) {
            self::assertStringContainsString("::$signal needs the widget in a window", $e->getMessage());
        }

        $window = $this->window();
        if ($widget instanceof GtkPopover) {
            $button = new GtkButton();
            $window->set_child($button);
            $widget->set_parent($button);
            try {
                $widget->emit($signal);
                self::fail("$signal was emitted in a window where nothing has focus");
            } catch (\LogicException $e) {
                self::assertStringContainsString('in a window that has a focused widget', $e->getMessage());
            }
            $window->set_focus($button);
        } else {
            $window->set_child($widget);
        }
        $widget->emit($signal, ...$args);   // in a window: GTK runs it, and says nothing
        if ($widget instanceof GtkPopover) {
            $widget->unparent();   // a button finalized with a popover still parented warns
        }
        $this->addToAssertionCount(1);
    }

    private function shownChild(GtkWidget $child): GtkWidget
    {
        $window = $this->window();
        $window->set_child($child);
        $window->present();
        return $child;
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
