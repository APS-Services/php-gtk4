<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GLib;
use Gtk4\GSimpleAction;
use Gtk4\GtkApplication;
use Gtk4\GtkGrid;
use Gtk4\GtkLabel;
use Gtk4\GtkSwitch;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkSwitch - an on/off switch with two values: active and state.
 *
 * `active` is where the user put the switch, `state` what the application has
 * made of it. A `state-set` handler that returns false lets GTK copy one into the
 * other at once; one that returns true takes over and calls set_state() when the
 * change has happened - the second switch waits a second, as a slow device would,
 * and shows the gap. The third is GtkActionable: bound to a boolean action by
 * name, it drives and follows the action's state, like a check button does.
 *
 *   bin/php-gtk4 examples/demo.php GtkSwitch
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkSwitch',
    'active vs. state: an immediate switch, a delayed one, one bound to an action',
    function (GtkWindow $win, GtkApplication $app): GtkWidget {
        $grid = new GtkGrid();
        $grid->set_row_spacing(12);
        $grid->set_column_spacing(12);
        $rows = 0;
        $add = static function (string $text, GtkSwitch $switch, GtkLabel $readout) use ($grid, &$rows): void {
            $show = static function () use ($switch, $readout): void {
                $readout->set_markup(sprintf(
                    '<tt>active %-5s state %s</tt>',
                    $switch->get_active() ? 'true' : 'false',
                    $switch->get_state() ? 'true' : 'false',
                ));
            };
            $switch->connect('notify::active', $show);
            $switch->connect('notify::state', $show);
            $show();
            $grid->attach(new GtkLabel($text), 0, $rows, 1, 1);
            $grid->attach($switch, 1, $rows, 1, 1);
            $grid->attach($readout, 2, $rows, 1, 1);
            $rows++;
        };

        $add('immediate', new GtkSwitch(), new GtkLabel());

        $slow = new GtkSwitch();
        $slow->connect('state-set', static function (GtkSwitch $s, bool $state): bool {
            Demo::status('switching ' . ($state ? 'on' : 'off') . ' ...');
            GLib::timeout_add(1000, static function () use ($s, $state): bool {
                $s->set_state($state);
                Demo::status('switched ' . ($state ? 'on' : 'off'));
                return false;
            });
            return true;
        });
        $add('after a second', $slow, new GtkLabel());

        $wifi = GSimpleAction::new_stateful('switch-wifi', null, true);
        $app->add_action($wifi);
        $bound = new GtkSwitch();
        $bound->set_action_name('app.switch-wifi');
        $add('app.switch-wifi', $bound, new GtkLabel());
        return $grid;
    },
);
