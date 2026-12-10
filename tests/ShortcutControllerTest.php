<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplicationFlags;
use Gtk4\GdkModifierType;
use Gtk4\GLib;
use Gtk4\GSimpleAction;
use Gtk4\GtkApplication;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkFlowBox;
use Gtk4\GtkKeyvalTrigger;
use Gtk4\GtkNamedAction;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutAction;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutScope;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkTextView;
use Gtk4\GtkWidget;
use Gtk4\GVariant;
use PhpGtk4\Tests\Subclass\ActionThroughGObject;
use PhpGtk4\Tests\Subclass\CallbackActionThroughGObject;
use PhpGtk4\Tests\Subclass\NamedActionThroughGObject;
use PhpGtk4\Tests\Subclass\PhpActionGroup;
use PhpGtk4\Tests\Subclass\PickAction;
use PhpGtk4\Tests\Subclass\TriggerThroughGObject;

/**
 * Keyboard shortcuts scoped to a widget (issue #56): a GtkShortcutController holds GtkShortcuts,
 * each a trigger and an action. The action runs from activate() without input; the controller
 * sees a real key press through {@see XInput} (skipped without ext-ffi/libXtst or off X11).
 */
final class ShortcutControllerTest extends GtkTestCase
{
    private const int KEY_A = 0x61;  // GDK_KEY_a
    private const int KEY_B = 0x62;  // GDK_KEY_b

    private static int $apps = 0;

    /** A registered application holding `$action`: the group a named action looks the name up in. */
    private function group(GSimpleAction $action): GtkApplication
    {
        $id = sprintf('org.phpgtk4.shortcut.p%d.n%d', getmypid(), self::$apps++);
        $app = new GtkApplication($id, GApplicationFlags::NON_UNIQUE);
        $app->register(null);
        $app->add_action($action);

        return $app;
    }

