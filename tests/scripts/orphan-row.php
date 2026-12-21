<?php

/**
 * A GtkColumnView row that left the list while PHP had handles on its widgets: their owner links
 * keep it alive, and its column still lists its cells. When the view goes, GTK takes the child out
 * of each of those cells. At the end of the process the handles on the cells may have been let go
 * already, so that a child's handle, freed right there, took the cell GTK was at along - a SIGSEGV
 * after all the script's work was done (issue 161). Run by ShutdownTest, and by stress.php for the
 * leak check; prints `done` last.
 */

declare(strict_types=1);

use Gtk4\GLib;
use Gtk4\GListStore;
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
use Gtk4\GtkLabel;
use Gtk4\GtkNoSelection;
use Gtk4\GtkOrientation;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkStringObject;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

/** Held by GTK, holds a window: the window goes when the shutdown lets go of this handle. */
final class Keeper extends GtkLabel
{
    public ?GtkWindow $window = null;
}

/** A cell's child that keeps its row by a property instead of the handles' owner links. */
final class CellLabel extends GtkLabel
{
    public ?GtkWidget $row = null;
}

/** Makes a handle on every widget below $widget. */
function walk(GtkWidget $widget): void
{
    for ($child = $widget->get_first_child(); $child !== null; $child = $child->get_next_sibling()) {
        walk($child);
    }
}

/**
 * A window whose column view lost its rows, each of them kept by the handles on its widgets, or by a
 * property of its cells' children.
 * $box takes the label that holds the window once the cells' children exist and before PHP has
 * handles on the cells: the shutdown lets go of the handles in the order of an unordered_set, which
 * tends to be newest first with libstdc++. The dozen windows of each kind are for where it is not.
 */
function window(GtkBox $box, bool $byProperty): GtkWindow
{
    $cells = [];
    $store = new GListStore(GtkStringObject::class);
    $store->append(new GtkStringObject('a'));
    $store->append(new GtkStringObject('b'));
    $view = new GtkColumnView(new GtkNoSelection($store));
    foreach (['one', 'two'] as $title) {
        $factory = new GtkSignalListItemFactory();
        $setup = static function (GtkSignalListItemFactory $factory, GtkColumnViewCell $cell) use (&$cells): void {
            $cells[] = $label = new CellLabel('cell');
            $cell->set_child($label);
        };
        $factory->connect('setup', $setup);
        $view->append_column(new GtkColumnViewColumn($title, $factory));
    }
    $window = new GtkWindow();
    $window->set_child($view);
    $window->present();
    for ($i = 0; $i < 500 && count($cells) < 4; $i++) {   // until GTK built both rows
        GLib::main_context_iteration(false) || usleep(1000);
    }
    if (count($cells) < 4) {
        echo 'GTK built ', count($cells), " of 4 cells\n";
        exit(1);
    }
    $keeper = new Keeper('keeper');
    $keeper->window = $window;
    $box->append($keeper);
    if ($byProperty) {
        foreach ($cells as $label) {
            $label->row = $label->get_parent()?->get_parent();
        }
    }
    $cells = [];
    if (!$byProperty) {
        walk($view);
    }
    $store->remove_all();

    return $window;
}

$box = new GtkBox(GtkOrientation::Vertical, 0);
$shown = new GtkWindow();
$shown->set_child($box);
for ($i = 0; $i < 24; $i++) {
    window($box, $i % 2 === 0)->destroy();
}
echo "done\n";
