<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkBox;
use Gtk4\GtkEntry;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcutTrigger - what makes a shortcut fire, parsed from a string.
 *
 * parse_string() reads the accelerator syntax (`<Control>s`, `F5`), `never`,
 * a mnemonic (`_x`) and two triggers joined by `|`, and answers null for
 * anything else. Type into the entry: the page shows the class GTK built
 * (GtkKeyvalTrigger is bound; the others answer as GtkShortcutTrigger), its
 * to_string() and to_label() - the label a menu or a help screen would show.
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcutTrigger
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcutTrigger',
    'parse_string(): key, never, mnemonic and alternative triggers',
    function (GtkWindow $win): GtkWidget {
        $entry = new GtkEntry();
        $entry->set_text('<Control><Shift>s');
        $readout = Demo::label();
        $parse = static function () use ($entry, $readout, $win): void {
            $trigger = GtkShortcutTrigger::parse_string($entry->get_text());
            $readout->set_markup($trigger === null
                ? '<tt>parse_string()  null - not a trigger</tt>'
                : sprintf(
                    "<tt>class      %s\nto_string  %s\nto_label   %s</tt>",
                    htmlspecialchars(new \ReflectionClass($trigger)->getShortName()),
                    htmlspecialchars($trigger->to_string()),
                    htmlspecialchars($trigger->to_label($win->get_display())),
                ));
        };
        $entry->connect('changed', $parse);
        $parse();

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        $page->append($entry);
        $page->append(Demo::label('<small>try  F5   never   _x   &lt;Alt&gt;Left|BackSpace   hello</small>'));
        $page->append($readout);
        return $page;
    },
);
