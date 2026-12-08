<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkBox;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkDropDown;
use Gtk4\GtkEntry;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutScope;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcutScope - where a controller's shortcuts are handled.
 *
 * Local (the default): only while the focus is in the controller's widget.
 * Managed: by the nearest GtkShortcutManager above it (the window), so from
 * anywhere in that window. Global: by the root, which is the window here as well.
 * The counter below carries a Ctrl+K shortcut; leave the focus in the entry,
 * pick a scope and press Ctrl+K - Local does not reach it, the others do.
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcutScope
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcutScope',
    'Local, Managed, Global: who handles a controller\'s shortcuts',
    function (GtkWindow $win): GtkWidget {
        $hits = 0;
        $counter = new GtkLabel('Ctrl+K pressed 0 times');
        $controller = new GtkShortcutController();
        $controller->add_shortcut(new GtkShortcut(
            GtkShortcutTrigger::parse_string('<Control>k'),
            new GtkCallbackAction(static function (GtkWidget $w) use (&$hits): bool {
                $hits++;
                if ($w instanceof GtkLabel) {
                    $w->set_text("Ctrl+K pressed $hits times");
                }
                return true;
            }),
        ));
        $counter->add_controller($controller);

        $names = array_map(static fn(GtkShortcutScope $s): string => $s->name, GtkShortcutScope::cases());
        $pick = GtkDropDown::new_from_strings($names);
        $pick->connect('notify::selected', static function (GtkDropDown $d) use ($controller): void {
            $controller->set_scope(GtkShortcutScope::cases()[$d->get_selected()]);
            Demo::status('scope ' . $controller->get_scope()->name);
        });

        $entry = new GtkEntry();
        $entry->set_placeholder_text('the focus stays here');
        $page = new GtkBox(GtkOrientation::Vertical, 12);
        foreach ([$pick, $entry, $counter] as $child) {
            $page->append($child);
        }
        return $page;
    },
);
