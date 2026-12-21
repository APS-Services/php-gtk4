<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\GAction;
use Gtk4\GActionGroup;
use Gtk4\GActionMap;
use Gtk4\GLib;
use Gtk4\GObject;
use Gtk4\GSimpleAction;
use Gtk4\Gtk;
use Gtk4\GtkApplication;
use Gtk4\GtkApplicationWindow;
use Gtk4\GtkButton;
use PhpGtk4\Tests\Subclass\PhpAction;
use PHPUnit\Framework\Attributes\DataProvider;

/** GSimpleAction, the GAction/GActionMap/GActionGroup interfaces, and GVariant <-> PHP mapping. */
final class ActionTest extends GtkTestCase
{
    private static function app(): GtkApplication
    {
        return new GtkApplication(null, 1 << 5);
    }

    public function testInterfacesAreRealPhpInterfaces(): void
    {
        self::assertTrue(interface_exists(GAction::class));
        $a = new GSimpleAction('x');
        self::assertInstanceOf(GAction::class, $a);
        self::assertInstanceOf(GObject::class, $a);
        $app = self::app();
        self::assertInstanceOf(GActionMap::class, $app);
        self::assertInstanceOf(GActionGroup::class, $app);
        self::assertNotInstanceOf(GAction::class, $app);
    }

    public function testStatelessActionActivate(): void
    {
        $a = new GSimpleAction('quit');
        self::assertSame('quit', $a->get_name());
        self::assertSame('quit', $a->name);
        self::assertTrue($a->get_enabled());
        self::assertNull($a->get_parameter_type());
        self::assertNull($a->get_state());

        $fired = [];
        $a->connect('activate', function (GSimpleAction $act, mixed $param) use (&$fired): void {
            $fired[] = $param;
        });
        $a->activate();
        self::assertSame([null], $fired);
        $a->set_enabled(false);
        $a->activate();
        self::assertCount(1, $fired, 'disabled actions do not activate');
    }


    /** @return iterable<string, array{string, mixed}> type string, value */
    public static function parameterTypes(): iterable
    {
        yield 'string'   => ['s', 'hello'];
        yield 'int32'    => ['i', 42];
        yield 'int64'    => ['x', PHP_INT_MAX];
        yield 'bool'     => ['b', true];
        yield 'double'   => ['d', 2.5];
        yield 'strings'  => ['as', ['a', 'b']];
        yield 'ints'     => ['ai', [1, 2, 3]];
        yield 'vardict'  => ['a{sv}', ['k' => 'v', 'n' => 7, 'flag' => false]];
        yield 'tuple'    => ['(si)', ['x', 9]];
        yield 'maybe'    => ['mi', null];
        yield 'maybe v'  => ['mi', 5];
        // the narrow integers, each at its edge: core/variant checks the range on the way in
        yield 'byte'     => ['y', 255];
        yield 'int16'    => ['n', -32768];
        yield 'uint16'   => ['q', 65535];
        yield 'uint32'   => ['u', 4294967295];
        yield 'uint64'   => ['t', PHP_INT_MAX];
        yield 'handle'   => ['h', 3];
        yield 'object path' => ['o', '/org/example/Thing'];
        yield 'signature'   => ['g', '(si)'];
        yield 'bytes'    => ['ay', [0, 127, 255]];
        yield 'dict'     => ['a{si}', ['one' => 1, 'two' => 2]];
    }

