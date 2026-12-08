<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkEntry;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcutAction;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcutAction - what a shortcut does, parsed from a string.
 *
 * parse_string() knows `nothing`, `activate` (the widget's activate signal),
 * `mnemonic-activate`, `signal(NAME)` and `action(NAME)`, and answers null for
 * anything else. activate() runs an action on a widget without any key: type an
 * action into the entry and press Run to apply it to the check button -
 * `activate` toggles it, `signal(activate)` does the same through the signal.
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcutAction
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcutAction',
    'parse_string() and activate(): run an action on a widget by hand',
    function (GtkWindow $win): GtkWidget {
        $entry = new GtkEntry();
        $entry->set_text('activate');
        $check = GtkCheckButton::new_with_label('the target widget');
        $readout = Demo::label();
        $run = GtkButton::new_with_label('Run on the check button');
        $run->connect('clicked', static function () use ($entry, $check, $readout): void {
            $action = GtkShortcutAction::parse_string($entry->get_text());
            if ($action === null) {
                $readout->set_markup('<tt>parse_string()  null - not an action</tt>');
                return;
            }
            $handled = $action->activate(0, $check);
            $readout->set_markup(sprintf(
                "<tt>to_string  %s\nactivate   %s</tt>",
                htmlspecialchars($action->to_string()),
                $handled ? 'true (handled)' : 'false (not handled)',
            ));
        });

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        foreach ([$entry, $run, $check, $readout] as $child) {
            $page->append($child);
        }
        return $page;
    },
);
