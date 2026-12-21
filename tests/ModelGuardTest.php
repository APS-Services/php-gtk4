<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\GListStore;
use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\Gtk;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextView;
use Gtk4\PhpValue;
use PhpGtk4\Tests\Subclass\ArrayModel;
use PhpGtk4\Tests\Subclass\ClaimingMenu;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A model handed what is not its own or what contradicts it: a GtkTextMark of another buffer
 * (deleting or moving it unlinked it from the wrong tree, and freeing the other buffer aborted),
 * a GMenu that contains itself (a GtkPopoverMenu showing it recursed until SIGSEGV or aborted in
 * GTK's menu tracker) or is asked for an item it does not store, an items-changed with counts the
 * model does not have (a GtkListView read past its rows, SIGSEGV, or aborted). The refusals run in a
 * child process (tests/scripts/model-guard.php) with a deadline, so a build without them fails the
 * case instead of the suite. What is the model's own still works.
 */
final class ModelGuardTest extends GtkTestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function refusals(): iterable
    {
        $mark = 'ValueError: Gtk4\GtkText%s::%s(): Argument #1 ($mark) is not a mark in this %s';
        yield 'a mark of another buffer, or of none' => ['text-marks', [
            sprintf($mark, 'Buffer', 'delete_mark', 'buffer'),
            sprintf($mark, 'Buffer', 'move_mark', 'buffer'),
            sprintf($mark, 'View', 'move_mark_onscreen', 'view\'s buffer'),
            sprintf($mark, 'View', 'scroll_mark_onscreen', 'view\'s buffer'),
            sprintf($mark, 'View', 'scroll_to_mark', 'view\'s buffer'),
            sprintf($mark, 'Buffer', 'move_mark', 'buffer'),
        ]];
        $menu = 'ValueError: Gtk4\GMenu::%s(): Argument #%d ($%s) must not be this menu or contain it';
        $item = 'ValueError: Gtk4\GMenu::%s(): Argument #%d ($item) must not link to this menu or a menu containing it';
        yield 'a menu inside itself' => ['menu-self', [
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            sprintf($menu, 'prepend_submenu', 2, 'submenu'),
            sprintf($menu, 'insert_submenu', 3, 'submenu'),
            sprintf($menu, 'append_section', 2, 'section'),
            sprintf($menu, 'prepend_section', 2, 'section'),
            sprintf($menu, 'insert_section', 3, 'section'),
            sprintf($item, 'append_item', 1),
            sprintf($item, 'prepend_item', 1),
            sprintf($item, 'insert_item', 2),
        ]];
        yield 'a menu inside a menu it contains' => ['menu-through-another', [
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            sprintf($menu, 'append_section', 2, 'section'),
            sprintf($item, 'append_item', 1),
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            sprintf($item, 'append_item', 1),
        ]];
        yield 'a menu whose own get_item_link() answers the menu it is put in' => ['menu-linking-back', [
            sprintf($menu, 'append_section', 2, 'section'),
        ]];
        $stored = 'ValueError: Gtk4\GMenuModel::%s(): Argument #1 ($item_index) must be between 0 and 41, 42 given';
        yield 'a menu that claims more items than it has' => ['menu-claiming-items', [
            'ACCEPTED',
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            sprintf($stored, 'get_item_link'),
            sprintf($stored, 'get_item_attribute_value'),
            'ValueError: Gtk4\GMenu::remove(): Argument #1 ($position) must be the position of an item',
        ]];
        $native = 'ValueError: Gtk4\GMenuModel::vfunc_get_item_%s(): Argument #1 ($item_index) must be the position '
            . 'of an item the menu stores (parent::vfunc_get_n_items())';
        yield 'a menu that claims more items and asks GMenu for their links' => ['menu-claiming-parent-links', [
            sprintf($native, 'link'),
            sprintf($native, 'link'),
            sprintf($native, 'attribute_value'),
        ]];
        $past = 'ValueError: Gtk4\%s::items_changed(): Argument #3 ($added) plus $position must not pass the end '
            . 'of the model (get_n_items())';
        $unchanged = 'ValueError: Gtk4\%s::items_changed(): Argument #2 ($removed) must equal $added: this model '
            . 'announces its own changes, only an unchanged range can be re-announced';
        yield 'items added past the end of a store' => ['store-items-changed', [
            sprintf($past, 'GListStore'),
            sprintf($past, 'GListStore'),
            sprintf($unchanged, 'GListStore'),
        ]];
        yield 'items removed from a store that still has them' => ['store-items-removed', [
            sprintf($unchanged, 'GListStore'),
            'ACCEPTED',
        ]];
        yield 'a string list changed by announcement only' => ['strings-items-changed', [
            sprintf($past, 'GtkStringList'),
            sprintf($unchanged, 'GtkStringList'),
        ]];
        $emitPast = 'ValueError: Gtk4\GObject::emit(): Argument #4 plus argument #2 (the position) must not pass '
            . 'the end of the model (%d items)';
        yield 'items-changed emitted on a store' => ['emit-items-changed', [
            sprintf($emitPast, 0),
            'ValueError: Gtk4\GObject::emit(): Argument #3 must equal argument #4 (the added count): this model '
                . 'announces its own changes, only an unchanged range can be re-announced',
        ]];
        yield 'items-changed emitted on a model PHP implements' => ['php-model-items-changed', [
            sprintf($emitPast, 0),
        ]];
        $menuPast = 'ValueError: Gtk4\GMenuModel::items_changed(): Argument #3 ($added) must not be negative, and '
            . '$position plus it must not pass the end of the menu (get_n_items())';
        yield 'a shown menu changed by announcement only' => ['menu-items-changed', [
            'ValueError: Gtk4\GMenuModel::items_changed(): Argument #2 ($removed) must equal $added: this menu '
                . 'announces its own changes, only an unchanged range can be re-announced',
            $menuPast,
            'ValueError: Gtk4\GMenuModel::items_changed(): Argument #1 ($position) must be a position in the menu, '
                . 'from 0 to get_n_items()',
            'ValueError: Gtk4\GObject::emit(): Argument #2 must not be negative',
            'ValueError: Gtk4\GObject::emit(): Argument #3 must equal argument #4 (the added count): this model '
                . 'announces its own changes, only an unchanged range can be re-announced',
            sprintf($emitPast, 1),
            'ValueError: Gtk4\GMenuModel::items_changed(): Argument #2 ($removed) must not be negative',
        ]];
    }

    /** @param list<string> $expected */
    #[DataProvider('refusals')]
    public function testWhatIsNotTheModelsOwnIsRefused(string $case, array $expected): void
    {
        self::assertSame([...$expected, 'done'], $this->runCase($case));
    }

    public function testTheBuffersOwnMarksStillMove(): void
    {
        $buffer = new GtkTextBuffer(null);
        $buffer->set_text('abc', -1);
        $mark = $buffer->create_mark('m', $buffer->get_start_iter(), true);
        $buffer->move_mark($mark, $buffer->get_end_iter());
        self::assertSame(3, $buffer->get_iter_at_mark($mark)->get_offset());
        $view = new GtkTextView();
        $view->set_buffer($buffer);
        $view->scroll_mark_onscreen($mark);
        $buffer->delete_mark($mark);
        self::assertTrue($mark->get_deleted());
    }

    public function testAMenuMayHoldTheSameMenuTwiceAndBeHeldItself(): void
    {
        $shared = new GMenu();
        $shared->append('a', 'app.a');
        $menu = new GMenu();
        $menu->append_submenu('one', $shared);
        $menu->append_section(null, $shared);
        $menu->append_item(GMenuItem::new_submenu('two', $shared));
        $top = new GMenu();
        $top->append_submenu('menu', $menu);
        $top->insert_section(0, null, $shared);

        self::assertSame(3, $menu->get_n_items());
        self::assertSame($shared, $menu->get_item_link(2, 'submenu'));
        self::assertSame(2, $top->get_n_items());
    }

    public function testATrueAnnouncementStillGoesThrough(): void
    {
        $store = new GListStore(PhpValue::class);
        $store->append(new PhpValue('a'));
        $store->append(new PhpValue('b'));
        $seen = [];
        $store->connect('items-changed', function (GListStore $s, int ...$counts) use (&$seen): void {
            $seen[] = $counts;
        });
        $store->items_changed(1, 1, 1);   // the row is the same, its display may have changed
        $store->emit('items-changed', 0, 2, 2);

        $model = new ArrayModel();
        $model->connect('items-changed', function (ArrayModel $m, int ...$counts) use (&$seen): void {
            $seen[] = $counts;
        });
        $model->push('x');   // emits (0, 0, 1)

        $menu = new GMenu();
        $menu->append('a', 'app.a');
        $menu->connect('items-changed', function (GMenu $m, int ...$counts) use (&$seen): void {
            $seen[] = $counts;
        });
        $menu->items_changed(0, 1, 1);
        $menu->items_changed(1, 0, 0);   // nothing, at the end
        $claiming = new ClaimingMenu();   // answers its count itself, so it announces real changes
        $claiming->connect('items-changed', function (GMenu $m, int ...$counts) use (&$seen): void {
            $seen[] = $counts;
        });
        $claiming->items_changed(0, 2, 0);
        $claiming->emit('items-changed', 0, 0, 3);

        self::assertSame([[1, 1, 1], [0, 2, 2], [0, 0, 1], [0, 1, 1], [1, 0, 0], [0, 2, 0], [0, 0, 3]], $seen);
    }

    /** In Rethrow mode an answer PHP gives that throws refuses the call: that exception is the answer. */
    public function testAThrowingPhpAnswerRefusesTheCall(): void
    {
        // Two menus of one class whose links throw, three items each, as sections of a plain menu:
        // the walk asks the first one it reaches for its count and its first link, which throws,
        // and nothing more of either menu.
        $throwing = function (): GMenu {
            $links = new class extends GMenu {
                public static ?int $asked = null;

                public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
                {
                    if (self::$asked === null) {
                        return null;  // still being built: the walk of append_section() below asks too
                    }
                    self::$asked++;
                    throw new \RuntimeException("no $link");
                }

                public function vfunc_get_n_items(): int
                {
                    if (self::$asked !== null) {
                        self::$asked++;
                    }
                    return parent::vfunc_get_n_items();
                }
            };
            foreach (['a', 'b', 'c'] as $name) {
                $links->append($name, "app.$name");
            }
            return $links;
        };
        $first = $throwing();
        $front = new GMenu();
        $front->append_section(null, $first);
        $front->append_section(null, $throwing());
        $first::$asked = 0;
        $count = new class extends GMenu {
            public function vfunc_get_n_items(): int
            {
                throw new \RuntimeException('no count');
            }
        };
        $menu = new GMenu();
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $thrown = [];
            $calls = [
                fn() => $menu->append_section(null, $front),
                fn() => $count->items_changed(0, 0, 0),
                fn() => $count->emit('items-changed', 0, 0, 0),
            ];
            foreach ($calls as $call) {
                try {
                    $call();
                    $thrown[] = 'ACCEPTED';
                } catch (\RuntimeException $e) {
                    $thrown[] = $e->getMessage() . ($e->getPrevious() === null ? '' : ' after another');
                }
            }
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }

        self::assertSame(['no section', 'no count', 'no count'], $thrown);
        self::assertSame(0, $menu->get_n_items());
        self::assertSame(2, $first::$asked);
    }

    /**
     * The lines tests/scripts/model-guard.php printed for `$case`, in a process of its own that
     * has 30 seconds: a refusal that is missing ends it, and that fails this case only.
     *
     * @return list<string>
     */
    private function runCase(string $case): array
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // a file, not a pipe: a read from a pipe blocks on Windows whatever the stream is told
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-model');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                __DIR__ . '/scripts/model-guard.php', $case],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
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

        self::assertFalse($status['running'], "the process never ended:\n$out");
        if ($status['exitcode'] === 77) {
            self::markTestSkipped('no display');
        }
        self::assertSame(0, $status['exitcode'], "the process ended with {$status['exitcode']}"
            . ($status['signaled'] ? " (signal {$status['termsig']})" : '') . ":\n$out");
        return explode("\n", trim($out));
    }
}