    /**
     * What core/variant refuses on the way in, by type string: an integer outside the type's
     * range, a string that is no object path or signature, a value of the wrong kind. Each is
     * a PHP error before GLib sees anything, never a GVariant with the wrong contents.
     *
     * @return iterable<string, array{string, mixed, class-string<\Throwable>}>
     */
    public static function refusedParameters(): iterable
    {
        yield 'byte too big'      => ['y', 256, \ValueError::class];
        yield 'byte negative'     => ['y', -1, \ValueError::class];
        yield 'int16 too big'     => ['n', 32768, \ValueError::class];
        yield 'uint16 negative'   => ['q', -1, \ValueError::class];
        yield 'uint32 too big'    => ['u', 4294967296, \ValueError::class];
        yield 'uint64 negative'   => ['t', -1, \ValueError::class];
        yield 'not an object path' => ['o', 'no/leading/slash', \TypeError::class];
        yield 'not a signature'   => ['g', 'not a signature', \TypeError::class];
        yield 'double from string' => ['d', 'abc', \TypeError::class];
        yield 'string from array' => ['s', ['x'], \TypeError::class];
        yield 'string with NUL'   => ['s', "a\0b", \ValueError::class];
        yield 'tuple too short'   => ['(si)', ['x'], \TypeError::class];
        yield 'bytes out of range' => ['ay', [256], \ValueError::class];
    }

    /** @param class-string<\Throwable> $error */
    #[DataProvider('refusedParameters')]
    public function testARefusedParameterIsAnErrorNotAVariant(string $type, mixed $value, string $error): void
    {
        $a = new GSimpleAction('p', $type);
        $fired = false;
        $a->connect('activate', function () use (&$fired): void {
            $fired = true;
        });
        try {
            $a->activate($value);
            self::fail("$type accepted " . var_export($value, true));
        } catch (\ValueError | \TypeError $e) {
            self::assertInstanceOf($error, $e);
        }
        self::assertFalse($fired, 'nothing reached the action');
    }

    #[DataProvider('parameterTypes')]
    public function testParameterRoundTrip(string $type, mixed $value): void
    {
        $a = new GSimpleAction('p', $type);
        self::assertSame($type, $a->get_parameter_type());
        $got = 'unset';
        $a->connect('activate', function (GSimpleAction $act, mixed $param) use (&$got): void {
            $got = $param;
        });
        $a->activate($value);
        self::assertSame($value, $got);
    }

    public function testAStringIsBytesForATypedByteArray(): void
    {
        // `ay` is how D-Bus carries binary data; a PHP string is bytes already, and it comes
        // back as the list of byte values every other `ay` reads as.
        $a = new GSimpleAction('bytes', 'ay');
        $got = null;
        $a->connect('activate', function (GSimpleAction $act, mixed $param) use (&$got): void {
            $got = $param;
        });
        $a->activate("\x00\x7fA\xff");
        self::assertSame([0, 127, 65, 255], $got);
        $a->activate('');
        self::assertSame([], $got);
    }

    public function testParameterTypeMismatchIsATypeError(): void
    {
        $a = new GSimpleAction('p', 'i');
        $this->expectException(\TypeError::class);
        $a->activate(['not', 'an', 'int']);
    }

    public function testMissingRequiredParameter(): void
    {
        $a = new GSimpleAction('p', 's');
        $this->expectException(\ValueError::class);
        $a->activate();
    }

    public function testStatefulAction(): void
    {
        $toggle = GSimpleAction::new_stateful('dark', null, false);
        self::assertFalse($toggle->get_state());
        $changes = [];
        $toggle->connect('change-state', function (GSimpleAction $act, mixed $requested) use (&$changes): void {
            $changes[] = $requested;
            $act->set_state($requested);
        });
        $toggle->activate();  // a stateful boolean action toggles on activate
        self::assertTrue($toggle->get_state());
        self::assertSame([true], $changes);

        $counter = GSimpleAction::new_stateful('n', 'i', 0);
        $counter->connect('change-state', fn(GSimpleAction $act, mixed $v) => $act->set_state($v));
        $counter->activate(3);
        self::assertSame(3, $counter->get_state());
        $counter->set_state(10);
        self::assertSame(10, $counter->get_state());
    }

    public function testStateTypeIsInferredFromTheInitialValue(): void
    {
        $s = GSimpleAction::new_stateful('s', null, ['x' => 1, 'y' => 'two']);
        self::assertSame(['x' => 1, 'y' => 'two'], $s->get_state());
        $s->set_state(['x' => 2]);
        self::assertSame(['x' => 2], $s->get_state());
        $this->expectException(\LogicException::class);
        new GSimpleAction('stateless')->set_state(1);
    }

