<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplicationFlags;
use Gtk4\GLib;
use Gtk4\GSimpleAction;
use Gtk4\GtkActionable;
use Gtk4\GtkApplication;
use Gtk4\GtkSwitch;

/**
 * GtkSwitch (issue #56): `active` is what the user asked for, `state` what the application has
 * made of it. A `state-set` handler that returns true takes the delay into its own hands; bound to
 * a boolean action by name the switch follows and drives the action's state.
 */
final class SwitchTest extends GtkTestCase
{
    public function testStateFollowsActiveUnlessStateSetTakesOver(): void
    {
        $switch = new GtkSwitch();
        $seen = [];
        $delay = false;
        $switch->connect('state-set', function (GtkSwitch $s, bool $state) use (&$seen, &$delay): bool {
            $seen[] = $state;
            return $delay;
        });

        $switch->set_active(true);
        self::assertSame([true], $seen);
        self::assertTrue($switch->get_state(), 'the default handler copies active into state');

        $delay = true;
        $switch->set_active(false);
        self::assertFalse($switch->get_active());
        self::assertTrue($switch->get_state(), 'the handler that returned true decides when');
        $switch->set_state(false);
        self::assertFalse($switch->get_state());
    }

    public function testABooleanActionDrivesAndFollowsTheSwitch(): void
    {
        $action = GSimpleAction::new_stateful('wifi', null, false);
        $app = new GtkApplication(
            sprintf('org.phpgtk4.switch.p%d', getmypid()),
            GApplicationFlags::NON_UNIQUE,
        );
        $app->register(null);
        $app->add_action($action);

        $switch = new GtkSwitch();
        self::assertInstanceOf(GtkActionable::class, $switch);
        $switch->insert_action_group('x', $app);
        $switch->set_action_name('x.wifi');
        GLib::main_context_iteration(false);

        $switch->set_active(true);
        self::assertTrue($action->get_state(), 'the switch changed the action\'s state');
        $action->set_state(false);
        GLib::main_context_iteration(false);
        self::assertFalse($switch->get_active(), 'and follows it back');
    }
}
