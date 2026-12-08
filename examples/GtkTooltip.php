<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\CairoContext;
use Gtk4\GdkRectangle;
use Gtk4\GtkAlign;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkTooltip;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkTooltip - a tooltip filled in when GTK asks for it.
 *
 * set_tooltip_text() is enough for a fixed text. For one that depends on where the
 * pointer rests, set has-tooltip and answer query-tooltip: GTK hands the handler the
 * pointer position and a GtkTooltip to fill (set_text, set_markup, an icon, or a
 * whole widget with set_custom), and the handler returns true to show it.
 * set_tip_area() says which part of the widget the answer is for, so moving inside
 * that cell keeps the tooltip and moving out asks again. Rest the pointer on a
 * cell of the grid.
 *
 *   bin/php-gtk4 examples/demo.php GtkTooltip
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkTooltip',
    'a tooltip filled in when GTK asks for it',
    function (GtkWindow $win): GtkWidget {
        $cell = 60;
        $colors = ['#e01b24' => [0.88, 0.11, 0.14], '#ff7800' => [1.0, 0.47, 0.0], '#f6d32d' => [0.96, 0.83, 0.18],
            '#33d17a' => [0.2, 0.82, 0.48], '#3584e4' => [0.21, 0.52, 0.89], '#9141ac' => [0.57, 0.25, 0.67]];

        $grid = new GtkDrawingArea();
        $grid->set_content_width($cell * 6);
        $grid->set_content_height($cell * 4);
        $grid->set_halign(GtkAlign::Center);   // not stretched, so the cells stay $cell wide
        $grid->set_valign(GtkAlign::Center);
        $grid->set_draw_func(function (GtkDrawingArea $area, CairoContext $cr) use ($cell, $colors): void {
            for ($row = 0; $row < 4; $row++) {
                foreach (array_values($colors) as $column => [$r, $g, $b]) {
                    $cr->set_source_rgba($r, $g, $b, 1.0 - $row * 0.2);
                    $cr->rectangle($column * $cell + 2, $row * $cell + 2, $cell - 4, $cell - 4);
                    $cr->fill();
                }
            }
        });

        $grid->set_has_tooltip(true);
        $names = array_keys($colors);
        $grid->connect('query-tooltip', function (
            GtkDrawingArea $area,
            int $x,
            int $y,
            bool $keyboard,
            GtkTooltip $tooltip,
        ) use ($names): bool {
            $cell = intdiv($area->get_width(), 6);   // six columns of the centred grid
            $column = intdiv($x, $cell);
            $row = intdiv($y, $cell);
            if ($column > 5 || $row > 3) {
                return false;   // no tooltip outside the grid
            }
            $tooltip->set_markup(sprintf(
                "<span foreground='%s'>■</span> <b>%s</b> at %d%% opacity\n<small>cell %d, %d</small>",
                $names[$column],
                $names[$column],
                100 - $row * 20,
                $column,
                $row,
            ));
            $tooltip->set_tip_area(new GdkRectangle($column * $cell, $row * $cell, $cell, $cell));
            Demo::status("asked for cell $column, $row");
            return true;
        });
        return $grid;
    },
);
