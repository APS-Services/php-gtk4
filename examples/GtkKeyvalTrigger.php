<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GdkModifierType;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkEventControllerKey;
use Gtk4\GtkKeyvalTrigger;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkKeyvalTrigger - a key plus the modifiers that must be held.
 *
 * Built from a keyval (the GDK_KEY_* number) and a GdkModifierType mask. The page
 * holds three of them and asks each one with trigger() whether the key you press
 * matches: Exact, Partial (the key, other modifiers) or None. Focus the button
 * and press s, Ctrl+S or Ctrl+Shift+S.
 *
 *   bin/php-gtk4 examples/demo.php GtkKeyvalTrigger
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkKeyvalTrigger',
    'keyval + modifiers, matched against real key events with trigger()',
    function (GtkWindow $win): GtkWidget {
        $ctrl = GdkModifierType::CONTROL_MASK;
        $triggers = [
            new GtkKeyvalTrigger(0x73, 0),                                  // GDK_KEY_s
            new GtkKeyvalTrigger(0x73, $ctrl),
            new GtkKeyvalTrigger(0x73, $ctrl | GdkModifierType::SHIFT_MASK),
        ];
        $table = new GtkLabel();
        $render = static function (string ...$matches) use ($triggers, $table): void {
            $rows = [];
            foreach ($triggers as $i => $t) {
                $rows[] = sprintf(
                    '%-22s keyval 0x%x  mods %2d   %s',
                    $t->to_string(),
                    $t->get_keyval(),
                    $t->get_modifiers(),
                    $matches[$i] ?? '-',
                );
            }
            $table->set_markup('<tt>' . htmlspecialchars(implode("\n", $rows)) . '</tt>');
        };
        $render();

        $target = new GtkButton();
        $target->set_label('focus me and press a key');
        $keys = new GtkEventControllerKey();
        $keys->connect('key-pressed', static function (GtkEventControllerKey $c) use ($triggers, $render): bool {
            $event = $c->get_current_event();
            if ($event === null) {
                return false;
            }
            $render(...array_map(
                static fn(GtkKeyvalTrigger $t): string => $t->trigger($event, false)->name,
                $triggers,
            ));
            return false;
        });
        $target->add_controller($keys);

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        $page->append($target);
        $page->append($table);
        return $page;
    },
);