    /** Iterate the main context for $seconds or until $until() says so. */
    private static function pump(float $seconds, callable $until): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline && !$until()) {
            GLib::main_context_iteration(false);
            usleep(2000);
        }
    }

    public function testACallbackActionGetsTheWidgetAndTheArgumentsAndAnswersHandled(): void
    {
        $calls = [];
        $answer = true;
        $action = new GtkCallbackAction(function (GtkWidget $w, mixed $args) use (&$calls, &$answer): bool {
            $calls[] = [$w, $args];
            return $answer;
        });
        $button = new GtkButton();

        self::assertTrue($action->activate(0, $button, ['x' => 1]));
        $answer = false;
        self::assertFalse($action->activate(0, $button));
        self::assertCount(2, $calls);
        self::assertSame($button, $calls[0][0]);
        self::assertSame(['x' => 1], $calls[0][1]);
        self::assertNull($calls[1][1], 'no arguments arrive as null');
    }

    public function testACallbackActionNeedsACallable(): void
    {
        // GTK calls a callback action's function unchecked: there is no action without one.
        $this->expectException(\ArgumentCountError::class);
        /** @phpstan-ignore arguments.count (the callable is required) */
        new GtkCallbackAction();
    }

    public function testACallbackActionRefusesNull(): void
    {
        $this->expectException(\TypeError::class);
        /** @phpstan-ignore argument.type (null is not a callable) */
        new GtkCallbackAction(null);
    }

    public function testACallableThatReturnsNothingLeavesTheKeyUnhandled(): void
    {
        $action = new GtkCallbackAction(static function (): void {
            // handles the key, but forgets to say so
        });
        self::assertFalse($action->activate(0, new GtkButton()), 'a forgotten `return true` lets the key through');
    }

    public function testATriggerComesFromASubclassOrParseString(): void
    {
        // A PHP subtype of the abstract base has NULL class-struct slots: to_string() segfaulted.
        $this->expectException(\Error::class);
        /** @phpstan-ignore new.privateConstructor (gen/skip.txt: abstract with a private class struct) */
        new GtkShortcutTrigger();
    }

    public function testAnActionComesFromASubclassOrParseString(): void
    {
        $this->expectException(\Error::class);
        /** @phpstan-ignore new.privateConstructor (gen/skip.txt: abstract with a private class struct) */
        new GtkShortcutAction();
    }

    /**
     * A subclass that skips the private constructor through GObject's own still got a GType
     * with the base's NULL slots: the shared subtype registration refuses it, a subclass of a
     * concrete trigger or action stays fine (PickAction, testANamedActionSubclassGetsItsName).
     */
    public function testASubclassCannotReachThePrivateBaseThroughGObject(): void
    {
        foreach ([TriggerThroughGObject::class, ActionThroughGObject::class] as $class) {
            try {
                new $class();
                self::fail("$class got a GType");
            } catch (\Error $e) {
                self::assertStringEndsWith('from PHP: its instances come from GTK', $e->getMessage());
            }
        }
    }

    /**
     * The same route past a concrete class' constructor skipped what it sets: a GtkNamedAction
     * without a name aborted in GTK, a GtkCallbackAction without a callback called NULL. A
     * subclass constructs through its nearest native class (PickAction does).
     */
    public function testASubclassCannotSkipItsNativeConstructorThroughGObject(): void
    {
        $natives = [
            NamedActionThroughGObject::class => 'GtkNamedAction',
            CallbackActionThroughGObject::class => 'GtkCallbackAction',
        ];
        foreach ($natives as $class => $native) {
            try {
                new $class();
                self::fail("$class skipped $native::__construct()");
            } catch (\Error $e) {
                self::assertStringContainsString(
                    "must be constructed through Gtk4\\$native::__construct() (parent::__construct()), not "
                        . 'Gtk4\\GObject::__construct()',
                    $e->getMessage(),
                );
            }
        }
        self::assertSame(PickAction::NAME, new PickAction(PickAction::NAME)->get_action_name());
    }

    public function testANamedActionNeedsAName(): void
    {
        // GTK g_assert()s a non-empty name: the process ended.
        $this->expectException(\ValueError::class);
        new GtkNamedAction('');
    }

    public function testANamedActionSubclassGetsItsName(): void
    {
        $action = new PickAction(PickAction::NAME);
        self::assertSame(PickAction::class, $action::class);
        self::assertSame(PickAction::NAME, $action->get_action_name());
    }

    public function testParseStringIsDeclaredNullable(): void
    {
        // PHP never checks an internal method's return type: the declaration is the promise.
        foreach ([GtkShortcutTrigger::class, GtkShortcutAction::class] as $class) {
            self::assertTrue(new \ReflectionMethod($class, 'parse_string')->getReturnType()?->allowsNull());
        }
        self::assertFalse(
            new \ReflectionMethod(GtkButton::class, 'new_with_label')->getReturnType()?->allowsNull(),
            'a factory GIR does not mark nullable stays non-nullable',
        );
    }

    public function testAThrowingCallbackIsReportedAndLeavesTheKeyUnhandled(): void
    {
        $action = new GtkCallbackAction(static function (): bool {
            throw new \RuntimeException('boom');
        });
        $handled = null;
        $captured = $this->captureHandlerException(static function () use ($action, &$handled): void {
            $handled = $action->activate(0, new GtkButton());
        });
        self::assertFalse($handled);
        self::assertNotNull($captured);
        self::assertSame(['boom', 'GtkCallbackAction::__construct'], [$captured[0], $captured[1]]);
    }

    public function testANamedActionActivatesTheActionTheWidgetCanReach(): void
    {
        $received = [];
        $action = new GSimpleAction('pick', 's');
        $action->connect('activate', function (GSimpleAction $a, mixed $parameter) use (&$received): void {
            $received[] = $parameter;
        });
        $button = new GtkButton();
        $button->insert_action_group('x', $this->group($action));

        $named = new GtkNamedAction('x.pick');
        self::assertSame('x.pick', $named->get_action_name());
        self::assertTrue($named->activate(0, $button, 'two'));
        self::assertSame(['two'], $received);
        self::assertFalse(new GtkNamedAction('x.missing')->activate(0, $button, 'two'));
    }

    /**
     * The emoji chooser of an unrealized GtkTextView crashed GTK, whether the `insert-emoji`
     * signal or the `misc.insert-emoji` class action ran it: activate() refuses both, like emit()
     * and activate_action() do, and lets them through once the widget is realized.
     */
    public function testActivateRefusesWhatEmitAndActivateActionRefuse(): void
    {
        $view = new GtkTextView();
        $actions = [
            GtkShortcutAction::parse_string('signal(insert-emoji)'),
            GtkShortcutAction::parse_string('action(misc.insert-emoji)'),
        ];
        foreach ($actions as $action) {
            self::assertNotNull($action);
            try {
                $action->activate(0, $view);
                self::fail($action->to_string() . ' ran on an unrealized text view');
            } catch (\LogicException $e) {
                self::assertStringStartsWith('activate(): GtkTextView', $e->getMessage());
                self::assertStringEndsWith('needs the widget realized (in a shown window)', $e->getMessage());
            }
        }
        try {
            $view->activate_action('misc.insert-emoji');
            self::fail('misc.insert-emoji ran on an unrealized text view');
        } catch (\LogicException $e) {
            self::assertSame(
                "activate_action(): GtkTextView's misc.insert-emoji needs the widget realized (in a shown window)",
                $e->getMessage(),
            );
        }

        $window = $this->window();
        $window->set_child($view);
        $window->present();
        foreach ($actions as $action) {
            self::assertTrue($action?->activate(0, $view));   // realized: GTK opens the chooser
        }
    }

    /** A named action converts its argument like activate_action(): inference would pick `i`. */
    public function testANamedActionConvertsToTheTypeTheActionDeclares(): void
    {
        $received = [];
        $action = new GSimpleAction('pick', 'u');
        $action->connect('activate', function (GSimpleAction $a, mixed $parameter) use (&$received): void {
            $received[] = $parameter;
        });
        $button = new GtkButton();
        $button->insert_action_group('x', $this->group($action));

        self::assertTrue(new GtkNamedAction('x.pick')->activate(0, $button, 3));
        self::assertSame([3], $received);
        // GTK's own dispatch decides the answer: a disabled action is not activated
        $action->set_enabled(false);
        self::assertFalse(new GtkNamedAction('x.pick')->activate(0, $button, 4));
        self::assertSame([3], $received);
        $action->set_enabled(true);

        // A maybe parameter: null is its Nothing, which GTK accepts, not a missing parameter. A
        // group of PHP's own, not a registered application's: GLib aborts when it exports an
        // action whose parameter type holds a maybe (no D-Bus signature can).
        $group = new PhpActionGroup();
        $group->actions = ['maybe' => ['enabled' => true, 'parameter' => 'mi', 'state_type' => null, 'state' => null]];
        $button->insert_action_group('y', $group);
        self::assertTrue(new GtkNamedAction('y.maybe')->activate(0, $button));
        self::assertTrue($button->activate_action('y.maybe'));
        $activations = array_filter($group->calls, fn(string $c) => str_starts_with($c, 'activate_action'));
        self::assertSame(['activate_action(maybe,NULL)', 'activate_action(maybe,NULL)'], array_values($activations));
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage(
            "activate(): Argument #3 (\$args) is required: action 'x.pick' takes a parameter of type u",
        );
        new GtkNamedAction('x.pick')->activate(0, $button);
    }

    /** Only GTK's own class action is refused: a nearer group of the same name runs. */
    public function testANearerGroupNamedLikeTheEmojiActionRuns(): void
    {
        $ran = 0;
        $action = new GSimpleAction('insert-emoji', null);
        $action->connect('activate', function () use (&$ran): void {
            $ran++;
        });
        $view = new GtkTextView();
        $overlay = new GtkButton();
        $view->add_overlay($overlay, 0, 0);
        $overlay->insert_action_group('misc', $this->group($action));

        self::assertTrue($overlay->activate_action('misc.insert-emoji'));
        self::assertTrue(new GtkNamedAction('misc.insert-emoji')->activate(0, $overlay));
        self::assertSame(2, $ran);

        // A `misc` group without the action does not stop GTK: it reaches the text view's own.
        $overlay->insert_action_group('misc', $this->group(new GSimpleAction('other', null)));
        try {
            $overlay->activate_action('misc.insert-emoji');
            self::fail('misc.insert-emoji reached the unrealized text view');
        } catch (\LogicException $e) {
            self::assertStringContainsString("GtkTextView's misc.insert-emoji needs", $e->getMessage());
        }
    }

    /**
     * GtkFlowBox's move-cursor handler aborts on a step it does not handle (step 0 here). emit()
     * refuses one, but a signal action hands GTK's handler PHP's arguments unchecked - from
     * activate() or from the shortcut a key press activates - so it takes none from PHP.
     */
    public function testASignalActionTakesNoArgumentsFromPhp(): void
    {
        $action = GtkShortcutAction::parse_string('signal(move-cursor)');
        self::assertNotNull($action);
        $step = new GVariant('(iibb)', [0, 1, false, false]);
        $refused = function (callable $call, string $caller): void {
            try {
                $call();
                self::fail("$caller gave a signal action arguments");
            } catch (\LogicException $e) {
                self::assertStringStartsWith("$caller: signal(move-cursor) takes no arguments", $e->getMessage());
            }
        };
        $refused(fn() => $action->activate(0, new GtkFlowBox(), $step), 'activate()');

        $shortcut = new GtkShortcut(new GtkKeyvalTrigger(self::KEY_A, 0), $action);
        $refused(fn() => $shortcut->set_arguments($step), 'set_arguments()');
        $refused(function () use ($shortcut, $step): void {
            $shortcut->arguments = $step;
        }, 'Gtk4\GtkShortcut::$arguments');
        self::assertNull($shortcut->get_arguments());

        $withArguments = new GtkShortcut(new GtkKeyvalTrigger(self::KEY_A, 0), new GtkNamedAction('x.a'));
        $withArguments->set_arguments($step);
        $refused(fn() => $withArguments->set_action($action), 'set_action()');
        $refused(function () use ($withArguments, $action): void {
            $withArguments->action = $action;
        }, 'Gtk4\GtkShortcut::$action');
        $refused(fn() => $withArguments->set_property('action', $action), 'Gtk4\GtkShortcut::$action');
        $refused(fn() => $shortcut->set_property('arguments', $step), 'Gtk4\GtkShortcut::$arguments');
        self::assertInstanceOf(GtkNamedAction::class, $withArguments->get_action());
        self::assertNull($shortcut->get_arguments());

        $withArguments->set_arguments(null);   // without arguments the pair is fine
        $withArguments->set_action($action);
        self::assertSame($action, $withArguments->get_action());
    }

    /**
     * GTK parses a string without a key as an accelerator with keyval 0, a trigger no key press
     * matches: it is null like the other strings that name no trigger (issue 105).
     */
    public function testParseStringAnswersNullForAStringWithoutAKey(): void
    {
        self::assertNull(GtkShortcutTrigger::parse_string(''));
        self::assertNull(GtkShortcutTrigger::parse_string('<Control>'));
        self::assertNull(GtkShortcutTrigger::parse_string('<Control><Shift>'));
        self::assertNull(GtkShortcutTrigger::parse_string(' '));
        // 'never' is a trigger that says so, not a key that is missing
        self::assertNotNull(GtkShortcutTrigger::parse_string('never'));
    }

    public function testParseStringAnswersTheConcreteClassOrNull(): void
    {
        $trigger = GtkShortcutTrigger::parse_string('<Control>a');
        self::assertInstanceOf(GtkKeyvalTrigger::class, $trigger);
        self::assertSame(self::KEY_A, $trigger->get_keyval());
        self::assertSame(GdkModifierType::CONTROL_MASK, $trigger->get_modifiers());
        self::assertSame('<Control>a', $trigger->to_string());
        self::assertTrue($trigger->equal(new GtkKeyvalTrigger(self::KEY_A, GdkModifierType::CONTROL_MASK)));
        self::assertNotSame(0, $trigger->compare(new GtkKeyvalTrigger(self::KEY_B, 0)));
        self::assertNull(GtkShortcutTrigger::parse_string('not a key'));

        $named = GtkShortcutAction::parse_string('action(win.close)');
        self::assertInstanceOf(GtkNamedAction::class, $named);
        self::assertSame('win.close', $named->get_action_name());
        // GtkNothingAction is not bound: it answers as the base class it is.
        $nothing = GtkShortcutAction::parse_string('nothing');
        self::assertInstanceOf(GtkShortcutAction::class, $nothing);
        self::assertSame('nothing', $nothing->to_string());
        self::assertNull(GtkShortcutAction::parse_string('action('));
        // GTK would build an action without a name, whose constructor ends the process.
        self::assertNull(GtkShortcutAction::parse_string('action()'));
        self::assertNull(GtkShortcutAction::parse_string('signal()'));
    }

    public function testParseStringRefusesMoreAlternativesThanItCanRecurseInto(): void
    {
        // GTK parses each '|' one recursion level deeper: a million of them overflowed the stack.
        $alternatives = str_repeat('a|', 63) . 'a';
        self::assertSame($alternatives, GtkShortcutTrigger::parse_string($alternatives)?->to_string());
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #1 ($string) must not hold more than 64 alternatives');
        GtkShortcutTrigger::parse_string(str_repeat('a|', 1_000_000) . 'a');
    }

    public function testTheControllerIsAListOfItsShortcuts(): void
    {
        $controller = new GtkShortcutController();
        $first = new GtkShortcut(new GtkKeyvalTrigger(self::KEY_A, 0), new GtkNamedAction('x.a'));
        $second = new GtkShortcut(GtkShortcutTrigger::parse_string('b'), GtkShortcutAction::parse_string('nothing'));
        $controller->add_shortcut($first);
        $controller->add_shortcut($second);
        self::assertSame(2, $controller->get_n_items());
        self::assertSame($first, $controller->get_item(0));
        self::assertSame($second, $controller->get_item(1));

        $controller->remove_shortcut($first);
        self::assertSame(1, $controller->get_n_items());
        self::assertSame($second, $controller->get_item(0));
        self::assertNull($controller->get_item(1));
    }

    public function testARealKeyPressFiresTheShortcutWithItsArguments(): void
    {
        if (getenv('GDK_BACKEND') !== 'x11') {
            self::markTestSkipped('fake input needs the X11 backend (tests/run.sh forces it)');
        }
        if (!XInput::available()) {
            self::markTestSkipped('fake input unavailable: ' . XInput::unavailable());
        }
        $fired = [];
        $controller = new GtkShortcutController();
        $controller->add_shortcut(new GtkShortcut(
            new GtkKeyvalTrigger(self::KEY_A, 0),
            new GtkCallbackAction(function (GtkWidget $w, mixed $args) use (&$fired): bool {
                $fired[] = [$w, $args];
                return true;
            }),
        ));
        $shortcut = $controller->get_item(0);
        self::assertInstanceOf(GtkShortcut::class, $shortcut);
        $shortcut->set_arguments('from a');
        self::assertSame(GtkShortcutScope::Local, $controller->get_scope());

        // Xvfb has no window manager: the keyboard follows the pointer, so the window has to be
        // under it (at the origin, 200x200, as in EventControllerTest).
        $win = $this->window();
        $win->set_default_size(200, 200);
        $button = new GtkButton();
        $button->add_controller($controller);
        $win->set_child($button);
        $win->present();
        XInput::move(100, 100);
        self::pump(2.0, static fn(): bool => $win->get_mapped());
        self::assertTrue($win->get_mapped());
        self::assertTrue($button->grab_focus());
        self::pump(0.25, static fn(): bool => false);
        self::assertTrue($button->is_focus(), 'the window gives the key to the button');

        XInput::key(self::KEY_B);
        XInput::key(self::KEY_A);
        self::pump(2.0, static function () use (&$fired): bool {
            return $fired !== [];
        });
        self::assertCount(1, $fired, 'only the trigger\'s key fired it');
        self::assertSame($button, $fired[0][0]);
        self::assertSame('from a', $fired[0][1]);
    }
}