    /** @return array<string, array{string}> */
    public static function typesDBusCannotCarry(): array
    {
        return ['maybe' => ['mi'], 'a maybe inside' => ['a{smi}']];
    }

    /**
     * An application and its windows export their actions over D-Bus, which describes every
     * parameter type as a D-Bus signature, and a maybe type has none: GLib ended the process
     * (`g_variant_new: expected GVariant of type '(bgav)'`) as soon as a registered application
     * announced one. add_action() refuses it first, on both maps.
     */
    #[DataProvider('typesDBusCannotCarry')]
    public function testAnExportingMapRefusesATypeDBusCannotCarry(string $type): void
    {
        /** @var int $n */
        static $n = 0;
        $app = new GtkApplication(sprintf('org.phpgtk4.tests.export.p%d.n%d', getmypid(), $n++), 1 << 5);
        $app->register(null);
        $window = $this->ownWindow(new GtkApplicationWindow($app));
        foreach (['application' => $app, 'window' => $window] as $map) {
            try {
                $map->add_action(new GSimpleAction('x', $type));
                self::fail("the $type action went in");
            } catch (\ValueError $e) {
                self::assertStringContainsString("parameter type $type of 'x' has no D-Bus form", $e->getMessage());
            }
            self::assertNull($map->lookup_action('x'));
        }
    }

    /**
     * GLib asks an action for its type again whenever it describes it, so a PHP action admitted
     * with a type D-Bus can carry is held to the rule afterwards: a maybe type it names later is
     * refused (a ValueError for the handler) and the action has no parameter, instead of ending
     * the process at the next description.
     */
    public function testAnAdmittedPhpActionCannotNameATypeDBusCannotCarryLater(): void
    {
        $app = new GtkApplication(sprintf('org.phpgtk4.tests.later.p%d', getmypid()), 1 << 5);
        $app->register(null);
        $action = new PhpAction('pick', 's');
        $app->add_action($action);
        $action->parameter_type = 'mi';

        // what the exporter asks when it describes the action: the application, then the action
        $captured = $this->captureHandlerException(
            fn() => self::assertNull($app->get_action_parameter_type('pick')),
        );
        // the registered application stays on the bus: a later description would refuse it again
        $action->parameter_type = 's';
        $app->remove_action('pick');

        self::assertNotNull($captured);
        self::assertStringContainsString('Return value mi has no D-Bus form', $captured[0]);
    }

    /**
     * Adding an admitted PHP action again asks it for its type, and its getter can pump the main
     * loop meanwhile: GLib then describes the action, and it stays held to the rule during the
     * question - no parameter instead of the end of the process, and add_action() refuses it.
     */
    public function testAPhpActionPumpingTheLoopWhileAddedAgainIsStillHeldToTheRule(): void
    {
        $app = new GtkApplication(sprintf('org.phpgtk4.tests.pumped.p%d', getmypid()), 1 << 5);
        $app->register(null);
        $action = new PhpAction('pick', 's');
        $app->add_action($action);
        $action->parameter_type = 'mi';
        $app->emit('action-added', 'pick');   // GLib describes it from an idle
        $action->whileAsked = function (): void {
            for ($i = 0; $i < 20; $i++) {
                GLib::main_context_iteration(false);
            }
        };
        try {
            $app->add_action($action);
            self::fail('added again');
        } catch (\ValueError $e) {
            self::assertStringContainsString("parameter type mi of 'pick' has no D-Bus form", $e->getMessage());
        } finally {
            $action->whileAsked = null;
            $action->parameter_type = 's';
            $app->remove_action('pick');
        }
    }

