<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkKeyvalTrigger;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcut - one trigger, one action, and the arguments it passes.
 *
 * Three shortcuts share a single GtkCallbackAction and differ only in their key
 * and their arguments (set_arguments() takes any value a GVariant can hold), so
 * the action learns from its arguments what to do. Focus the button and press
 * 1, 2 or 3; the table lists each shortcut's get_trigger(), get_action() and
 * get_arguments().
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcut
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcut',
    'a trigger, an action and the arguments one action is activated with',
    function (GtkWindow $win): GtkWidget {
        $total = 0;
        $target = new GtkButton();
        $target->set_label('total 0 - focus me and press 1, 2 or 3');
        $add = new GtkCallbackAction(static function (GtkWidget $w, mixed $args) use (&$total): bool {
            $total += is_int($args) ? $args : 0;
            if ($w instanceof GtkButton) {
                $w->set_label(sprintf('total %d (+%s)', $total, var_export($args, true)));
            }
            return true;
        });

        $controller = new GtkShortcutController();
        $rows = [];
        foreach ([0x31 => 1, 0x32 => 10, 0x33 => 100] as $keyval => $amount) {  // GDK_KEY_1..3
            $shortcut = new GtkShortcut(new GtkKeyvalTrigger($keyval, 0), $add);
            $shortcut->set_arguments($amount);
            $controller->add_shortcut($shortcut);
            $rows[] = sprintf(
                '%-4s %-10s %s',
                $shortcut->get_trigger()?->to_string() ?? '?',
                $shortcut->get_action()?->to_string() ?? '?',
                var_export($shortcut->get_arguments(), true),
            );
        }
        $target->add_controller($controller);

        $table = new GtkLabel();
        $table->set_markup('<tt>' . htmlspecialchars("key  action     arguments\n" . implode("\n", $rows)) . '</tt>');
        $page = new GtkBox(GtkOrientation::Vertical, 12);
        $page->append($target);
        $page->append($table);
        return $page;
    },
);
