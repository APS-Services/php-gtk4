<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GLib;
use Gtk4\GListModel;
use Gtk4\GMenu;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
use Gtk4\GtkColumnViewRow;
use Gtk4\GtkCustomSorter;
use Gtk4\GtkGridView;
use Gtk4\GtkLabel;
use Gtk4\GtkListHeader;
use Gtk4\GtkListItem;
use Gtk4\GtkListItemFactory;
use Gtk4\GtkListScrollFlags;
use Gtk4\GtkListTabBehavior;
use Gtk4\GtkListView;
use Gtk4\GtkScrollInfo;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkSingleSelection;
use Gtk4\GtkSorter;
use Gtk4\GtkSortListModel;
use Gtk4\GtkSortType;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkWidget;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The list widgets: GtkListView / GtkGridView / GtkColumnView over a selection model, with
 * GtkSignalListItemFactory building the rows out of GtkListItems.
 */
final class ListViewTest extends GtkTestCase
{
    private static function selection(string ...$items): GtkSingleSelection
    {
        return new GtkSingleSelection(new GtkStringList($items));
    }

    /** A factory that puts a label into every row and writes the item's string into it. */
    private static function labelFactory(): GtkSignalListItemFactory
    {
        $factory = new GtkSignalListItemFactory();
        $factory->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
            $item->set_child(new GtkLabel());
        });
        $factory->connect('bind', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
            $child = $item->get_child();
            $object = $item->get_item();
            if ($child instanceof GtkLabel && $object instanceof GtkStringObject) {
                $child->set_text($object->get_string());
            }
        });
        return $factory;
    }

    /** Show $widget in a window and let GTK build the rows (the factory runs while it does). */
    private function realize(GtkWidget $widget): void
    {
        $win = $this->window();
        $win->set_default_size(200, 200);
        $win->set_child($widget);
        $win->present();
        for ($i = 0; $i < 40; $i++) {
            GLib::main_context_iteration(false);
        }
    }

    public function testFactoryBuildsTheRowsOfAListView(): void
    {
        $factory = new GtkSignalListItemFactory();
        $steps = [];
        $factory->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item) use (&$steps): void {
            $steps[] = 'setup';
            self::assertNull($item->get_item(), 'setup runs before an item is bound');
            $item->set_child(new GtkLabel());
        });
        $factory->connect('bind', function (GtkSignalListItemFactory $f, GtkListItem $item) use (&$steps): void {
            $object = $item->get_item();
            self::assertInstanceOf(GtkStringObject::class, $object);
            $steps[] = 'bind ' . $item->get_position() . ' ' . $object->get_string();
            $child = $item->get_child();
            if ($child instanceof GtkLabel) {
                $child->set_text($object->get_string());
            }
        });

        $view = new GtkListView(self::selection('one', 'two'), $factory);
        $this->realize($view);

        self::assertContains('setup', $steps);
        self::assertContains('bind 0 one', $steps);
        self::assertContains('bind 1 two', $steps);
    }

    public function testAListItemCarriesItsRowState(): void
    {
        $seen = null;
        $factory = new GtkSignalListItemFactory();
        $factory->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item) use (&$seen): void {
            $seen ??= $item;
            $item->set_child(new GtkLabel('row'));
        });

        $this->realize(new GtkListView(self::selection('a'), $factory));

        self::assertInstanceOf(GtkListItem::class, $seen);
        self::assertInstanceOf(GtkLabel::class, $seen->get_child());
        self::assertTrue($seen->get_selectable());
        self::assertTrue($seen->get_activatable());
        $seen->set_selectable(false);
        $seen->set_activatable(false);
        self::assertFalse($seen->get_selectable());
        self::assertFalse($seen->get_activatable());
        $seen->set_accessible_label('the row');
        self::assertSame('the row', $seen->get_accessible_label());
    }

    public function testAListItemIsNeverConstructedFromPhp(): void
    {
        $this->expectException(\Error::class);
        /** @phpstan-ignore new.privateConstructor (GTK's factory creates them) */
        new GtkListItem();
    }

    /** @return list<array{class-string, \Closure(): object}> */
    public static function factoryMadeClasses(): array
    {
        return [
            // @phpstan-ignore new.privateConstructor (GTK's factories create them)
            [GtkListHeader::class, static fn(): object => new GtkListHeader()],
            // @phpstan-ignore new.privateConstructor (GTK's factories create them)
            [GtkColumnViewRow::class, static fn(): object => new GtkColumnViewRow()],
            // @phpstan-ignore new.privateConstructor (GTK's factories create them)
            [GtkColumnViewCell::class, static fn(): object => new GtkColumnViewCell()],
        ];
    }

    /**
     * @param class-string $class
     * @param \Closure(): object $construct
     */
    #[DataProvider('factoryMadeClasses')]
    public function testWhatAFactoryHandsOutIsNeverConstructedFromPhp(string $class, \Closure $construct): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage("private $class::__construct()");
        $construct();
    }

    public function testAHeaderFactoryHandsOutAListHeaderPerSection(): void
    {
        // Sections by first letter: the section sorter decides where one ends.
        $byLetter = new GtkCustomSorter(
            fn(GtkStringObject $a, GtkStringObject $b): int => strcmp($a->get_string()[0], $b->get_string()[0]),
        );
        $model = new GtkSortListModel(new GtkStringList(['apple', 'avocado', 'banana', 'cherry', 'cranberry']));
        $model->set_section_sorter($byLetter);

        $headers = new GtkSignalListItemFactory();
        $headers->connect('setup', function (GtkSignalListItemFactory $f, GtkListHeader $header): void {
            $header->set_child(new GtkLabel());
        });
        $sections = [];
        $headers->connect('bind', function (GtkSignalListItemFactory $f, GtkListHeader $header) use (&$sections): void {
            $first = $header->get_item();
            self::assertInstanceOf(GtkStringObject::class, $first);
            self::assertInstanceOf(GtkLabel::class, $header->get_child());
            $sections[$first->get_string()] = [$header->get_start(), $header->get_end(), $header->get_n_items()];
        });

        $view = new GtkListView(new GtkSingleSelection($model), self::labelFactory());
        $view->set_header_factory($headers);
        $this->realize($view);

        self::assertSame([0, 2, 2], $sections['apple'] ?? null);
        self::assertSame([2, 3, 1], $sections['banana'] ?? null);
        self::assertSame([3, 5, 2], $sections['cherry'] ?? null);
    }

    public function testAColumnViewHandsOutRowsAndCells(): void
    {
        $rows = new GtkSignalListItemFactory();
        $seenRows = [];
        $rows->connect('bind', function (GtkSignalListItemFactory $f, GtkColumnViewRow $row) use (&$seenRows): void {
            $object = $row->get_item();
            self::assertInstanceOf(GtkStringObject::class, $object);
            // The second row refuses selection and activation, and says so to assistive technology.
            if ($row->get_position() === 1) {
                $row->set_selectable(false);
                $row->set_activatable(false);
                $row->set_focusable(false);
                $row->set_accessible_label('locked row');
                $row->set_accessible_description('cannot be selected');
            }
            $seenRows[$row->get_position()] = $row;
        });

        $cells = new GtkSignalListItemFactory();
        $seenCells = [];
        $cells->connect('setup', function (GtkSignalListItemFactory $f, GtkColumnViewCell $cell): void {
            $cell->set_child(new GtkLabel());
        });
        $cells->connect('bind', function (
            GtkSignalListItemFactory $f,
            GtkColumnViewCell $cell,
        ) use (
            &$seenCells,
        ): void {
            $object = $cell->get_item();
            self::assertInstanceOf(GtkStringObject::class, $object);
            self::assertInstanceOf(GtkLabel::class, $cell->get_child());
            $seenCells[$cell->get_position()] = $object->get_string();
        });

        $view = new GtkColumnView(self::selection('a', 'b', 'c'));
        $view->set_row_factory($rows);
        $view->append_column(new GtkColumnViewColumn('Name', $cells));
        $this->realize($view);

        self::assertSame(['a', 'b', 'c'], [$seenCells[0] ?? null, $seenCells[1] ?? null, $seenCells[2] ?? null]);
        self::assertArrayHasKey(1, $seenRows);
        $locked = $seenRows[1];
        self::assertFalse($locked->get_selectable());
        self::assertFalse($locked->get_activatable());
        self::assertFalse($locked->get_focusable());
        self::assertSame('locked row', $locked->get_accessible_label());
        self::assertSame('cannot be selected', $locked->get_accessible_description());
        self::assertTrue($seenRows[0]->get_selectable());
        self::assertTrue($seenRows[0]->get_selected(), 'GtkSingleSelection autoselects the first item');
        self::assertFalse($seenRows[2]->get_selected());
    }

    public function testListViewKeepsItsModelAndFactory(): void
    {
        $selection = self::selection('a', 'b');
        $factory = self::labelFactory();
        $view = new GtkListView($selection, $factory);
        self::assertSame($selection, $view->get_model());
        self::assertSame($factory, $view->get_factory());
        self::assertInstanceOf(GtkListItemFactory::class, $factory);

        $header = self::labelFactory();
        $view->set_header_factory($header);
        self::assertSame($header, $view->get_header_factory());

        $view->set_show_separators(true);
        self::assertTrue($view->get_show_separators());
        $view->set_single_click_activate(true);
        self::assertTrue($view->get_single_click_activate());
        $view->set_tab_behavior(GtkListTabBehavior::Item);
        self::assertSame(GtkListTabBehavior::Item, $view->get_tab_behavior());

        $view->set_model(null);
        self::assertNull($view->get_model());
    }

    public function testActivateCarriesThePosition(): void
    {
        $view = new GtkListView(self::selection('a', 'b', 'c'), self::labelFactory());
        $position = null;
        $view->connect('activate', function (GtkListView $v, int $pos) use (&$position): void {
            $position = $pos;
        });
        $view->emit('activate', 1);
        self::assertSame(1, $position);
    }

    public function testScrollToTakesAScrollInfoWithoutLosingIt(): void
    {
        $view = new GtkListView(self::selection('a', 'b', 'c', 'd'), self::labelFactory());
        $this->realize($view);

        $info = new GtkScrollInfo();
        $info->set_enable_horizontal(false);
        self::assertFalse($info->get_enable_horizontal());
        self::assertTrue($info->get_enable_vertical());

        // GTK takes the scroll info over (transfer full); the handle keeps its own reference,
        // so using it afterwards must not touch freed memory.
        $view->scroll_to(3, GtkListScrollFlags::FOCUS, $info);
        $view->scroll_to(0, GtkListScrollFlags::NONE, null);
        self::assertFalse($info->get_enable_horizontal(), 'the handle still owns its value');
    }

    public function testGridViewArrangesTheSameModelInColumns(): void
    {
        $selection = self::selection('a', 'b', 'c', 'd', 'e', 'f');
        $grid = new GtkGridView($selection, self::labelFactory());
        $grid->set_min_columns(2);
        $grid->set_max_columns(3);
        self::assertSame(2, $grid->get_min_columns());
        self::assertSame(3, $grid->get_max_columns());
        $grid->set_enable_rubberband(true);
        self::assertTrue($grid->get_enable_rubberband());

        $this->realize($grid);
        self::assertSame($selection, $grid->get_model());
    }

    public function testColumnViewHoldsItsColumns(): void
    {
        $view = new GtkColumnView(self::selection('a', 'b'));
        $first = new GtkColumnViewColumn('First', self::labelFactory());
        $second = new GtkColumnViewColumn('Second');
        $view->append_column($first);
        $view->append_column($second);

        $columns = $view->get_columns();
        self::assertInstanceOf(GListModel::class, $columns);
        self::assertSame(2, $columns->get_n_items());
        self::assertSame($first, $columns->get_item(0));
        self::assertSame($view, $first->get_column_view());

        $inserted = new GtkColumnViewColumn('Middle');
        $view->insert_column(1, $inserted);
        self::assertSame($inserted, $columns->get_item(1));

        $view->remove_column($inserted);
        self::assertSame(2, $columns->get_n_items());
        self::assertNull($inserted->get_column_view(), 'a removed column belongs to no view');

        $view->set_show_column_separators(true);
        self::assertTrue($view->get_show_column_separators());
        $view->set_reorderable(false);
        self::assertFalse($view->get_reorderable());
    }

    public function testColumnCarriesTitleFactoryAndMenu(): void
    {
        $column = new GtkColumnViewColumn();
        self::assertNull($column->get_title());
        self::assertNull($column->get_factory());

        $column->set_title('Name');
        self::assertSame('Name', $column->get_title());
        $factory = self::labelFactory();
        $column->set_factory($factory);
        self::assertSame($factory, $column->get_factory());
        $column->set_id('name');
        self::assertSame('name', $column->get_id());
        $column->set_expand(true);
        self::assertTrue($column->get_expand());
        $column->set_fixed_width(120);
        self::assertSame(120, $column->get_fixed_width());
        $column->set_visible(false);
        self::assertFalse($column->get_visible());

        $menu = new GMenu();
        $column->set_header_menu($menu);
        self::assertSame($menu, $column->get_header_menu());
    }

    public function testSortingByAColumnNeedsASorterOnIt(): void
    {
        $view = new GtkColumnView(self::selection('b', 'a'));
        $column = new GtkColumnViewColumn('Name');
        $view->append_column($column);

        // The view's own sorter is what a GtkSortListModel would follow; it exists as soon as
        // the view does, and reports GtkSorter (GtkColumnViewSorter is GTK-private).
        self::assertInstanceOf(GtkSorter::class, $view->get_sorter());

        self::assertNull($column->get_sorter(), 'a column without a sorter cannot sort');
        $view->sort_by_column($column, GtkSortType::Descending);
        $view->sort_by_column(null, GtkSortType::Ascending);
    }

    /**
     * Issue #58: a list view creates a row widget floating, runs `bind`, and only then inserts
     * the row, so a handle the bind handler takes on the row wraps a widget nobody has sunk yet.
     * wrap() used to sink it: the handle owned the only reference, and dropping it at the end of
     * the handler finalized the row. Now the handle borrows, GTK's reference keeps it held, and
     * the row the handler saw is the one GTK inserted.
     */
    public function testARowReachedFromBindStaysGtks(): void
    {
        $rows = [];
        $factory = new GtkSignalListItemFactory();
        $factory->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
            $item->set_child(new GtkLabel());
        });
        $factory->connect('bind', function (GtkSignalListItemFactory $f, GtkListItem $item) use (&$rows): void {
            $row = $item->get_child()?->get_parent();
            if ($row !== null) {
                $rows[] = \WeakReference::create($row);
            }
        });
        $view = new GtkListView(self::selection('a', 'b', 'c'), $factory);
        $this->realize($view);

        self::assertNotEmpty($rows, 'bind reached the rows');
        foreach ($rows as $weak) {
            $row = $weak->get();
            self::assertNotNull($row, 'the handle was the row\'s only reference');
            self::assertSame($view, $row->get_parent());
        }
    }

    /**
     * The shape the issue was found in: a sorted GtkColumnView re-creating its rows on every sort,
     * a bind handler that walks from the cell's child to the row. GTK failed with
     * `gtk_widget_insert_after: assertion 'GTK_IS_WIDGET (widget)' failed` and friends, which
     * GtkTestCase fails on.
     */
    public function testABindHandlerMayReachTheRowGtkHasNotInsertedYet(): void
    {
        $rows = [];
        for ($i = 0; $i < 300; $i++) {
            $rows[] = sprintf('row %03d', $i);
        }
        $view = new GtkColumnView();
        $sorted = new GtkSortListModel(new GtkStringList($rows), $view->get_sorter());
        $view->set_model(new GtkSingleSelection($sorted));

        $reached = 0;
        $columns = [];
        for ($c = 0; $c < 8; $c++) {
            $factory = new GtkSignalListItemFactory();
            $factory->connect('setup', function (GtkSignalListItemFactory $f, GtkListItem $item): void {
                $item->set_child(new GtkLabel());
            });
            $factory->connect('bind', function (GtkSignalListItemFactory $f, GtkListItem $item) use (&$reached): void {
                $row = $item->get_child()?->get_parent()?->get_parent();  // label -> cell -> row
                if ($row !== null) {
                    $reached++;
                }
            });
            $column = new GtkColumnViewColumn("Column $c", $factory);
            $column->set_sorter(new GtkCustomSorter(
                fn(GtkStringObject $a, GtkStringObject $b): int => strcmp($a->get_string(), $b->get_string()),
            ));
            $view->append_column($column);
            $columns[] = $column;
        }

        $win = $this->window();
        $win->set_default_size(800, 600);
        $win->set_child($view);
        $win->present();
        foreach ([GtkSortType::Descending, GtkSortType::Ascending, GtkSortType::Descending] as $i => $order) {
            $view->sort_by_column($columns[$i], $order);
            for ($n = 0; $n < 40; $n++) {
                GLib::main_context_iteration(false);
            }
        }

        self::assertGreaterThan(0, $reached, 'the bind handler reached a row widget');
    }
}