    /**
     * Two fibers whose getters suspend while add_action() asks end in the order they began: the
     * question of the first is over then, and the second's answer is still its own.
     */
    public function testQuestionsOfTwoFibersEndInAnyOrder(): void
    {
        $app = new GtkApplication(sprintf('org.phpgtk4.tests.fibers.p%d', getmypid()), 1 << 5);
        $app->register(null);
        $actions = ['first' => new PhpAction('first', 's'), 'second' => new PhpAction('second', 's')];
        $fibers = [];
        foreach ($actions as $name => $action) {
            $app->add_action($action);
            $action->whileAsked = static function (): void {
                if (\Fiber::getCurrent() !== null) {
                    \Fiber::suspend();
                }
            };
            $action->parameter_type = 'mi';
            $fibers[$name] = new \Fiber(static function () use ($app, $action): string {
                try {
                    $app->add_action($action);
                    return 'added';
                } catch (\ValueError $e) {
                    return $e->getMessage();
                }
            });
        }
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        foreach ($fibers as $name => $fiber) {
            while (!$fiber->isTerminated()) {
                $fiber->resume();
            }
            $answer = $fiber->getReturn();
            self::assertIsString($answer);
            self::assertStringContainsString("parameter type mi of '$name' has no D-Bus form", $answer);
        }
        unset($fiber, $fibers);
        gc_collect_cycles();   // the fibers' stacks go

        // nobody is asking any more: the refusal is the getter's own error again
        $captured = $this->captureHandlerException(
            fn() => self::assertNull($app->get_action_parameter_type('first')),
        );
        foreach ($actions as $name => $action) {
            $action->whileAsked = null;
            $action->parameter_type = 's';
            $app->remove_action($name);
        }
        self::assertNotNull($captured);
        self::assertStringContainsString('Return value mi has no D-Bus form', $captured[0]);
    }

    /**
     * A valid action whose getter asks about another, refused one is admitted: the refusal is the
     * other action's own error, not the answer about the one being added.
     */
    public function testAnotherActionsRefusalDuringTheQuestionIsNotTheAnswer(): void
    {
        $app = new GtkApplication(sprintf('org.phpgtk4.tests.other.p%d', getmypid()), 1 << 5);
        $app->register(null);
        $old = new PhpAction('old', 's');
        $app->add_action($old);
        $old->parameter_type = 'mi';
        $good = new PhpAction('good', 's');
        $good->whileAsked = fn() => $app->get_action_parameter_type('old');
        try {
            $captured = $this->captureHandlerException(fn() => $app->add_action($good));
            self::assertTrue($app->has_action('good'));
            self::assertNotNull($captured);
            self::assertStringContainsString('Return value mi has no D-Bus form', $captured[0]);
        } finally {
            $good->whileAsked = null;
            $old->parameter_type = 's';
            $app->remove_action('old');
            $app->remove_action('good');
        }
    }

