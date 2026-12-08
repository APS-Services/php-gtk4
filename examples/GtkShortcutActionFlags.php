<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcutActionFlags;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkShortcutActionFlags - the flags GtkShortcutAction::activate() takes.
 *
 * There is one, EXCLUSIVE: this is the only action the trigger can activate.
 * Without it a later press may pick another one - a mnemonic letter that several
 * widgets share cycles between them. A controller passes the flag itself;
 * activate() takes it from PHP. The two buttons run the same callback action with
 * and without it (the arguments carry the flags along so the callback can show
 * them).
 *
 *   bin/php-gtk4 examples/demo.php GtkShortcutActionFlags
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkShortcutActionFlags',
    'EXCLUSIVE, the one flag of GtkShortcutAction::activate()',
    function (GtkWindow $win): GtkWidget {
        $readout = Demo::label(sprintf('<tt>EXCLUSIVE = %d</tt>', GtkShortcutActionFlags::EXCLUSIVE));
        $action = new GtkCallbackAction(static function (GtkWidget $w, mixed $flags) use ($readout): bool {
            $readout->set_markup(sprintf(
                '<tt>activated on %s with flags %s</tt>',
                $w::class,
                var_export($flags, true),
            ));
            return true;
        });
        $page = new GtkBox(GtkOrientation::Vertical, 12);
        foreach (['0' => 0, 'EXCLUSIVE' => GtkShortcutActionFlags::EXCLUSIVE] as $name => $flags) {
            $button = GtkButton::new_with_label("activate($name, ...)");
            $button->connect('clicked', static function (GtkButton $b) use ($action, $flags): void {
                $action->activate($flags, $b, $flags);
            });
            $page->append($button);
        }
        $page->append($readout);
        return $page;
    },
);
