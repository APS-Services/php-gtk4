<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplicationFlags;
use Gtk4\GObject;
use Gtk4\GtkApplication;
use Gtk4\GtkButton;
use Gtk4\GtkDirectionType;
use Gtk4\GtkEventSequenceState;
use Gtk4\GtkFlowBox;
use Gtk4\GtkGestureLongPress;
use Gtk4\GtkLabel;
use Gtk4\GtkNotebook;
use Gtk4\GtkOrientation;
use Gtk4\GtkPaned;
use Gtk4\GtkPopover;
use Gtk4\GtkSnapshot;
use Gtk4\GtkText;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextChildAnchor;
use Gtk4\GtkTextMark;
use Gtk4\GtkTextTag;
use Gtk4\GtkTextView;
use Gtk4\GtkWidget;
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

    /**
     * The connection resolves its callable once and borrows what the call cache points at from the
     * callable it keeps (core/gsignal php_closure_new(); docs/DESIGN.md, "Three places lean on the
     * engine"): the object is alive for every emission and released with the disconnect. A cache
     * that took a reference of its own - an engine whose call cache must be held - keeps it after.
     */
    public function testTheCallCacheHoldsTheHandlersObjectOnlyThroughTheCallable(): void
    {
        $target = new class {
            public int $calls = 0;

            public function hit(): void
            {
                $this->calls++;
            }
        };
        $weak = \WeakReference::create($target);
        $label = new GtkLabel('x');
        $id = $label->connect('notify::label', [$target, 'hit']);
        unset($target);

        $label->set_label('y');
        $label->set_label('z');
        self::assertSame(2, $weak->get()?->calls, 'the cached call reached the object twice');
        $label->handler_disconnect($id);
        self::assertNull($weak->get(), 'the disconnect released the last reference');
    }

    /**
     * A handler that only `__call` answers is resolved to a trampoline at every emission. The one
     * connect() resolved up front was never called and was never freed either: 256 bytes per
     * connection, for as long as the request ran.
     */
    public function testAMagicMethodHandlerLeavesNoTrampolineBehind(): void
    {
        $target = new class {
            public int $calls = 0;

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): mixed
            {
                $this->calls++;

                return null;
            }
        };
        /** @var callable(): mixed $handler only __call answers it */
        $handler = [$target, 'magic'];
        $label = new GtkLabel('x');
        $churn = static function (int $times) use ($label, $handler): int {
            $before = memory_get_usage();
            for ($i = 0; $i < $times; $i++) {
                $label->handler_disconnect($label->connect('notify::label', $handler));
            }

            return memory_get_usage() - $before;
        };
        $churn(10);  // whatever the first connections allocate for good

        self::assertLessThan(200 * 64, $churn(200), 'connections that are gone left memory behind');
        $label->connect('notify::label', $handler);
        $label->set_label('y');
        self::assertSame(1, $target->calls, 'the magic method still answers the emission');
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
        $args = str_starts_with($signal, 'window-') ? [$this->window()] : [];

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

    /**
     * Arguments GTK's class handlers trust their emitter with: a text iterator of another buffer
     * (delete-range edited that buffer through this one: SIGSEGV), a widget that is no page of
     * the notebook (switch-page: SIGSEGV), a movement step GtkFlowBox does not handle
     * (move-cursor: "code should not be reached", an abort).
     */
    public function testAnArgumentGtkTrustsIsCheckedBeforeItArrives(): void
    {
        $buffer = new GtkTextBuffer();
        $buffer->set_text('hello');
        $foreign = new GtkTextBuffer();
        $notebook = new GtkNotebook();
        $page = new GtkLabel('page');
        $notebook->append_page($page, null);
        $box = new GtkFlowBox();
        $tag = new GtkTextTag('t');
        $buffer->get_tag_table()->add($tag);

        $refusals = [
            [fn() => $buffer->emit('delete-range', $foreign->get_start_iter(), $buffer->get_end_iter()),
                'Argument #2 must be an iterator of this GtkTextBuffer'],
            [fn() => $buffer->emit('delete-range', $buffer->get_start_iter(), $foreign->get_end_iter()),
                'Argument #3 must be an iterator of this GtkTextBuffer'],
            [fn() => $notebook->emit('switch-page', new GtkLabel('stranger'), 0),
                'Argument #2 must be a page of this GtkNotebook'],
            [fn() => $box->emit('move-cursor', 0, 1, false, false),
                'Argument #2 must be a step GtkFlowBox handles'],
            [fn() => $buffer->emit('apply-tag', $tag, $buffer->get_start_iter(), $foreign->get_end_iter()),
                'Argument #4 must be an iterator of this GtkTextBuffer'],
        ];
        $edited = new GtkTextBuffer();
        $edited->set_text('before');
        $stale = $edited->get_start_iter();
        $edited->set_text('after');   // every iterator made before is stale now
        $refusals[] = [fn() => $edited->emit('insert-text', $stale, 'x', 1),
            "Argument #2 must be an iterator made since the buffer's text last changed"];
        foreach ($refusals as [$emit, $message]) {
            try {
                $emit();
                self::fail("accepted: $message");
            } catch (\ValueError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $buffer->emit('delete-range', $buffer->get_start_iter(), $buffer->get_iter_at_offset(2));
        self::assertSame('llo', $buffer->get_text($buffer->get_start_iter(), $buffer->get_end_iter(), false));
        $notebook->emit('switch-page', $page, 0);
        foreach (range(0, 9) as $step) {   // GtkMovementStep: 1, 3, 7 and 8 are the ones it handles
            try {
                $box->emit('move-cursor', $step, 1, false, false);
                self::assertContains($step, [1, 3, 7, 8], "step $step reached GTK");
            } catch (\ValueError) {
                self::assertNotContains($step, [1, 3, 7, 8], "step $step was refused");
            }
        }
    }

    /**
     * Every iterator argument of every GtkTextBuffer signal, as GTK lists them, refuses another
     * buffer's iterator and a stale one: a dropped guard, or a signal a newer GTK adds, fails here
     * instead of reaching a handler that edits through it.
     */
    public function testEveryIteratorOfATextBufferSignalMustBeACurrentOneOfThisBuffer(): void
    {
        $buffer = new GtkTextBuffer();
        $buffer->set_text('hello');
        $tag = new GtkTextTag('t');
        $buffer->get_tag_table()->add($tag);
        $foreign = new GtkTextBuffer();
        $checked = 0;
        foreach ($buffer->list_signals() as $signal => $info) {
            foreach ($info['params'] as $i => $gtype) {
                if ($gtype !== 'GtkTextIter') {
                    continue;
                }
                $stale = $buffer->get_start_iter();
                $buffer->set_text('hello');   // every iterator made before is stale now
                $cases = [
                    [$foreign->get_start_iter(), 'must be an iterator of this GtkTextBuffer'],
                    [$stale, "must be an iterator made since the buffer's text last changed"],
                ];
                foreach ($cases as [$bad, $message]) {
                    $args = array_map(fn(string $t): mixed => match ($t) {
                        'GtkTextIter' => $buffer->get_start_iter(),
                        'gchararray' => 'x',
                        'gint' => 1,
                        'GtkTextTag' => $tag,
                        'GtkTextMark' => new GtkTextMark(null, false),
                        'GtkTextChildAnchor' => new GtkTextChildAnchor(),
                        'GdkPaintable' => new GtkSnapshot()->to_paintable(null),
                        default => self::fail("$signal takes a $t this test cannot build"),
                    }, $info['params']);
                    $args[$i] = $bad;
                    try {
                        $buffer->emit($signal, ...$args);
                        self::fail("$signal accepted argument #" . ($i + 2) . ": $message");
                    } catch (\ValueError $e) {
                        self::assertStringContainsString('Argument #' . ($i + 2) . " $message", $e->getMessage());
                    }
                }
                $checked++;
            }
        }
        // GTK keeps its signals: 4.14 has ten iterators on them, a later GTK may add one (checked above too)
        self::assertGreaterThanOrEqual(10, $checked, 'list_signals() no longer names the GtkTextIter parameters');
    }

    /**
     * GTK emits a gesture's sequence signals only for a sequence it tracks, and its handlers rely
     * on that: GtkGestureLongPress::update read the point of an untracked one uninitialised and
     * measured the drag threshold with it. No sequence is tracked without real input.
     */
    #[TestWith(['begin'])]
    #[TestWith(['update'])]
    #[TestWith(['end'])]
    #[TestWith(['cancel'])]
    #[TestWith(['sequence-state-changed'])]
    public function testAGestureSignalNeedsASequenceTheGestureTracks(string $signal): void
    {
        $gesture = new GtkGestureLongPress();
        $button = new GtkButton();
        $button->add_controller($gesture);   // a widget is not enough

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 must be a sequence this GtkGestureLongPress tracks');
        $state = $signal === 'sequence-state-changed' ? [GtkEventSequenceState::Claimed] : [];
        $gesture->emit($signal, null, ...$state);
    }

    private function shownChild(GtkWidget $child): GtkWidget
    {
        $window = $this->window();
        $window->set_child($child);
        $window->present();
        return $child;
    }

    /**
     * An int for an enum argument has to be a value the type declares, as for a property write:
     * emit() narrowed it to gint unchecked, so 99 reached the handlers as it was and 2**32 + 1
     * as 1 (GtkTextDirection::Ltr).
     */
    #[TestWith([99])]
    #[TestWith([4294967297])]
    public function testAnEnumArgumentIsAValueTheTypeDeclares(int $value): void
    {
        $label = new GtkLabel('x');
        $seen = [];
        $label->connect('direction-changed', function (GtkWidget $w, mixed $previous) use (&$seen): void {
            $seen[] = $previous;
        });

        try {
            $label->emit('direction-changed', $value);
            self::fail('emit() took ' . $value . ' for a GtkTextDirection');
        } catch (\ValueError $e) {
            self::assertStringContainsString("GtkTextDirection: invalid value $value", $e->getMessage());
        }
        self::assertSame([], $seen, 'no handler ran');

        $label->emit('direction-changed', 2);   // GTK_TEXT_DIR_RTL
        self::assertSame([\Gtk4\GtkTextDirection::Rtl], $seen);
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
