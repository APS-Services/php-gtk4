<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkAlign;
use Gtk4\GtkBox;
use Gtk4\GtkCustomSorter;
use Gtk4\GtkLabel;
use Gtk4\GtkListHeader;
use Gtk4\GtkListItem;
use Gtk4\GtkListView;
use Gtk4\GtkOrientation;
use Gtk4\GtkPolicyType;
use Gtk4\GtkScrolledWindow;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkSingleSelection;
use Gtk4\GtkSortListModel;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkListHeader - the header a list view puts above each section.
 *
 * A model with sections (here a GtkSortListModel whose section sorter groups by
 * first letter) plus a header factory: GTK hands one GtkListHeader per visible
 * section to `setup` and `bind`, and `bind` reads the section's first item and
 * its range (start, end, n_items). Never constructed from PHP.
 *
 *   bin/php-gtk4 examples/demo.php GtkListHeader
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkListHeader',
    'one header per section of a list view: first item, start, end, n_items',
    function (GtkWindow $win): GtkWidget {
        $fruit = [
            'apple', 'apricot', 'avocado', 'banana', 'blackberry', 'cherry', 'clementine',
            'cranberry', 'date', 'fig', 'grape', 'guava', 'kiwi', 'lemon', 'lime', 'mango',
        ];
        $model = new GtkSortListModel(new GtkStringList($fruit));
        $model->set_section_sorter(new GtkCustomSorter(
            fn(GtkStringObject $a, GtkStringObject $b): int => strcmp($a->get_string()[0], $b->get_string()[0]),
        ));

        $rows = new GtkSignalListItemFactory();
        $rows->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
            $label = new GtkLabel();
            $label->set_halign(GtkAlign::Start);
            $label->set_margin_start(24);
            $item->set_child($label);
        });
        $rows->connect('bind', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
            $label = $item->get_child();
            $object = $item->get_item();
            if ($label instanceof GtkLabel && $object instanceof GtkStringObject) {
                $label->set_text($object->get_string());
            }
        });

        $headers = new GtkSignalListItemFactory();
        $headers->connect('setup', function (GtkSignalListItemFactory $f, GtkListHeader $header): void {
            $label = new GtkLabel();
            $label->set_halign(GtkAlign::Start);
            $header->set_child($label);
        });
        $headers->connect('bind', function (GtkSignalListItemFactory $f, GtkListHeader $header): void {
            $label = $header->get_child();
            $first = $header->get_item();
            if ($label instanceof GtkLabel && $first instanceof GtkStringObject) {
                $label->set_markup(sprintf(
                    '<b>%s</b>  <small>%d items, rows %d to %d</small>',
                    strtoupper($first->get_string()[0]),
                    $header->get_n_items(),
                    $header->get_start(),
                    $header->get_end() - 1,
                ));
            }
        });

        $view = new GtkListView(new GtkSingleSelection($model), $rows);
        $view->set_header_factory($headers);

        $scroller = new GtkScrolledWindow();
        $scroller->set_policy(GtkPolicyType::Never, GtkPolicyType::Automatic);
        $scroller->set_child($view);
        $scroller->set_vexpand(true);

        $page = new GtkBox(GtkOrientation::Vertical, 8);
        $page->append(Demo::label(
            "<b>a header per first letter</b>\n"
            . '<small>the section sorter groups, the header factory labels each group</small>',
        ));
        $page->append($scroller);
        return $page;
    },
    440,
    460,
);
