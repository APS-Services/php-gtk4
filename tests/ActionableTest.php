<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplicationFlags;
use Gtk4\GLib;
use Gtk4\GSimpleAction;
use Gtk4\GtkActionable;
use Gtk4\GtkApplication;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkListBoxRow;
use Gtk4\GtkToggleButton;
use PhpGtk4\Tests\Subclass\PhpActionable;

/**
 * GtkActionable: a widget names its action (`set_action_name('x.go')`), GTK activates it on a
 * click and follows the action's enabled state and, for a toggle, its boolean state - what a
 * program otherwise wires up by hand with `clicked` and `set_sensitive()`.
 */
final class ActionableTest extends GtkTestCase
{
    private static int $apps = 0;

    /** A registered application holding `$action`: the group the widgets look the name up in. */
    private function group(GSimpleAction $action): GtkApplication
    {
        $id = sprintf('org.phpgtk4.actionable.p%d.n%d', getmypid(), self::$apps++);
        $app = new GtkApplication($id, GApplicationFlags::NON_UNIQUE);
        $app->register(null);
        $app->add_action($action);

        return $app;
    }

    private static function settle(): void
    {
        for ($i = 0; $i < 5; $i++) {
            GLib::main_context_iteration(false);
        }
    }

    public function testEveryButtonKindAndAListRowIsActionable(): void
    {
        foreach ([new GtkButton(), new GtkToggleButton(), new GtkCheckButton(), new GtkListBoxRow()] as $widget) {
            self::assertInstanceOf(GtkActionable::class, $widget);
            self::assertNull($widget->get_action_name());
            $widget->set_action_name('app.quit');
            self::assertSame('app.quit', $widget->get_action_name());
            $widget->set_action_name(null);
            self::assertNull($widget->get_action_name());
        }
    }

    public function testAClickActivatesTheActionAndADisabledActionGreysTheButton(): void
    {
        $activations = 0;
        $action = new GSimpleAction('go', null);
        $action->connect('activate', function () use (&$activations): void {
            $activations++;
        });
        $button = new GtkButton();
        $button->insert_action_group('x', $this->group($action));
        $button->set_action_name('x.go');
        self::settle();

        $button->emit('clicked');
        self::assertSame(1, $activations);
        self::assertTrue($button->get_sensitive());

        $action->set_enabled(false);
        self::settle();
        self::assertFalse($button->get_sensitive());

        $action->set_enabled(true);
        self::settle();
        self::assertTrue($button->get_sensitive());
    }

    public function testADetailedNameCarriesTheTargetTheActionIsActivatedWith(): void
    {
        $received = null;
        $action = new GSimpleAction('pick', 's');
        $action->connect('activate', function (GSimpleAction $a, mixed $parameter) use (&$received): void {
            $received = $parameter;
        });
        // The target first: a button that finds an `s` action without one warns that it cannot
        // activate it, so the group comes after the detailed name (as GtkBuilder would set both).
        $button = new GtkButton();
        $button->set_detailed_action_name('x.pick::two');
        $button->insert_action_group('x', $this->group($action));
        self::settle();

        self::assertSame('x.pick', $button->get_action_name());
        self::assertSame('two', $button->get_action_target_value());
        $button->emit('clicked');
        self::assertSame('two', $received);

        $button->set_action_target_value('three');
        self::assertSame('three', $button->get_action_target_value());
        $button->emit('clicked');
        self::assertSame('three', $received);
    }

    public function testATargetIsClearedWithNull(): void
    {
        $button = new GtkButton();
        $button->set_action_target_value('x');
        self::assertSame('x', $button->get_action_target_value());
        $button->set_action_target_value(null);
        self::assertNull($button->get_action_target_value());
    }

    /** `action-target` is a GVariant of any type (`*`): a write infers it like the setter does. */
    public function testTheTargetPropertyTakesAnyValue(): void
    {
        $button = new GtkButton();

        $button->action_target = 'two';
        self::assertSame('two', $button->get_action_target_value());
        $button->action_target = ['a', 'b'];
        self::assertSame(['a', 'b'], $button->action_target);
    }

    /** GObject routes the interface's properties to a PHP implementer's accessors, both ways. */
    public function testAPhpActionableAnswersItsPropertiesThroughTheAccessors(): void
    {
        $widget = new PhpActionable();

        $widget->set_property('action-name', 'win.pick');
        $widget->set_property('action-target', 'two');
        self::assertSame('win.pick', $widget->action);
        self::assertSame('two', $widget->target);

        self::assertSame('win.pick', $widget->get_property('action-name'));
        self::assertSame('two', $widget->get_property('action-target'));
        self::assertSame(
            ['set_action_name', 'set_action_target_value', 'get_action_name', 'get_action_target_value'],
            $widget->calls,
        );
    }

    public function testAToggleFollowsTheStateOfABooleanAction(): void
    {
        $action = GSimpleAction::new_stateful('dark', null, false);
        $toggle = new GtkToggleButton();
        $toggle->insert_action_group('x', $this->group($action));
        $toggle->set_action_name('x.dark');
        self::settle();
        self::assertFalse($toggle->get_active());

        $action->set_state(true);
        self::settle();
        self::assertTrue($toggle->get_active());
    }
}
