<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkAlign;
use Gtk4\GtkBox;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkPolicyType;
use Gtk4\GtkScrolledWindow;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkSingleSelection;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkColumnViewCell - one cell of a GtkColumnView.
 *
 * What a column's factory hands to `setup` and `bind`: a GtkListItem (child,
 * item, position, selected) for one column of one row. Each column below reads
 * the same item and shows a different part of it; the position column shows
 * where the cell sits and whether its row is selected.
 *
 *   bin/php-gtk4 examples/demo.php GtkColumnViewCell
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkColumnViewCell',
    'one cell of a column view: the item, its position, whether the row is selected',
    function (GtkWindow $win): GtkWidget {
        $model = new GtkSingleSelection(new GtkStringList(['granite', 'limestone', 'sandstone', 'gneiss', 'basalt']));

        $column = static function (string $title, \Closure $text): GtkColumnViewColumn {
            $render = static function (GtkColumnViewCell $cell) use ($text): void {
                $label = $cell->get_child();
                $object = $cell->get_item();
                if ($label instanceof GtkLabel && $object instanceof GtkStringObject) {
                    $value = $text($cell, $object->get_string());
                    $label->set_text(is_string($value) ? $value : '');
                }
            };
            $cells = new GtkSignalListItemFactory();
            $cells->connect('setup', function (
                GtkSignalListItemFactory $f,
                GtkColumnViewCell $cell,
            ) use ($render): void {
                $label = new GtkLabel();
                $label->set_halign(GtkAlign::Start);
                $cell->set_child($label);
                // bind runs when the cell gets an item; a selection change only notifies
                // the emitter, not `use ($cell)`: a handler that captures its own object is a cycle
                // through C the collector cannot see
                $cell->connect('notify::selected', fn(GtkColumnViewCell $emitter) => $render($emitter));
            });
            $cells->connect('bind', fn(GtkSignalListItemFactory $f, GtkColumnViewCell $cell) => $render($cell));
            return new GtkColumnViewColumn($title, $cells);
        };

        $view = new GtkColumnView($model);
        $view->append_column($column('Rock', fn(GtkColumnViewCell $c, string $s): string => $s));
        $view->append_column($column('Letters', fn(GtkColumnViewCell $c, string $s): string => (string) strlen($s)));
        $view->append_column($column(
            'Position',
            fn(GtkColumnViewCell $c, string $s): string
                => sprintf('#%d%s', $c->get_position(), $c->get_selected() ? ' (selected)' : ''),
        ));

        $scroller = new GtkScrolledWindow();
        $scroller->set_policy(GtkPolicyType::Never, GtkPolicyType::Automatic);
        $scroller->set_child($view);
        $scroller->set_vexpand(true);

        $page = new GtkBox(GtkOrientation::Vertical, 8);
        $page->append(Demo::label(
            "<b>one GtkColumnViewCell per column and row</b>\n"
            . '<small>every column reads the same item and shows its own part</small>',
        ));
        $page->append($scroller);
        return $page;
    },
    460,
    320,
);
