<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GSimpleAction;
use Gtk4\GtkApplication;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkOrientation;
use Gtk4\GtkToggleButton;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkActionable - a widget that names its action instead of connecting `clicked`.
 *
 * GtkButton, GtkToggleButton, GtkCheckButton and GtkListBoxRow implement it. The
 * button below activates `app.actionable-count` and is greyed out while that action
 * is disabled; the check button is bound to a boolean state that enables it. The
 * three toggles share one string state through detailed names
 * (`app.actionable-grade::easy`) and so behave as a radio group, with no handler
 * of their own.
 *
 *   bin/php-gtk4 examples/demo.php GtkActionable
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkActionable',
    'widgets bound to actions by name: activation, sensitivity, state',
    function (GtkWindow $win, GtkApplication $app): GtkWidget {
        $clicks = 0;
        $label = Demo::label();
        $grade = GSimpleAction::new_stateful('actionable-grade', 's', 'easy');
        $render = function () use (&$clicks, $label, $grade): void {
            $state = $grade->get_state();
            $label->set_markup(sprintf(
                "<b>GtkActionable</b>\n<small>counted %d, grade %s</small>",
                $clicks,
                is_string($state) ? $state : '?',
            ));
        };

        $count = new GSimpleAction('actionable-count');
        $count->connect('activate', function () use (&$clicks, $render): void {
            $clicks++;
            $render();
        });
        $counting = GSimpleAction::new_stateful('actionable-counting', null, true);
        $counting->connect('change-state', function (GSimpleAction $self, mixed $value) use ($count): void {
            $self->set_state($value);
            $count->set_enabled($value === true);
            Demo::status($value === true ? 'counting on' : 'counting off: the button greys out');
        });
        $grade->connect('change-state', function (GSimpleAction $self, mixed $value) use ($render): void {
            $self->set_state($value);
            $render();
        });
        foreach ([$count, $counting, $grade] as $action) {
            $app->add_action($action);
        }

        $button = new GtkButton();
        $button->set_label('Count');
        $button->set_action_name('app.actionable-count');
        $check = new GtkCheckButton();
        $check->set_label('Counting enabled');
        $check->set_action_name('app.actionable-counting');

        $grades = new GtkBox(GtkOrientation::Horizontal, 4);
        foreach (['easy', 'medium', 'hard'] as $name) {
            $toggle = new GtkToggleButton();
            $toggle->set_label($name);
            $toggle->set_detailed_action_name("app.actionable-grade::$name");
            $grades->append($toggle);
        }

        $page = new GtkBox(GtkOrientation::Vertical, 8);
        foreach ([$label, $button, $check, $grades] as $child) {
            $page->append($child);
        }
        $render();
        return $page;
    },
);
