<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkAlign;
use Gtk4\GtkBox;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
use Gtk4\GtkColumnViewRow;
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
 * Gtk4\GtkColumnViewRow - a whole row of a GtkColumnView.
 *
 * The cells of a row come from each column's factory; the row itself from
 * GtkColumnView::set_row_factory(). Its `bind` sees the item and position and
 * sets what belongs to the row rather than one cell: selectable, activatable,
 * focusable and the accessible label. Rows of a "closed" booking below refuse
 * selection, so clicking one leaves the selection where it was.
 *
 *   bin/php-gtk4 examples/demo.php GtkColumnViewRow
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkColumnViewRow',
    'a whole row of a column view: selectable, activatable, accessible label',
    function (GtkWindow $win): GtkWidget {
        $bookings = ['open|Climbing course', 'closed|Bouldering night', 'open|Kids club',
            'closed|Belay check', 'open|Route setting', 'open|Yoga'];
        $model = new GtkSingleSelection(new GtkStringList($bookings));

        $rows = new GtkSignalListItemFactory();
        $rows->connect('bind', function (GtkSignalListItemFactory $f, GtkColumnViewRow $row): void {
            $object = $row->get_item();
            $closed = $object instanceof GtkStringObject && str_starts_with($object->get_string(), 'closed|');
            $row->set_selectable(!$closed);
            $row->set_activatable(!$closed);
            $row->set_accessible_label(sprintf('booking %d%s', $row->get_position(), $closed ? ', closed' : ''));
        });

        $view = new GtkColumnView($model);
        $view->set_row_factory($rows);
        foreach (['State' => 0, 'Booking' => 1] as $title => $part) {
            $cells = new GtkSignalListItemFactory();
            $cells->connect('setup', function (GtkSignalListItemFactory $f, GtkColumnViewCell $cell): void {
                $label = new GtkLabel();
                $label->set_halign(GtkAlign::Start);
                $cell->set_child($label);
            });
            $cells->connect('bind', function (GtkSignalListItemFactory $f, GtkColumnViewCell $cell) use ($part): void {
                $label = $cell->get_child();
                $object = $cell->get_item();
                if ($label instanceof GtkLabel && $object instanceof GtkStringObject) {
                    $label->set_text(explode('|', $object->get_string())[$part]);
                }
            });
            $view->append_column(new GtkColumnViewColumn($title, $cells));
        }
        $model->connect('notify::selected', function (GtkSingleSelection $emitter): void {
            Demo::status(sprintf('selected row %d', $emitter->get_selected()));
        });

        $scroller = new GtkScrolledWindow();
        $scroller->set_policy(GtkPolicyType::Never, GtkPolicyType::Automatic);
        $scroller->set_child($view);
        $scroller->set_vexpand(true);

        $page = new GtkBox(GtkOrientation::Vertical, 8);
        $page->append(Demo::label(
            "<b>the row factory decides per row</b>\n"
            . '<small>closed bookings cannot be selected or activated</small>',
        ));
        $page->append($scroller);
        return $page;
    },
    460,
    360,
);
