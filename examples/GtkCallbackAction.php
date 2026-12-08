<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\CairoContext;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkCallbackAction - a shortcut action that runs PHP.
 *
 * The callable gets the controller's widget and the shortcut's arguments and
 * answers whether it handled the key. Here one action moves a dot; four
 * shortcuts share it and say where through their arguments ([dx, dy]). At the
 * edge the callable answers false: the key is not handled, and GTK hands it on
 * (the arrow keys then move the focus). Click the canvas, then use the arrows.
 *
 *   bin/php-gtk4 examples/demo.php GtkCallbackAction
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkCallbackAction',
    'a shortcut that runs a PHP callable, with the shortcut\'s arguments',
    function (GtkWindow $win): GtkWidget {
        $x = 5;
        $y = 3;
        $canvas = Demo::canvas(
            400,
            240,
            static function (GtkDrawingArea $a, CairoContext $cr, int $w, int $h) use (&$x, &$y): void {
                $cr->set_source_color(Demo::sheet($cr));
                $cr->arc(20 + $x * 36, 20 + $y * 36, 14, 0, 2 * M_PI);
                $cr->fill();
            },
        );
        $canvas->set_focusable(true);
        $canvas->set_focus_on_click(true);

        $move = new GtkCallbackAction(
            static function (GtkWidget $widget, mixed $args) use (&$x, &$y): bool {
                [$dx, $dy] = is_array($args) ? $args + [null, null] : [null, null];
                if (!is_int($dx) || !is_int($dy)) {
                    Demo::status('unexpected arguments: ' . var_export($args, true));
                    return false;
                }
                $nx = $x + $dx;
                $ny = $y + $dy;
                if ($nx < 0 || $nx > 10 || $ny < 0 || $ny > 5) {
                    Demo::status('edge: the key goes on to GTK');
                    return false;
                }
                [$x, $y] = [$nx, $ny];
                Demo::status(sprintf('dot at %d, %d', $x, $y));
                $widget->queue_draw();
                return true;
            },
        );
        $controller = new GtkShortcutController();
        foreach (['Left' => [-1, 0], 'Right' => [1, 0], 'Up' => [0, -1], 'Down' => [0, 1]] as $key => $delta) {
            $shortcut = new GtkShortcut(GtkShortcutTrigger::parse_string($key), $move);
            $shortcut->set_arguments($delta);
            $controller->add_shortcut($shortcut);
        }
        $canvas->add_controller($controller);
        return $canvas;
    },
);
