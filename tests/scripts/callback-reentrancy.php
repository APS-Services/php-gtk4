<?php

/**
 * A sort, filter, create or foreach callback that changes what GTK is iterating for it - by a
 * method, a property write or a hand-emitted change signal: the change has to
 * be refused with a LogicException, which goes to the exception handler like any throw from a
 * callback, and the process has to go on. Each case ended it before (a SIGSEGV, or GTK aborting
 * on its own assertion), hence one fresh process per case. Run by CallbackReentrancyTest as
 * `callback-reentrancy.php <case>`; prints each reported throwable and `survived` at the end.
 */

declare(strict_types=1);

use Gtk4\GListModel;
use Gtk4\GObject;
use Gtk4\Gtk;
use Gtk4\GtkCustomFilter;
use Gtk4\GtkCustomSorter;
use Gtk4\GtkFileFilter;
use Gtk4\GtkFilterListModel;
use Gtk4\GtkFlowBox;
use Gtk4\GtkFlowBoxChild;
use Gtk4\GtkLabel;
use Gtk4\GtkListBox;
use Gtk4\GtkListBoxRow;
use Gtk4\GtkSelectionMode;
use Gtk4\GtkSorterChange;
use Gtk4\GtkSortListModel;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkTreeListModel;
use Gtk4\GtkTreeListRow;
use Gtk4\GtkWidget;
use PhpGtk4\Tests\Subclass\ArrayModel;
use PhpGtk4\Tests\Subclass\ChangingSorter;
use PhpGtk4\Tests\Subclass\SplicingFilter;

require_once __DIR__ . '/../Subclass/ArrayModel.php';
require_once __DIR__ . '/../Subclass/ChangingSorter.php';
require_once __DIR__ . '/../Subclass/SplicingFilter.php';

if (!Gtk::init()) {
    exit(77);
}
Gtk::set_exception_handler(static function (Throwable $e): void {
    echo $e::class, ': ', $e->getMessage(), "\n";
});

// one string item per number, 1..$n
$strings = static fn(int $n): array => array_map(strval(...), range(1, $n));
// five rows (or children) for a box
$fill = static function (GtkListBox|GtkFlowBox $box): void {
    for ($i = 0; $i < 5; $i++) {
        $box->append(new GtkLabel("row $i"));
    }
};

