<?php

/**
 * Models handed something that does not belong to them, or that contradicts them: a text mark of
 * another buffer, a menu that contains itself or claims items it does not store, an items-changed
 * whose counts the model does not have. Most ended the process (an abort in GTK's text tree or menu
 * tracker, a read past GMenu's item array, a SIGSEGV in a list view) before the binding refused
 * them. Run by ModelGuardTest as `model-guard.php <case>`, one process per case; prints
 * `<exception class>: <message>` per attempt, `ACCEPTED` for one that went through, and then shows
 * or frees what the attempts touched, where the crash used to come.
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GLib;
use Gtk4\GListModel;
use Gtk4\GListStore;
use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\Gtk;
use Gtk4\GtkLabel;
use Gtk4\GtkListItem;
use Gtk4\GtkListView;
use Gtk4\GtkNoSelection;
use Gtk4\GtkPopoverMenu;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkStringList;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextView;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;
use PhpGtk4\Tests\Subclass\ArrayModel;
use PhpGtk4\Tests\Subclass\ClaimingMenu;
use PhpGtk4\Tests\Subclass\LinkingMenu;

require_once __DIR__ . '/../Subclass/ArrayModel.php';
require_once __DIR__ . '/../Subclass/ClaimingMenu.php';
require_once __DIR__ . '/../Subclass/LinkingMenu.php';

if (!Gtk::init()) {
    exit(77);
}

$pump = static function (): void {
    $end = microtime(true) + 0.3;
    while (microtime(true) < $end) {
        GLib::main_context_iteration(false);
        usleep(2000);
    }
};
$windows = [];
$show = static function (GtkWidget $child) use ($pump, &$windows): void {
    $window = new GtkWindow();
    $window->set_child($child);
    $window->present();
    $windows[] = $window;
    $pump();
};
$listView = static function (GListModel $model) use ($show): void {
    $factory = new GtkSignalListItemFactory();
    $factory->connect(
        'setup',
        static fn(GtkSignalListItemFactory $f, GtkListItem $item) => $item->set_child(new GtkLabel('')),
    );
    $show(new GtkListView(new GtkNoSelection($model), $factory));
};

// prints what one attempt came to
$try = static function (Closure $attempt): void {
    try {
        $attempt();
        echo "ACCEPTED\n";
    } catch (Throwable $e) {
        echo $e::class, ': ', $e->getMessage(), "\n";
    }
};
// a menu with one item; shown, it is in a popover, whose menu tracker walks every link
$menu = static function (): GMenu {
    $m = new GMenu();
    $m->append('a', 'app.a');
    return $m;
};
$showMenu = static function (GMenu $m) use ($show): void {
    $show(GtkPopoverMenu::new_from_model($m));  // the popover's menu tracker walks every link at once
};
// a menu that already contains $m
$inner = static function (GMenu $m): GMenu {
    $inner = new GMenu();
    $inner->append_section(null, $m);
    return $inner;
};
// a store of $n labels in a shown list view, which takes the counts it is told as given
$store = static function (int $n) use ($listView): GListStore {
    $s = new GListStore(GtkLabel::class);
    for ($i = 0; $i < $n; $i++) {
        $s->append(new GtkLabel("$i"));
    }
    $listView($s);
    return $s;
};
$storeCase = static function (int $n, Closure ...$attempts) use ($store, $try, $pump): Closure {
    return static function () use ($n, $attempts, $store, $try, $pump): void {
        $s = $store($n);
        foreach ($attempts as $attempt) {
            $try(static fn() => $attempt($s));
        }
        $s->append(new GtkLabel('z'));
        $pump();
    };
};

/** @var array<string, Closure(): void> $cases */
$cases = [
    'text-marks' => static function () use ($try): void {
        $own = new GtkTextBuffer(null);
        $own->set_text('abc', -1);
        $other = new GtkTextBuffer(null);
        $other->set_text('hello world', -1);
        $view = new GtkTextView();
        $view->set_buffer($own);
        $mark = $other->create_mark('m', $other->get_start_iter(), true);
        $try(static fn() => $own->delete_mark($mark));
        $try(static fn() => $own->move_mark($mark, $own->get_end_iter()));
        $try(static fn() => $view->move_mark_onscreen($mark));
        $try(static fn() => $view->scroll_mark_onscreen($mark));
        $try(static fn() => $view->scroll_to_mark($mark, 0.0, false, 0.0, 0.0));
        // a deleted mark is in no buffer
        $try(static function () use ($own): void {
            $own->delete_mark($deleted = $own->create_mark(null, $own->get_start_iter(), true));
            $own->move_mark($deleted, $own->get_start_iter());
        });
        unset($other, $mark);  // the other buffer's tree is freed with it: here it aborted
        gc_collect_cycles();
    },
    'menu-self' => static function () use ($menu, $showMenu, $try): void {
        $m = $menu();
        $try(static fn() => $m->append_submenu('x', $m));
        $try(static fn() => $m->prepend_submenu('x', $m));
        $try(static fn() => $m->insert_submenu(0, 'x', $m));
        $try(static fn() => $m->append_section('x', $m));
        $try(static fn() => $m->prepend_section('x', $m));
        $try(static fn() => $m->insert_section(0, 'x', $m));
        $try(static fn() => $m->append_item(GMenuItem::new_submenu('x', $m)));
        $try(static fn() => $m->prepend_item(GMenuItem::new_section('x', $m)));
        $try(static function () use ($m): void {
            $item = new GMenuItem('x', null);
            $item->set_link('custom', $m);
            $m->insert_item(0, $item);
        });
        $showMenu($m);
    },
    'menu-through-another' => static function () use ($menu, $showMenu, $inner, $try): void {
        $m = $menu();
        $try(static fn() => $m->append_submenu('x', $inner($m)));
        $try(static fn() => $m->append_section('x', $inner($m)));
        $try(static function () use ($m, $inner): void {
            $item = new GMenuItem('x', null);
            $item->set_submenu($inner($m));
            $m->append_item($item);
        });
        $try(static fn() => $m->append_submenu('x', $inner($inner($m))));  // two menus down
        $try(static fn() => $m->append_item(GMenuItem::new_submenu('x', $inner($inner($m)))));
        $showMenu($m);
    },
    // A GMenu subclass that answers get_n_items() for itself (GMenuVfuncTest): its links are
    // walked over the items it stores, not the 42 it claims, which were read past GMenu's array.
    'menu-claiming-items' => static function () use ($menu, $showMenu, $try): void {
        $claims = new ClaimingMenu();
        $claims->append('a', 'app.a');
        $m = $menu();
        $try(static fn() => $m->append_section(null, $claims));
        $try(static fn() => $claims->append_submenu('x', $m));
        // nobody answers for the items GMenu does not store: they are empty, for GTK's tracker too
        $try(static fn() => $claims->get_item_link(42, 'section'));
        $try(static fn() => $claims->get_item_attribute_value(42, 'label', null));
        $try(static fn() => $claims->remove(41));
        $showMenu($claims);
    },
    // ... and one that hands get_item_link() to GMenu's own: the walk asks it for every item
    // claimed, and parent::vfunc_get_item_link() read past GMenu's array for the ones it lacks.
    'menu-claiming-parent-links' => static function () use ($menu, $try): void {
        $claims = new class extends GMenu {
            public function vfunc_get_n_items(): int
            {
                return 42;
            }

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return parent::vfunc_get_item_link($item_index, $link);
            }
        };
        $claims->append('a', 'app.a');
        Gtk::set_exception_mode(ExceptionMode::Rethrow);  // the refusal inside the walk refuses the call
        $try(static fn() => $menu()->append_section(null, $claims));
        Gtk::set_exception_mode(ExceptionMode::Log);
        $try(static fn() => $claims->vfunc_get_item_link(1, 'section'));  // the first item GMenu lacks
        $try(static fn() => $claims->vfunc_get_item_attribute_value(1, 'label', null));
    },
    // A GMenu subclass whose get_item_link() - what GTK's menu tracker asks - answers a menu it
    // does not store: that link is walked too.
    'menu-linking-back' => static function () use ($menu, $showMenu, $try): void {
        $back = new LinkingMenu();
        $back->append('b', 'app.b');
        $m = $menu();
        $back->section = $m;
        $try(static fn() => $m->append_section(null, $back));
        $showMenu($m);
    },
    'store-items-changed' => $storeCase(
        0,
        static fn(GListStore $s) => $s->items_changed(0, 5, 100),
        static fn(GListStore $s) => $s->items_changed(0, 0, 3),
        static fn(GListStore $s) => $s->items_changed(0, 5, 0),
    ),
    'store-items-removed' => $storeCase(
        2,
        static fn(GListStore $s) => $s->items_changed(0, 2, 0),
        static fn(GListStore $s) => $s->items_changed(1, 1, 1),  // a re-announced row is the truth
    ),
    'emit-items-changed' => $storeCase(
        0,
        static fn(GListStore $s) => $s->emit('items-changed', 0, 5, 100),
        static fn(GListStore $s) => $s->emit('items-changed', 0, 5, 0),
    ),
    'strings-items-changed' => static function () use ($listView, $try, $pump): void {
        $listView($s = new GtkStringList(['a', 'b']));
        $try(static fn() => $s->items_changed(0, 0, 5));
        $try(static fn() => $s->items_changed(1, 2, 0));
        $s->append('z');
        $pump();
    },
    'php-model-items-changed' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();  // empty
        $listView($model);
        $try(static fn() => $model->emit('items-changed', 0, 0, 5));
        $pump();
    },
    'menu-items-changed' => static function () use ($menu, $showMenu, $try, $pump): void {
        $showMenu($m = $menu());
        $try(static fn() => $m->items_changed(0, 5, 0));
        $try(static fn() => $m->items_changed(0, 0, 5));
        $try(static fn() => $m->items_changed(3, 0, 0));
        $try(static fn() => $m->emit('items-changed', -1, 1, 1));
        $try(static fn() => $m->emit('items-changed', 0, 1, 0));
        $try(static fn() => $m->emit('items-changed', 0, 0, 5));
        $try(static fn() => new ClaimingMenu()->items_changed(0, -1, 0));  // its own count, still no negative
        $m->append('b', 'app.b');
        $pump();
    },
];

($cases[$argv[1] ?? ''] ?? static fn() => null)();
foreach ($windows as $window) {
    $window->destroy();
}
$windows = [];
$pump();  // the views let go of their models here, while PHP still runs
echo "done\n";
