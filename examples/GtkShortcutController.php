<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GSimpleAction;
use Gtk4\GtkApplication;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkLabel;
use Gtk4\GtkNamedAction;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutScope;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkSwitch;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcutController - keyboard shortcuts that belong to one widget.
 *
 * GtkApplication::set_accels_for_action() gives a key to a whole window; a shortcut
 * controller gives it to the widget it is added to. Each GtkShortcut pairs a trigger
 * (a key) with an action: a GtkCallbackAction runs PHP, a GtkNamedAction activates
 * an action by name. Focus the counter and press Ctrl+Up, Ctrl+Down or Ctrl+R;
 * the switch moves the controller to the Global scope, where the keys work
 * wherever the focus is in the window. The controller is also a GListModel of its
 * shortcuts.
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcutController
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcutController',
    'keys for one widget: triggers paired with callback and named actions',
    function (GtkWindow $win, GtkApplication $app): GtkWidget {
        $count = 0;
        $counter = new GtkButton();
        $show = static function () use (&$count, $counter): void {
            $counter->set_label(sprintf('count %d  (focus me: Ctrl+Up, Ctrl+Down, Ctrl+R)', $count));
        };
        $step = static function (int $by) use (&$count, $show): GtkCallbackAction {
            return new GtkCallbackAction(static function () use (&$count, $by, $show): bool {
                $count += $by;
                $show();
                return true;
            });
        };
        $reset = new GSimpleAction('shortcut-reset');
        $reset->connect('activate', static function () use (&$count, $show): void {
            $count = 0;
            $show();
            Demo::status('app.shortcut-reset activated by Ctrl+R');
        });
        $app->add_action($reset);

        $controller = new GtkShortcutController();
        $controller->add_shortcut(new GtkShortcut(GtkShortcutTrigger::parse_string('<Control>Up'), $step(1)));
        $controller->add_shortcut(new GtkShortcut(GtkShortcutTrigger::parse_string('<Control>Down'), $step(-1)));
        $controller->add_shortcut(new GtkShortcut(
            GtkShortcutTrigger::parse_string('<Control>r'),
            new GtkNamedAction('app.shortcut-reset'),
        ));
        $counter->add_controller($controller);
        $show();

        $keys = [];
        for ($i = 0; $i < $controller->get_n_items(); $i++) {
            $shortcut = $controller->get_item($i);
            if ($shortcut instanceof GtkShortcut) {
                $keys[] = sprintf(
                    '%-10s %s',
                    $shortcut->get_trigger()?->to_string() ?? '?',
                    $shortcut->get_action()?->to_string() ?? '?',
                );
            }
        }
        $list = new GtkLabel();
        $list->set_markup('<tt>' . htmlspecialchars(implode("\n", $keys)) . '</tt>');

        $global = new GtkSwitch();
        $global->connect('state-set', static function (GtkSwitch $s, bool $on) use ($controller): bool {
            $controller->set_scope($on ? GtkShortcutScope::Global : GtkShortcutScope::Local);
            Demo::status('scope ' . $controller->get_scope()->name);
            return false;
        });
        $row = new GtkBox(GtkOrientation::Horizontal, 8);
        $row->append(new GtkLabel('Global scope'));
        $row->append($global);

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        foreach ([$counter, $list, $row] as $child) {
            $page->append($child);
        }
        return $page;
    },
);