switch ($argv[1] ?? '') {
    case 'list-box-sort':
        $box = new GtkListBox();
        $fill($box);
        $box->set_sort_func(function (GtkListBoxRow $a, GtkListBoxRow $b) use ($box): int {
            $box->remove_all();
            return 0;
        });
        $box->invalidate_sort();
        break;
    case 'list-box-filter':
        $box = new GtkListBox();
        $fill($box);
        $box->set_filter_func(function (GtkListBoxRow $row) use ($box): bool {
            $box->remove_all();
            return true;
        });
        $box->invalidate_filter();
        break;
    case 'list-box-header':
        $box = new GtkListBox();
        $fill($box);
        $box->set_header_func(function (GtkListBoxRow $row, ?GtkListBoxRow $before) use ($box): void {
            $box->remove_all();
        });
        $box->invalidate_headers();
        break;
    case 'list-box-selected-foreach':
        $box = new GtkListBox();
        $fill($box);
        $box->set_selection_mode(GtkSelectionMode::Multiple);
        $box->select_all();
        $box->selected_foreach(function (GtkListBox $b, GtkListBoxRow $row) use ($box): void {
            $box->remove_all();
        });
        break;
    case 'list-box-bound-model':
        $model = new GtkStringList($strings(4));
        $box = new GtkListBox();
        $box->bind_model($model, function (GObject $item) use ($model): GtkWidget {
            $model->remove(0);
            return new GtkLabel($item instanceof GtkStringObject ? $item->get_string() : '');
        });
        break;
    case 'flow-box-sort':
        $box = new GtkFlowBox();
        $fill($box);
        $box->set_sort_func(function (GObject $a, GObject $b) use ($box): int {
            $box->remove_all();
            return 0;
        });
        $box->invalidate_sort();
        break;
    case 'flow-box-filter':
        $box = new GtkFlowBox();
        $fill($box);
        $box->set_filter_func(function (GObject $child) use ($box): bool {
            $box->remove_all();
            return true;
        });
        $box->invalidate_filter();
        break;
    case 'custom-filter-model':
        $model = new GtkStringList($strings(6));
        $filter = new GtkCustomFilter(function (GObject $item) use ($model): bool {
            $model->splice(0, 2, ['x']);
            return true;
        });
        $filtered = new GtkFilterListModel($model, $filter);
        echo $filtered->get_n_items(), " items\n";
        break;
    case 'custom-filter-filter-model':
        $filtered = new GtkFilterListModel(null, null);
        $filtered->set_filter(new GtkCustomFilter(function (GObject $item) use ($filtered): bool {
            $filtered->set_filter(null);
            return true;
        }));
        $filtered->set_model(new GtkStringList($strings(50)));
        echo $filtered->get_n_items(), " items\n";
        break;
    case 'custom-sorter-incremental':
        $model = new GtkStringList($strings(3000));
        $sorter = new GtkCustomSorter(function (GObject $a, GObject $b) use ($model): int {
            static $tried = false;
            if (!$tried) {
                $tried = true;
                $model->remove(0);
            }
            return 0;
        });
        $sorted = new GtkSortListModel($model, null);
        $sorted->set_incremental(true);
        $sorted->set_sorter($sorter);
        for ($i = 0; $i < 50; $i++) {
            \Gtk4\GLib::main_context_iteration(false);
        }
        echo $sorted->get_n_items(), " items\n";
        break;
    case 'custom-sorter-itself':
        $sorter = new GtkCustomSorter(null);
        $sorter->set_sort_func(function (GObject $a, GObject $b) use ($sorter): int {
            static $tried = false;
            if (!$tried) {
                $tried = true;
                $sorter->changed(GtkSorterChange::Different);
            }
            return 0;
        });
        $sorted = new GtkSortListModel(new GtkStringList($strings(200)), $sorter);
        echo $sorted->get_n_items(), " items\n";
        break;
    case 'custom-sorter-emit-changed':
        $sorter = new GtkCustomSorter(null);
        $sorter->set_sort_func(function (GObject $a, GObject $b) use ($sorter): int {
            static $tried = false;
            if (!$tried) {
                $tried = true;
                $sorter->emit('changed', GtkSorterChange::Different);
            }
            return 0;
        });
        $sorted = new GtkSortListModel(new GtkStringList($strings(200)), $sorter);
        echo $sorted->get_n_items(), " items\n";
        break;
    case 'filter-subclass-model':
        $filter = new SplicingFilter();
        $filter->list = new GtkStringList($strings(6));
        $filtered = new GtkFilterListModel($filter->list, $filter);
        echo $filtered->get_n_items(), " items\n";
        break;
    case 'sorter-subclass-itself':
        $sorted = new GtkSortListModel(new GtkStringList($strings(200)), new ChangingSorter());
        echo $sorted->get_n_items(), " items\n";
        break;
    case 'file-filter-in-a-filter':
        $fileFilter = new GtkFileFilter();
        $watching = new GtkFilterListModel(new GtkStringList([]), $fileFilter);
        $filtered = new GtkFilterListModel(
            new GtkStringList($strings(6)),
            new GtkCustomFilter(function (GObject $item) use ($fileFilter): bool {
                $fileFilter->add_pattern('*.txt');
                return true;
            }),
        );
        echo $filtered->get_n_items(), ' items, ', $watching->get_n_items(), " watched\n";
        break;
    case 'list-box-row-changed':
        $box = new GtkListBox();
        $fill($box);
        $box->set_sort_func(function (GtkListBoxRow $a, GtkListBoxRow $b): int {
            $a->changed();
            return 0;
        });
        $box->invalidate_sort();
        break;
    case 'flow-box-child-changed':
        $box = new GtkFlowBox();
        $fill($box);
        $box->set_sort_func(function (GtkFlowBoxChild $a, GtkFlowBoxChild $b): int {
            $a->changed();
            return 0;
        });
        $box->invalidate_sort();
        break;
    case 'tree-list-model':
        $root = new GtkStringList($strings(3));
        $tree = new GtkTreeListModel($root, false, true, function (GObject $item) use ($root): null {
            $root->remove(0);
            return null;
        });
        echo $tree->get_n_items(), " items\n";
        break;
    case 'flow-box-bound-model':
        $model = new GtkStringList($strings(4));
        $box = new GtkFlowBox();
        $box->bind_model($model, function (GObject $item) use ($model): GtkWidget {
            $model->remove(0);
            return new GtkLabel($item instanceof GtkStringObject ? $item->get_string() : '');
        });
        break;
    case 'sort-model-property':
        $sorted = new GtkSortListModel(null, null);
        $sorted->set_sorter(new GtkCustomSorter(function (GObject $a, GObject $b) use ($sorted): int {
            $sorted->sorter = null;
            return 0;
        }));
        $sorted->set_model(new GtkStringList($strings(50)));
        echo $sorted->get_n_items(), " items\n";
        break;
    case 'php-model-emit':
        $model = new ArrayModel();
        $model->push('a');
        $model->push('b');
        $filtered = new GtkFilterListModel($model, new GtkCustomFilter(function (GObject $item) use ($model): bool {
            $model->push('c');
            return true;
        }));
        echo $filtered->get_n_items(), " items\n";
        break;
    case 'tree-row-expanded-by-filter':
        $tree = new GtkTreeListModel(new GtkStringList(['a', 'b']), false, false, function (GObject $item): GListModel {
            return new GtkStringList(['child']);
        });
        $filtered = new GtkFilterListModel($tree, new GtkCustomFilter(function (GObject $row): bool {
            if ($row instanceof GtkTreeListRow) {
                $row->set_expanded(true);
            }
            return true;
        }));
        echo $filtered->get_n_items(), " items\n";
        break;
    case 'list-box-emptied-by-the-handler':
        // the filter func throws; the exception handler runs while GTK still filters the box
        $box = new GtkListBox();
        $fill($box);
        Gtk::set_exception_handler(static function (Throwable $e) use ($box): void {
            echo $e::class, ': ', $e->getMessage(), "\n";
            if ($e instanceof RuntimeException) {
                try {
                    $box->remove_all();
                } catch (LogicException $refused) {
                    echo $refused::class, ': ', $refused->getMessage(), "\n";
                }
            }
        });
        $box->set_filter_func(function (GtkListBoxRow $row): bool {
            throw new RuntimeException('filter failed');
        });
        $box->invalidate_filter();
        break;
    case 'list-box-emptied-by-a-destructor':
        // the filter func's answer is an object whose destructor runs when the trampoline drops it
        $box = new GtkListBox();
        $fill($box);
        $box->set_filter_func(static fn(GtkListBoxRow $row): object => new class ($box) {
            public function __construct(private readonly GtkListBox $box) {}

            public function __destruct()
            {
                try {
                    $this->box->remove_all();
                } catch (LogicException $e) {
                    echo $e::class, ': ', $e->getMessage(), "\n";
                }
            }
        });
        $box->invalidate_filter();
        break;
    case 'filter-model-built-by-a-create-func':
        // the create func builds a list and a filter model over it, whose filter changes the list
        $tree = new GtkTreeListModel(new GtkStringList(['a']), false, true, function (GObject $item): GListModel {
            $list = new GtkStringList(['x', 'y', 'z']);
            return new GtkFilterListModel($list, new GtkCustomFilter(function (GObject $i) use ($list): bool {
                $list->remove(0);
                return true;
            }));
        });
        echo $tree->get_n_items(), " items\n";
        break;
    case 'list-box-sort-resuming-a-fiber':
        // another box's sort func is suspended in a fiber; resumed here, it ends before this one
        $other = new GtkListBox();
        $fill($other);
        $fiber = new Fiber(static function () use ($other): void {
            $calls = 0;
            $other->set_sort_func(static function () use (&$calls): int {
                if ($calls++ === 0) {
                    Fiber::suspend();
                }
                return 0;
            });
        });
        $fiber->start();
        $box = new GtkListBox();
        $fill($box);
        $box->set_sort_func(static function () use ($box, $fiber): int {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            $box->remove_all();
            return 0;
        });
        break;
    default:
        fwrite(STDERR, "unknown case\n");
        exit(2);
}
echo "survived\n";