    /** In Rethrow mode a PHP action whose type getter fails is not admitted: the error is the answer. */
    public function testAPhpActionWhoseTypeCannotBeReadIsNotAdmitted(): void
    {
        $app = self::app();
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $app->add_action(new PhpAction('pick', 'not a type'));
            self::fail('admitted');
        } catch (\TypeError $e) {
            self::assertStringContainsString('valid GVariant type string', $e->getMessage());
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }
        self::assertNull($app->lookup_action('pick'));
    }

    /** A type D-Bus can carry goes in as before, a variant and a dictionary of them included. */
    public function testAnExportingMapTakesATypeDBusCanCarry(): void
    {
        $app = self::app();
        $app->add_action(new GSimpleAction('x', 'a{sv}'));
        self::assertNotNull($app->lookup_action('x'));
    }

    public function testApplicationActionMapAndGroup(): void
    {
        $app = self::app();
        $quit = new GSimpleAction('quit');
        $app->add_action($quit);
        self::assertSame($quit, $app->lookup_action('quit'), 'identity through the interface');
        self::assertNull($app->lookup_action('nope'));

        // The GActionGroup side (has/list/activate) is only live once the application
        // is registered, i.e. from `startup` on.
        $hits = 0;
        $quit->connect('activate', function () use (&$hits): void {
            $hits++;
        });
        $has = null;
        $list = [];
        $after = null;
        $error = '';
        $app->connect('activate', function (GtkApplication $a) use (&$has, &$list, &$after, &$error): void {
            $has = $a->has_action('quit');
            $list = $a->list_actions();
            $a->activate_action('quit');
            $a->remove_action('quit');
            $after = $a->has_action('quit');
            try {
                $a->activate_action('quit');
            } catch (\ValueError $e) {
                $error = $e->getMessage();
            }
            $a->quit();
        });
        $app->run();
        self::assertTrue($has);
        self::assertContains('quit', $list);
        self::assertSame(1, $hits);
        self::assertFalse($after);
        self::assertStringContainsString("no action 'quit'", $error);
    }

    /**
     * Every GActionGroup query on an unregistered GApplication refuses instead of letting GLib
     * CRITICAL and answer a default that reads like "no such action" (gen/overrides/
     * Gio.ActionGroup.cpp). `add/remove/lookup_action` are GActionMap and work at any time.
     *
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function unregisteredQueries(): iterable
    {
        yield 'has_action' => ['has_action', ['quit']];
        yield 'get_action_enabled' => ['get_action_enabled', ['quit']];
        yield 'get_action_state' => ['get_action_state', ['quit']];
        yield 'get_action_parameter_type' => ['get_action_parameter_type', ['quit']];
        yield 'get_action_state_hint' => ['get_action_state_hint', ['quit']];
        yield 'get_action_state_type' => ['get_action_state_type', ['quit']];
        yield 'list_actions' => ['list_actions', []];
        yield 'activate_action' => ['activate_action', ['quit']];
        yield 'change_action_state' => ['change_action_state', ['quit', 1]];
    }

    /**
     * @param list<mixed> $args
     */
    #[DataProvider('unregisteredQueries')]
    public function testActionQueriesBeforeRegistrationRefuse(string $method, array $args): void
    {
        $app = self::app();
        $app->add_action(new GSimpleAction('quit'));
        // The GActionMap side answers at any time, so the action really is there.
        self::assertSame('quit', $app->lookup_action('quit')?->get_name());

        try {
            $app->{$method}(...$args);
            self::fail("$method() answered instead of refusing before registration");
        } catch (\LogicException $e) {
            self::assertStringContainsString('not registered yet', $e->getMessage());
            self::assertStringContainsString($method, $e->getMessage());
        }
    }

    public function testWidgetActivateActionReachesTheApplication(): void
    {
        $app = self::app();
        $got = null;
        $say = new GSimpleAction('say', 's');
        $say->connect('activate', function (GSimpleAction $a, mixed $p) use (&$got): void {
            $got = $p;
        });
        $app->add_action($say);
        $app->connect('activate', function (GtkApplication $a) use (&$got): void {
            $win = $this->window();
            $win->set_application($a);
            $button = GtkButton::new_with_label('Say');
            $win->set_child($button);
            self::assertTrue($button->activate_action('app.say', 'hi'));
            self::assertSame('hi', $got);
            self::assertFalse($button->activate_action('app.missing'));
            $a->quit();
        });
        $app->run();
        self::assertSame('hi', $got);
    }

    public function testVariantPropertyOnGObject(): void
    {
        // GSimpleAction:state is a GVariant property -> value mapping through get/set_property too.
        $a = GSimpleAction::new_stateful('v', null, 'initial');
        self::assertSame('initial', $a->get_property('state'));
        self::assertSame('initial', $a->state);
    }

    public function testChangeStateAndStateHint(): void
    {
        $a = GSimpleAction::new_stateful('level', null, 1);
        self::assertSame(1, $a->get_state());
        $a->change_state(5);                    // goes through change-state, unlike set_state()
        self::assertSame(5, $a->get_state());
        self::assertNull($a->get_state_hint());
        $a->set_state_hint([1, 5, 10]);
        self::assertSame([1, 5, 10], $a->get_state_hint());
        $a->set_enabled(false);
        self::assertFalse($a->get_enabled());
    }
}
