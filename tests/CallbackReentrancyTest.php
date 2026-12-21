<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GListModel;
use Gtk4\GListStore;
use Gtk4\GObject;
use Gtk4\GtkCustomFilter;
use Gtk4\GtkCustomSorter;
use Gtk4\GtkFilterListModel;
use Gtk4\GtkLabel;
use Gtk4\GtkListBox;
use Gtk4\GtkListBoxRow;
use Gtk4\GtkSelectionMode;
use Gtk4\GtkSortListModel;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkTreeListModel;
use Gtk4\PangoFontDescription;
use Gtk4\PhpValue;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A sort, filter, create or foreach callback runs while GTK iterates its object and the list models
 * under it (core/callback: callback_allows_change(), ITERATED_BY_CALLBACKS in gen/gir/config.php).
 * Changing them from inside the callback - by a method, a property write or a hand-emitted change
 * signal - ended the process (a SIGSEGV, or GTK aborting on its own assertion), so each such case
 * runs in a fresh process (tests/scripts/callback-reentrancy.php) and has to come back as a
 * LogicException. What a callback may still do, and that nothing stays refused after it, runs here.
 */
final class CallbackReentrancyTest extends GtkTestCase
{
    /** @return iterable<string, array{string, string, string}> case, the change refused, the class named */
    public static function changesDuringTheCallback(): iterable
    {
        yield 'a list box emptied by its sort func' => ['list-box-sort', 'remove_all()', 'GtkListBox'];
        yield 'a list box emptied by its filter func' => ['list-box-filter', 'remove_all()', 'GtkListBox'];
        yield 'a list box emptied by its header func' => ['list-box-header', 'remove_all()', 'GtkListBox'];
        yield 'a list box emptied by selected_foreach()' => ['list-box-selected-foreach', 'remove_all()', 'GtkListBox'];
        yield 'a bound model changed by the create func' => ['list-box-bound-model', 'remove()', 'GtkStringList'];
        yield 'a flow box emptied by its sort func' => ['flow-box-sort', 'remove_all()', 'GtkFlowBox'];
        yield 'a flow box emptied by its filter func' => ['flow-box-filter', 'remove_all()', 'GtkFlowBox'];
        yield 'a row re-sorted by its box\'s sort func' => ['list-box-row-changed', 'changed()', 'GtkListBox'];
        yield 'a child re-sorted by its box\'s sort func' => ['flow-box-child-changed', 'changed()', 'GtkFlowBox'];
        yield 'a model spliced by a custom filter' => ['custom-filter-model', 'splice()', 'GtkStringList'];
        yield 'a filter model losing its filter in it' => [
            'custom-filter-filter-model', 'set_filter()', 'GtkFilterListModel',
        ];
        yield 'a model shrunk by an incremental sort' => ['custom-sorter-incremental', 'remove()', 'GtkStringList'];
        yield 'a sorter that changes itself' => ['custom-sorter-itself', 'changed()', 'GtkCustomSorter'];
        yield 'a sorter that emits its own changed' => ['custom-sorter-emit-changed', 'emit()', 'GtkCustomSorter'];
        yield 'a model spliced by a PHP filter' => ['filter-subclass-model', 'splice()', 'GtkStringList'];
        yield 'a file filter changed by another filter' => [
            'file-filter-in-a-filter', 'add_pattern()', 'GtkFileFilter',
        ];
        yield 'a PHP sorter that changes itself' => [
            'sorter-subclass-itself', 'changed()', 'Php__PhpGtk4__Tests__Subclass__ChangingSorter',
        ];
        yield 'a root shrunk by the tree\'s create func' => ['tree-list-model', 'remove()', 'GtkStringList'];
        yield 'a bound model changed by a flow box' => ['flow-box-bound-model', 'remove()', 'GtkStringList'];
        yield 'a sorter dropped by a property write' => [
            'sort-model-property', 'Gtk4\\GtkSortListModel::$sorter', 'GtkSortListModel',
        ];
        yield 'a tree row expanded by a filter over it' => [
            'tree-row-expanded-by-filter', 'set_expanded()', 'GtkTreeListRow',
        ];
        yield 'a box emptied by the exception handler of its filter func' => [
            'list-box-emptied-by-the-handler', 'remove_all()', 'GtkListBox',
        ];
        yield 'a box emptied by the destructor of its filter func\'s answer' => [
            'list-box-emptied-by-a-destructor', 'remove_all()', 'GtkListBox',
        ];
        yield 'a list changed by the filter of a model a create func built over it' => [
            'filter-model-built-by-a-create-func', 'remove()', 'GtkStringList',
        ];
        yield 'a box emptied after another sort func\'s fiber ended in its own' => [
            'list-box-sort-resuming-a-fiber', 'remove_all()', 'GtkListBox',
        ];
        yield 'a PHP model emitting its own change' => [
            'php-model-emit', 'emit()', 'Php__PhpGtk4__Tests__Subclass__ArrayModel',
        ];
    }

