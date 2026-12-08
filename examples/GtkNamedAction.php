<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GSimpleAction;
use Gtk4\GtkApplication;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkNamedAction;
use Gtk4\GtkOrientation;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkNamedAction - a shortcut that activates an action by name.
 *
 * The name is looked up from the widget the controller sits on, so `app.x`,
 * `win.x` or a group inserted with insert_action_group() all work; the
 * shortcut's arguments become the action's parameter. One `s` action paints the
 * sample below; three shortcuts on R, G and B name it with different arguments. Focus
 * the button and press a key.
 *
 *   bin/php-gtk4 examples/demo.php GtkNamedAction
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkNamedAction',
    'activate app.named-paint with the shortcut\'s arguments as its parameter',
    function (GtkWindow $win, GtkApplication $app): GtkWidget {
        $swatch = new GtkButton();
        $swatch->set_label('focus me and press R, G or B');
        $sample = Demo::label();
        $paint = new GSimpleAction('named-paint', 's');
        $paint->connect('activate', static function (GSimpleAction $a, mixed $colour) use ($sample): void {
            $css = ['red' => '#c33', 'green' => '#3a3', 'blue' => '#36c'][is_string($colour) ? $colour : ''] ?? null;
            if ($css !== null && is_string($colour)) {
                $sample->set_markup(sprintf(
                    '<span size="xx-large" background="%s" foreground="white">  %s  </span>',
                    $css,
                    $colour,
                ));
                Demo::status("app.named-paint('$colour')");
            }
        });
        $app->add_action($paint);

        $action = new GtkNamedAction('app.named-paint');
        $controller = new GtkShortcutController();
        foreach (['r' => 'red', 'g' => 'green', 'b' => 'blue'] as $key => $colour) {
            $shortcut = new GtkShortcut(GtkShortcutTrigger::parse_string($key), $action);
            $shortcut->set_arguments($colour);
            $controller->add_shortcut($shortcut);
        }
        $swatch->add_controller($controller);

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        $page->append($swatch);
        $page->append($sample);
        $page->append(Demo::label(sprintf('<tt>%s</tt>', htmlspecialchars($action->get_action_name()))));
        return $page;
    },
);