    #[DataProvider('changesDuringTheCallback')]
    public function testAChangeToWhatTheCallbackIteratesIsRefused(string $case, string $change, string $class): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // a file, not a pipe: a read from a pipe blocks on Windows whatever the stream is told
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-reentrancy');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                __DIR__ . '/scripts/callback-reentrancy.php', $case],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 30.0;
        do {
            usleep(20_000);
            $status = proc_get_status($child);
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($child, 9);
        }
        proc_close($child);
        $out = (string) file_get_contents($log);
        unlink($log);

        if ($status['exitcode'] === 77) {
            self::markTestSkipped('no display');
        }
        self::assertSame(0, $status['exitcode'], "the process did not end normally:\n$out");
        self::assertMatchesRegularExpression(
            '/^LogicException: ' . preg_quote($change, '/') . ': GTK (is|may be) iterating this '
            . preg_quote($class, '/') . ' for the callback of /m',
            $out,
        );
        self::assertStringContainsString('survived', $out);
        self::assertDoesNotMatchRegularExpression('/^(PHP )?(Warning|Notice|Fatal error):/m', $out, 'GTK never saw it');
    }

    /** GTK is still sorting the box while the fiber of its sort func is suspended, and only then. */
    public function testABoxStaysBusyWhileItsCallbackIsSuspended(): void
    {
        $box = new GtkListBox();
        $box->append(new GtkLabel('a'));
        $box->append(new GtkLabel('b'));
        $sorts = static function () use ($box): void {
            $box->set_sort_func(static function (): int {
                \Fiber::suspend();
                return 0;
            });
        };
        $fiber = new \Fiber($sorts);
        $fiber->start();
        try {
            $box->remove_all();
            self::fail('GTK is sorting the box');
        } catch (\LogicException $e) {
            self::assertStringContainsString('GTK is iterating this GtkListBox', $e->getMessage());
        }
        while ($fiber->isSuspended()) {
            $fiber->resume();
        }
        // one that is dropped instead unwinds, and frees the box as well
        $fiber = new \Fiber($sorts);
        $fiber->start();
        unset($fiber);
        $box->remove_all();
        self::assertNull($box->get_row_at_index(0));
    }

    public function testACreateFuncFillsTheModelsItBuilds(): void
    {
        $sorter = new GtkCustomSorter(fn(GObject $a, GObject $b): int => 0);
        $create = function (GObject $item) use ($sorter): ?GListModel {
            if (!$item instanceof GtkStringObject || $item->get_string() !== 'a') {
                return null;
            }
            // built here, so GTK iterates none of it yet: wrapped first and filled after
            $children = new GListStore(GtkStringObject::class);
            $sorted = new GtkSortListModel($children, null);
            $children->append(new GtkStringObject('a1'));
            $sorted->set_sorter($sorter);
            $children->append(new GtkStringObject('a2'));
            return $sorted;
        };
        $tree = new GtkTreeListModel(new GtkStringList(['a']), true, true, $create);

        self::assertSame(3, $tree->get_n_items());
    }

    public function testAModelNothingListensToIsFreeInsideAFilter(): void
    {
        $seen = new GListStore(PhpValue::class);
        $filtered = new GtkFilterListModel(
            new GtkStringList(['a', 'b', 'c']),
            new GtkCustomFilter(function (GObject $item) use ($seen): bool {
                $seen->append(new PhpValue($item instanceof GtkStringObject ? $item->get_string() : ''));
                return true;
            }),
        );

        self::assertSame(3, $filtered->get_n_items());
        self::assertSame(3, $seen->get_n_items());
    }

    public function testABoxWithoutAModelLeavesOtherModelsFree(): void
    {
        $box = new GtkListBox();
        $box->set_selection_mode(GtkSelectionMode::Multiple);
        $box->append(new GtkLabel('a'));
        $box->append(new GtkLabel('b'));
        $box->select_all();
        // a store another view shows: GTK iterates only the box's own rows here
        $picked = new GtkStringList([]);
        $shown = new GtkFilterListModel($picked, null);
        $other = new GtkListBox();
        $other->append(new GtkLabel('c'));
        $box->selected_foreach(function (GtkListBox $b, GtkListBoxRow $row) use ($picked, $other): void {
            $picked->append((string) $row->get_index());
            $other->get_row_at_index(0)?->changed();
        });

        self::assertSame(2, $shown->get_n_items());
    }

    public function testNothingStaysRefusedAfterACallbackThrew(): void
    {
        $model = new GtkStringList(['b', 'a']);
        $sorted = new GtkSortListModel($model, null);
        $captured = $this->captureHandlerException(function () use ($sorted): void {
            $sorted->set_sorter(new GtkCustomSorter(function (GObject $a, GObject $b): int {
                throw new \RuntimeException('compare failed');
            }));
        });

        self::assertSame('compare failed', $captured[0] ?? null);
        $sorted->set_sorter(null);
        $model->append('c');
        self::assertSame(3, $sorted->get_n_items());
    }

    /** The filter model listens to the font map, and loading a font from it changes nothing. */
    public function testLoadingFromTheFilteredFontMapIsNotRefused(): void
    {
        $context = new GtkLabel('a')->get_pango_context();
        $map = $context->get_font_map();
        self::assertNotNull($map);
        $loaded = 0;
        $captured = $this->captureHandlerException(function () use ($context, $map, &$loaded): void {
            $loads = new GtkCustomFilter(function (GObject $item) use ($context, $map, &$loaded): bool {
                $map->load_font($context, PangoFontDescription::from_string('Sans 10'));
                $loaded++;
                return true;
            });
            new GtkFilterListModel($map, $loads);
        });

        self::assertNull($captured);
        self::assertGreaterThan(0, $loaded);
    }

    /** What the trampoline's own cleanup throws is reported at once: no later row loses its answer. */
    public function testARefusalInTheAnswersDestructorIsReported(): void
    {
        $box = new GtkListBox();
        foreach (['a', 'b', 'c', 'd'] as $text) {
            $box->append(new GtkLabel($text));
        }
        $calls = 0;
        $captured = $this->captureHandlerException(function () use ($box, &$calls): void {
            $box->set_filter_func(static function (GtkListBoxRow $row) use ($box, &$calls): object {
                $calls++;
                return new class ($box) {
                    public function __construct(private readonly GtkListBox $box) {}

                    public function __destruct()
                    {
                        $this->box->remove_all();
                    }
                };
            });
        });

        self::assertStringContainsString('GtkListBox::set_filter_func', $captured[0] ?? '');
        self::assertSame(4, $calls);
    }

    public function testReadingTheBusyObjectIsNotRefused(): void
    {
        $box = new GtkListBox();
        $box->append(new GtkLabel('b'));
        $box->append(new GtkLabel('a'));
        $model = new GtkStringList(['a', 'b']);
        $read = [];
        $captured = $this->captureHandlerException(function () use ($box, $model, &$read): void {
            $box->set_sort_func(function (GtkListBoxRow $x, GtkListBoxRow $y) use ($box, &$read): int {
                $read[] = $box->get_row_at_index(0) !== null;
                return 0;
            });
            $reader = new GtkCustomFilter(function (GObject $item) use ($model, &$read): bool {
                $read[] = $model->get_n_items() === 2 && $model->get_string(0) === 'a';
                return true;
            });
            $filtered = new GtkFilterListModel($model, $reader);
            $read[] = $filtered->get_n_items() === 2;
        });

        self::assertNull($captured);
        self::assertNotContains(false, $read);
        self::assertGreaterThan(2, count($read));
    }

    public function testTheBoxCanBeChangedOnceTheCallbackReturned(): void
    {
        $box = new GtkListBox();
        $box->append(new GtkLabel('b'));
        $box->append(new GtkLabel('a'));
        $sorted = $this->latch();
        $box->set_sort_func(function (GtkListBoxRow $x, GtkListBoxRow $y) use ($sorted): int {
            $sorted();
            return $x->get_index() <=> $y->get_index();
        });
        $box->invalidate_sort();

        self::assertTrue($this->latched());
        $box->remove_all();
        $box->append(new GtkLabel('c'));

        self::assertNotNull($box->get_row_at_index(0));
        self::assertNull($box->get_row_at_index(1));
    }
}
