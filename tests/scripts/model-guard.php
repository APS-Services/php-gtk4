<?php

/**
 * Models handed something that does not belong to them, or that contradicts them: a text mark of
 * another buffer, a menu that contains itself or claims items it does not store, an items-changed
 * whose counts the model does not have or GTK was not told of. Most ended the process (an abort in GTK's text tree or menu
 * tracker, a read past GMenu's item array, a SIGSEGV in a list view) before the binding refused
 * them. Run by ModelGuardTest as `model-guard.php <case>`, one process per case; prints
 * `<exception class>: <message>` per attempt, `ACCEPTED` for one that went through, and then shows
 * or frees what the attempts touched, where the crash used to come.
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GApplicationFlags;
use Gtk4\GLib;
use Gtk4\GListModel;
use Gtk4\GListStore;
use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\GObject;
use Gtk4\Gtk;
use Gtk4\GtkApplication;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkDropDown;
use Gtk4\GtkLabel;
use Gtk4\GtkListItem;
use Gtk4\GtkListView;
use Gtk4\GtkMenuButton;
use Gtk4\GtkNoSelection;
use Gtk4\GtkOrientation;
use Gtk4\GtkPopoverMenu;
use Gtk4\GtkPopoverMenuBar;
use Gtk4\GtkPopoverMenuFlags;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkText;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextIter;
use Gtk4\GtkTextTag;
use Gtk4\GtkTextView;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;
use PhpGtk4\Tests\Subclass\AnsweringMenu;
use PhpGtk4\Tests\Subclass\ArrayModel;
use PhpGtk4\Tests\Subclass\ClaimingMenu;
use PhpGtk4\Tests\Subclass\CountedMenu;
use PhpGtk4\Tests\Subclass\EndlessMenu;
use PhpGtk4\Tests\Subclass\LinkingMenu;

require_once __DIR__ . '/../Subclass/AnsweringMenu.php';
require_once __DIR__ . '/../Subclass/ArrayModel.php';
require_once __DIR__ . '/../Subclass/ClaimingMenu.php';
require_once __DIR__ . '/../Subclass/CountedMenu.php';
require_once __DIR__ . '/../Subclass/EndlessMenu.php';
require_once __DIR__ . '/../Subclass/LinkingMenu.php';

/**
 * Runs `$answering` once, inside the answer of the slot `$slot` names to GTK's menu tracker: it asks for an
 * item's attributes before its links, the popover's own walk for links only (MENU_WITHOUT_CYCLE), and earlier.
 */
final class AnsweringLate extends GMenu
{
    public string $slot = '';
    public ?Closure $answering = null;
    private bool $tracked = false;

    public function vfunc_get_item_attributes(int $item_index): array
    {
        $this->tracked = true;
        $this->answer('attributes');
        return parent::vfunc_get_item_attributes($item_index);
    }

    public function vfunc_get_item_links(int $item_index): array
    {
        $this->answer('links');
        return parent::vfunc_get_item_links($item_index);
    }

    public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
    {
        $this->answer('link');
        return parent::vfunc_get_item_link($item_index, $link);
    }

    private function answer(string $slot): void
    {
        if ($this->tracked && $slot === $this->slot && $this->answering !== null) {
            $this->slot = '';
            ($this->answering)();
        }
    }
}

/** Counts `$shown` items and announces one more the first time it answers for an item. */
final class AnnouncingLate extends GMenu
{
    public int $shown = 2;
    public ?Closure $try = null;

    public function vfunc_get_n_items(): int
    {
        return $this->shown;
    }

    public function vfunc_get_item_attributes(int $item_index): array
    {
        if ($this->try !== null && $this->shown === 2) {
            $this->shown = 3;
            ($this->try)(fn() => $this->emit('items-changed', 2, 0, 1));
        }
        return parent::vfunc_get_item_attributes($item_index);
    }
}

/** Announces its one item while it first answers for its links; the walk of an announcement asked this again. */
final class AnnouncingInLinks extends GMenu
{
    public ?Closure $try = null;

    public function vfunc_get_item_links(int $item_index): array
    {
        $try = $this->try;
        if ($try !== null) {
            $try(fn() => $this->items_changed(0, 1, 1));
            $try(fn() => $this->emit('items-changed', 0, 1, 1));
            $this->try = null;
        }
        return parent::vfunc_get_item_links($item_index);
    }
}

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
// prints the labels a popover of $m has, those of its submenus included
$labels = static function (GMenu $m): void {
    $found = [];
    $collect = static function (GtkWidget $widget) use (&$collect, &$found): void {
        if ($widget instanceof GtkLabel && $widget->get_text() !== '') {
            $found[] = $widget->get_text();
        }
        for ($child = $widget->get_first_child(); $child !== null; $child = $child->get_next_sibling()) {
            $collect($child);
        }
    };
    $collect(GtkPopoverMenu::new_from_model($m));
    echo implode(', ', $found), "\n";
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

// A handler of items-changed that changes the model again, connected before ($first 'handler', with connect_after()
// 'after') or after ($first 'view') the view, or with no view at all ($show null); prints what the change came to
// and the count left; then the same once more from outside.
$changesAgain = static function (
    (GListModel&GObject)|GMenuModel $model,
    ?Closure $show,
    string $first,
    Closure $change,
    Closure $grow,
) use ($try, $pump): void {
    $done = false;
    $connect = static function () use ($model, $change, $try, $first, &$done): void {
        $model->{$first === 'after' ? 'connect_after' : 'connect'}('items-changed', static function () use (
            $model,
            $change,
            $try,
            &$done,
        ): void {
            if (!$done) {
                $done = true;
                $try(static fn() => $change($model));
            }
        });
    };
    if ($first === 'handler' || $first === 'after') {
        $connect();
    }
    if ($show !== null) {
        $show($model);
    }
    if ($first === 'view') {
        $connect();
    }
    $grow($model);
    $pump();
    echo $model->get_n_items(), "\n";
    $try(static fn() => $grow($model));  // from outside, once the handler has returned: as before
    $pump();
    echo $model->get_n_items(), "\n";
};
$clearStrings = static fn(GtkStringList $s) => $s->splice(0, $s->get_n_items(), []);

/** @var array<string, Closure(): void> $cases */
$cases = [
    // the native slot below a PHP subclass' vfunc_insert_text(), 'aü' being three bytes
    'text-slot-length' => static function () use ($try): void {
        $text = new class (null) extends GtkTextBuffer {};
        foreach ([1000, 4, 2, -2, 3] as $length) {
            $try(static fn() => $text->vfunc_insert_text($text->get_start_iter(), 'aü', $length));
        }
    },
    // a handler that changes the text and leaves the signal's iterator stale, then one that repairs it
    'text-stale-handler' => static function (): void {
        set_error_handler(static function (int $level, string $message): bool {
            echo str_starts_with($message, 'php-gtk4') ? "$message\n" : '';   // GTK has a word of its own on `mark-set`
            return true;
        });
        $run = static function (string $signal, callable $handler, callable $emit, bool $after = false): void {
            $buffer = new GtkTextBuffer(null);
            $buffer->set_text("0123456789\nabc");
            $ran = false;
            $once = static function (GtkTextBuffer $buffer, mixed ...$args) use (&$ran, $handler): void {
                if (!$ran) {
                    $ran = true;
                    $handler($buffer, ...$args);
                }
            };
            $after ? $buffer->connect_after($signal, $once) : $buffer->connect($signal, $once);
            $emit($buffer);
            echo "$signal: ", json_encode($buffer->get_text(...[...$buffer->get_bounds(), true])), "\n";
        };
        $clear = static fn(GtkTextBuffer $b) => $b->set_text('');
        $insert = static fn(GtkTextBuffer $b) => $b->insert($b->get_end_iter(), 'xyz');
        $delete = static fn(GtkTextBuffer $b) => $b->delete($b->get_iter_at_offset(2), $b->get_iter_at_offset(12));
        $run('insert-text', $clear, $insert);
        $run('delete-range', $clear, $delete);
        // only $end stays stale
        $run('delete-range', static fn(GtkTextBuffer $b, GtkTextIter $start) => $b->insert($start, 'X'), $delete);
        $run('apply-tag', $clear, static function (GtkTextBuffer $b): void {
            $b->get_tag_table()->add($tag = new GtkTextTag('t'));
            $b->apply_tag($tag, $b->get_iter_at_offset(2), $b->get_iter_at_offset(12));
        });
        $run('insert-child-anchor', $clear, static fn(GtkTextBuffer $b) => $b->create_child_anchor($b->get_end_iter()));
        $run('insert-text', static function (GtkTextBuffer $b, GtkTextIter $iter): void {
            $b->set_text('');
            $iter->assign($b->get_end_iter());
        }, $insert);
        $run('insert-text', $clear, $insert, true);
        $run('mark-set', $clear, static fn(GtkTextBuffer $b) => $b->place_cursor($b->get_end_iter()));
    },
    // every method of a stale iterator; names the ones that do not refuse it
    'text-stale-self' => static function (): void {
        $buffer = new GtkTextBuffer(null);
        $buffer->get_tag_table()->add($tag = new GtkTextTag('t'));
        foreach (new ReflectionClass(GtkTextIter::class)->getMethods() as $method) {
            if ($method->isStatic() || str_starts_with($method->getName(), '__')) {
                continue;
            }
            $buffer->set_text('abc def');
            $stale = $buffer->get_start_iter();
            $buffer->set_text('abcdef xx');
            $value = static fn(ReflectionParameter $p): mixed => match (ltrim((string) $p->getType(), '?')) {
                GtkTextIter::class => $buffer->get_end_iter(),
                GtkTextTag::class => $tag,
                'int' => 1,
                'string' => 'a',
                'bool' => true,
                'callable' => static fn(): bool => true,
                default => throw new RuntimeException("no value for a {$p->getType()}"),
            };
            try {
                $method->invokeArgs($stale, array_map($value, $method->getParameters()));
                echo $method->getName(), "\n";
            } catch (LogicException $e) {
                if (!str_contains($e->getMessage(), "{$method->getName()}(): the iterator is stale")) {
                    throw $e;
                }
            }
        }
    },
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
    // a subclass's vfunc_extend_selection() starts both ends from the location: a null one of the
    // three was written through or read from (SIGSEGV)
    'text-extend-selection-null' => static function () use ($try): void {
        $view = new class extends GtkTextView {
            public function vfunc_extend_selection(
                int $granularity,
                GtkTextIter $location,
                GtkTextIter $start,
                GtkTextIter $end,
            ): bool {
                return true;
            }
        };
        $view->get_buffer()->set_text('hello', -1);
        $at = $view->get_buffer()->get_start_iter();
        $try(static fn() => $view->emit('extend-selection', 0, null, $at, $at));
        $try(static fn() => $view->emit('extend-selection', 0, $at, null, $at));
        $try(static fn() => $view->emit('extend-selection', 0, $at, $at, null));
        $try(static fn() => $view->emit('extend-selection', 0, $at, $at, $at));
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
    // GTK asks get_item_link() whether an item is a section and reads which one from get_item_links()
    'menu-answering-one-slot' => static function () use ($menu, $labels): void {
        $part = static function (string $label): GMenu {
            $part = new GMenu();
            $part->append($label, 'app.a');
            return $part;
        };
        $answers = static function (Closure $answer): GMenu {
            $m = new class ($answer) extends GMenu {
                /** @param Closure(string): ?GMenuModel $answer */
                public function __construct(private Closure $answer)
                {
                    parent::__construct();
                }

                public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
                {
                    return ($this->answer)($link) ?? parent::vfunc_get_item_link($item_index, $link);
                }
            };
            $m->append('one', 'app.a');
            return $m;
        };
        $kept = $part('kept');
        $labels($answers(static fn(string $link) => $link === 'section' ? $kept : null));
        $labels($answers(static fn(string $link) => $link === 'section' ? $part('new') : null));
        $labels($answers(static fn(string $link) => $link === 'submenu' ? $part('below') : null));
        $chains = $answers(static fn() => null);
        $chains->append_section(null, $menu());  // parent:: answers it
        $labels($chains);
        $both = new class extends GMenu {
            public ?GMenu $part = null;

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return $link === 'section' ? $this->part : null;
            }

            /** @return array<string, GMenuModel> */
            public function vfunc_get_item_links(int $item_index): array
            {
                return [];
            }
        };
        $both->append('one', 'app.a');
        $both->part = $part('from one of two');
        $labels($both);
    },
    // GTK reads a submenu from the item's table, whatever get_item_link() says
    'menu-hiding-a-link' => static function () use ($menu, $showMenu, $try): void {
        $hides = new LinkingMenu();
        $hides->hidden = true;
        $m = $menu();
        $hides->append_submenu('x', $m);
        $try(static fn() => $m->append_submenu('y', $hides));
        $showMenu($m);
    },
    // ... and one that claims no items at all: the walk counted with PHP's answer and saw no link
    'menu-hiding-its-items' => static function () use ($menu, $showMenu, $try): void {
        $hides = new class extends GMenu {
            public function vfunc_get_n_items(): int
            {
                return 0;
            }
        };
        $m = $menu();
        $hides->append_submenu('back', $m);
        $try(static fn() => $m->append_submenu('child', $hides));
        $try(static fn() => $m->append_section(null, $hides));
        $try(static fn() => $m->append_item(GMenuItem::new_submenu('item', $hides)));
        $mid = new GMenu();
        $mid->append_submenu('hides', $hides);
        $try(static fn() => $m->append_submenu('mid', $mid));  // the loop one level down
        $unrelated = new $hides();
        $unrelated->append_submenu('elsewhere', $menu());
        $try(static fn() => $m->append_submenu('ok', $unrelated));
        $showMenu($m);
    },
    'menu-answering-itself' => static function () use ($menu, $showMenu, $try): void {
        $loops = new LinkingMenu();
        $loops->append('a', 'app.a');
        $loops->section = $loops;
        $try(static fn() => GtkPopoverMenu::new_from_model($loops));
        $try(static fn() => GtkPopoverMenuBar::new_from_model($loops));
        $try(static fn() => GtkPopoverMenu::new_from_model(null)->set_menu_model($loops));
        $try(static fn() => new GtkMenuButton()->set_menu_model($loops));
        $try(static fn() => new GtkLabel('')->set_extra_menu($loops));
        $button = new GtkMenuButton();
        $try(static fn() => $button->menu_model = $loops);
        $text = new GtkText();
        $try(static fn() => $text->extra_menu = $loops);
        $try(static function () use ($loops): void {
            $builder = new GtkBuilder();
            $builder->expose_object('loops', $loops);
            $builder->add_from_string('<interface><object class="GtkPopoverMenu">'
                . '<property name="menu-model">loops</property></object></interface>');
        });
        $m = $menu();
        $try(static fn() => $m->append_section(null, $loops));
        $showMenu($m);
        $loops->section = null;
        $showMenu($loops);
    },
    'menu-answering-itself-in-ui' => static function () use ($try): void {
        $loops = new LinkingMenu();
        $loops->append('a', 'app.a');
        $loops->section = $loops;
        foreach (['', ' type="GMenuModel"'] as $type) {
            $builder = new GtkBuilder();
            $builder->expose_object('loops', $loops);
            $try(static fn() => $builder->add_from_string('<interface><object class="GtkMenuButton">'
                . "<binding name=\"menu-model\"><constant$type>loops</constant></binding></object></interface>"));
        }
    },
    'menu-answering-itself-as-menubar' => static function () use ($try): void {
        $loops = new LinkingMenu();
        $loops->append('a', 'app.a');
        $loops->section = $loops;
        $app = new GtkApplication(null, GApplicationFlags::NON_UNIQUE);
        $app->register(null);
        $try(static fn() => $app->set_menubar($loops));
    },
    'menu-nested-deep' => static function () use ($menu, $inner, $try): void {
        foreach ([100, 1001] as $depth) {
            $try(static function () use ($menu, $inner, $depth): void {
                $m = $menu();
                for ($i = 1; $i < $depth; $i++) {
                    $m = $inner($m);
                }
                GtkPopoverMenu::new_from_model($m);
            });
        }
    },
    'menu-answering-each-other' => static function () use ($showMenu, $try): void {
        $one = new AnsweringMenu();
        $two = new AnsweringMenu();
        $one->links = ['submenu' => $two];
        $two->links = ['submenu' => $one];
        $try(static fn() => $showMenu($one));
    },
    'menu-answering-anew' => static function () use ($showMenu, $try): void {
        foreach (['section', 'submenu'] as $link) {
            $try(static fn() => $showMenu(new EndlessMenu($link)));
        }
    },
    'menu-answering-itself-later' => static function () use ($showMenu, $try, $pump): void {
        $m = new LinkingMenu();
        $m->append('a', 'app.a');
        $showMenu($m);
        $m->section = $m;
        $try(static fn() => $m->items_changed(0, 1, 1));
        $try(static fn() => $m->emit('items-changed', 0, 1, 1));
        $pump();
    },
    // GMenu announces what it appends itself: GTK's question for the new item is the first to meet the loop
    'menu-answering-itself-on-append' => static function () use ($menu, $showMenu, $pump): void {
        $told = [];
        Gtk::set_exception_handler(static function (Throwable $e) use (&$told): void {
            $told[$e::class . ': ' . $e->getMessage()] = true;
        });
        $linking = new LinkingMenu();
        $linking->append('a', 'app.a');
        $answering = new AnsweringMenu();
        $answering->append('a', 'app.a');
        $through = $menu();
        $through->append_section(null, $over = new LinkingMenu());  // a loop over the menu around it
        foreach ([$linking, $answering, $through] as $m) {
            $showMenu($m);
        }
        $linking->section = $linking;
        $linking->append('b', 'app.b');
        $answering->links = ['section' => $answering];
        $answering->append('b', 'app.b');
        $over->section = $through;
        $over->append('b', 'app.b');
        $over->prepend('c', 'app.c');
        $over->insert(1, 'd', 'app.d');
        $pump();
        echo implode("\n", array_keys($told)), "\n";
        var_dump($linking->get_item_link(0, 'section') === $linking);  // PHP reads its own answer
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
    // A list view counts the model again after each items-changed, and aborted when the model's count was not what the
    // announcement left the view with: one made before the change, or two changes announced one by one.
    'php-model-announced-early' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(3);
        $listView($model);
        $try(static fn() => $model->emit('items-changed', 2, 1, 0));  // still three
        $model->fill(2);
        $try(static fn() => $model->emit('items-changed', 2, 1, 0));
        $model->fill(4);
        $try(static fn() => $model->emit('items-changed', 2, 0, 1));  // one of the two
        $try(static fn() => $model->emit('items-changed', 2, 0, 2));
        $pump();
    },
    'php-model-items-removed' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(2);
        $listView($model);
        $model->fill(1);
        $try(static fn() => $model->emit('items-changed', 0, 9, 1));
        $try(static fn() => $model->emit('items-changed', 1, 2, 0));
        $try(static fn() => $model->emit('items-changed', 0, 2, 1));  // the truth
        $model->fill(0);
        $try(static fn() => $model->emit('items-changed', 0, 2, 0));  // one of them went already
        $try(static fn() => $model->emit('items-changed', 0, 1, 0));
        $pump();
    },
    // Two views were told two counts: neither may lose more than its own, and no change is right
    // for both until one lets go. (Each case ends with the truth, or GTK aborts on the difference
    // when the view goes.)
    'second-view-told-more' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(2);
        $listView($model);
        $model->fill(10);  // without a word
        $second = new GtkNoSelection($model);
        $second->get_n_items();
        $model->fill(0);
        $try(static fn() => $model->emit('items-changed', 0, 10, 0));
        $try(static fn() => $model->emit('items-changed', 0, 2, 0));
        $second->set_model(null);
        $try(static fn() => $model->emit('items-changed', 0, 2, 0));
        $pump();
    },
    // Right for the second view only: the list view would lose the row the model still has.
    'second-view-right-only' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(3);
        $listView($model);
        $model->fill(4);  // without a word
        $second = new GtkNoSelection($model);
        $second->get_n_items();
        $model->fill(3);
        $try(static fn() => $model->emit('items-changed', 2, 1, 0));
        $second->set_model(null);
        $pump();
    },
    // Views told one count take a change that is right for that count.
    'second-view-agrees' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(3);
        $listView($model);
        $second = new GtkNoSelection($model);
        $second->get_n_items();
        $model->fill(2);
        $try(static fn() => $model->emit('items-changed', 2, 1, 0));
        $pump();
    },
    'second-view-gone' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(2);
        $listView($model);
        $gone = new GtkNoSelection($model);
        $gone->get_n_items();
        $gone->set_model(null);
        $model->fill(1);
        $try(static fn() => $model->emit('items-changed', 0, 40, 1));
        $try(static fn() => $model->emit('items-changed', 0, 2, 1));
        $pump();
    },
    // PHP's own handler is no view: it was told nothing, whenever it comes and goes.
    'php-handler-gone' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(2);
        $listView($model);
        $id = $model->connect('items-changed', static fn() => null);
        $view = new GtkNoSelection($model);
        $view->get_n_items();
        $view->set_model(null);
        $model->handler_disconnect($id);
        $model->fill(5);
        $try(static fn() => $model->emit('items-changed', 0, 5, 5));
        $try(static fn() => $model->emit('items-changed', 0, 2, 5));
        $pump();
    },
    // A get_n_items() that suspends its fiber keeps the question open, but only that fiber's.
    'count-in-a-fiber' => static function () use ($listView, $try, $pump): void {
        $model = new ArrayModel();
        $model->fill(2);
        $model->counting = static fn() => Fiber::suspend();
        $asking = new Fiber(static fn() => $model->emit('items-changed', 0, 0, 0));
        $asking->start();
        $model->counting = null;
        $listView($model);
        $model->fill(5);
        $try(static fn() => $model->emit('items-changed', 0, 5, 5));
        $try(static fn() => $model->emit('items-changed', 0, 2, 5));
        $asking->resume();
        $pump();
    },
    // Each change asks every view's count again: that took nine seconds with these.
    'many-views' => static function (): void {
        $model = new ArrayModel();
        $model->fill(5);
        $views = [];
        for ($i = 0; $i < 200; $i++) {
            $views[] = $view = new GtkDropDown();
            $view->set_model($model);
        }
        $began = microtime(true);
        for ($i = 0; $i < 20; $i++) {
            $model->push($i);
        }
        echo microtime(true) - $began < 3 ? "quick\n" : "slow\n";
    },
    // The view goes after the request, when PHP answers no count: it still has its rows.
    'list-view-at-the-end' => static function (): void {
        $model = new ArrayModel();
        $model->fill(5);
        $GLOBALS['pages'] = [new GtkListView(new GtkNoSelection($model))];
    },
    // A context menu connects before it counts, so no count is left waiting for the next view.
    'menu-in-one-after-another' => static function () use ($try, $pump): void {
        // GDK 4.24 complains about its own frame clock when a popup's window goes
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'gdk_frame_timings_submitted'));
        $m = new CountedMenu();
        foreach (['a', 'b', 'c'] as $name) {
            $m->append($name, "app.$name");
        }
        foreach ([1, 3] as $shown) {
            $m->shown = $shown;
            $label = new GtkLabel('a');
            $label->set_selectable(true);
            $label->set_extra_menu($m);
            $window = new GtkWindow();
            $window->set_child($label);
            $window->present();
            $pump();
            $label->activate_action('menu.popup', null);
            $pump();
            if ($shown === 1) {
                $window->destroy();
            }
        }
        $m->shown = 2;
        $try(static fn() => $m->items_changed(2, 1, 0));
        $pump();
    },
    // GTK asks for the section after the attributes, whose Throwable is still pending then.
    'menu-attributes-throwing' => static function () use ($try, $showMenu): void {
        $m = new class extends GMenu {
            public function vfunc_get_item_attributes(int $item_index): array
            {
                throw new RuntimeException('no label');
            }

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return $link === 'section' ? new GMenu() : null;
            }
        };
        $m->append('a', 'app.a');
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        $try(static fn() => $showMenu($m));
    },
    // The answer holds a reference to a property that the check for a loop makes PHP empty.
    'menu-link-by-reference' => static function () use ($try, $showMenu, $pump): void {
        $m = new class extends GMenu {
            public ?GMenu $below = null;

            public function vfunc_get_item_links(int $item_index): array
            {
                return $this->below !== null ? ['submenu' => &$this->below] : [];
            }
        };
        $m->append('a', 'app.a');
        $showMenu($m);
        $m->below = new class (static function () use ($m): void {
            $m->below = null;
        }) extends GMenu {
            public function __construct(private readonly Closure $counting)
            {
                parent::__construct();
            }

            public function vfunc_get_n_items(): int
            {
                ($this->counting)();
                return parent::vfunc_get_n_items();
            }
        };
        $try(static fn() => $m->append('b', 'app.b'));
        $pump();
    },
    'menu-item-of-no-index' => static function () use ($try): void {
        $m = new GMenu();
        $m->append('a', 'app.a');
        foreach ([-1, 1, 100000, 0] as $index) {
            $try(static fn() => GMenuItem::new_from_model($m, $index));
        }
    },
    // The two bars are there already: no other handler comes between the first one's and the count.
    'menu-in-two-bars' => static function () use ($try, $pump): void {
        $m = new CountedMenu();
        foreach (['a', 'b', 'c'] as $name) {
            $m->append_submenu($name, new GMenu());
        }
        $bars = [GtkPopoverMenuBar::new_from_model(null), GtkPopoverMenuBar::new_from_model(null)];
        $bars[0]->set_menu_model($m);  // one of the three
        $m->shown = 3;
        $bars[1]->set_menu_model($m);  // all of them
        $m->shown = 2;
        $try(static fn() => $m->items_changed(2, 1, 0));
        $pump();
    },
    'menu-in-two-popovers' => static function () use ($showMenu, $try, $pump): void {
        $m = new CountedMenu();
        foreach (['a', 'b', 'c'] as $name) {
            $m->append($name, "app.$name");
        }
        $showMenu($m);  // one of the three
        $m->shown = 3;
        $showMenu($m);  // all of them
        $try(static fn() => $m->remove(2));
        $pump();
    },
    'menu-showing-fewer' => static function () use ($showMenu, $try, $pump): void {
        $m = new CountedMenu();
        foreach (['a', 'b', 'c'] as $name) {
            $m->append($name, "app.$name");
        }
        $showMenu($m);  // one of the three
        $try(static fn() => $m->items_changed(0, 4, 1));
        $try(static fn() => $m->emit('items-changed', 0, 2, 1));
        $try(static fn() => $m->append('d', 'app.d'));
        $try(static fn() => $m->insert_section(2, null, new GMenu()));
        $try(static fn() => $m->remove(1));
        $try(static fn() => $m->remove_all());
        $m->shown = 3;
        $try(static fn() => $m->items_changed(1, 0, 2));  // now GTK has them all
        $try(static fn() => $m->append('d', 'app.d'));
        $try(static fn() => $m->remove(3));
        $pump();
    },
    // GTK's menu tracker counts a menu, asks for its items and only then listens: an item the menu
    // added while it answered went unheard, and removing it later crashed.
    // GTK asks get_item_link() whether an item is a section and takes the section from
    // get_item_links(): an override that answered it the first time only gave GTK a NULL section.
    'menu-answering-a-section-once' => static function () use ($labels): void {
        $m = new class extends GMenu {
            public int $asked = 0;

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                if ($link !== 'section' || $this->asked++ !== 1) {
                    return null;
                }
                $section = new GMenu();
                $section->append('x', 'app.x');
                return $section;
            }
        };
        $m->append('a', 'app.a');
        $labels($m);
    },
    // The same for each of two items, so what is kept is the answer of the item GTK asked about.
    'menu-answering-sections-once' => static function () use ($labels): void {
        $m = new class extends GMenu {
            /** @var array<int, int> */
            public array $asked = [];

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                if ($link !== 'section') {
                    return null;
                }
                $this->asked[$item_index] = ($this->asked[$item_index] ?? -1) + 1;
                if ($this->asked[$item_index] !== 1) {
                    return null;
                }
                $section = new GMenu();
                $section->append($item_index === 0 ? 'x' : 'y', 'app.x');
                return $section;
            }
        };
        $m->append('a', 'app.a');
        $m->append('b', 'app.b');
        $labels($m);
    },
    // An override that throws when GTK takes the links: GTK still gets the section it was told of.
    'menu-throwing-after-a-section' => static function () use ($labels): void {
        Gtk::set_exception_handler(static function (\Throwable $e): void {
            echo get_class($e), ': ', $e->getMessage(), "\n";
        });
        $m = new class extends GMenu {
            public int $asked = 0;

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                if ($link !== 'section') {
                    return null;
                }
                $asked = $this->asked++;
                if ($asked === 0) {
                    return null;  // the binding's own look
                }
                if ($asked !== 1) {
                    throw new \RuntimeException('asked again');
                }
                $section = new GMenu();
                $section->append('x', 'app.x');
                return $section;
            }
        };
        $m->append('a', 'app.a');
        $labels($m);
    },
    // A change moves the items: the section GTK was told of is no answer for the item now at its index.
    'menu-section-forgotten-on-a-change' => static function (): void {
        $m = new class extends GMenu {
            public int $asked = 0;

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                // the second question about item 0 is GTK's: the first is the binding's own look
                if ($link !== 'section' || $item_index !== 0 || $this->asked++ !== 1) {
                    return null;
                }
                $section = new GMenu();
                $section->append('x', 'app.x');
                return $section;
            }
        };
        $m->append('a', 'app.a');
        $m->append('b', 'app.b');
        GtkPopoverMenu::new_from_model($m);
        $m->remove(0);
        echo GMenuItem::new_from_model($m, 0)->get_link('section') === null ? 'none' : 'stale', "\n";
    },
    'menu-changed-while-answering' => static function () use ($showMenu, $try, $pump): void {
        foreach (['attributes', 'links', 'link'] as $slot) {
            $m = new AnsweringLate();
            $m->append('a', 'app.a');
            $m->append('b', 'app.b');
            $m->slot = $slot;
            $m->answering = static fn() => $try(static fn() => $m->append('late', 'app.late'));
            $showMenu($m);
            $try(static fn() => $m->remove($m->get_n_items() - 1));
        }
        $pump();
    },
    // The tracker builds a menu's sections before it listens to the menu: a section that added to its
    // parent while it answered went unheard there, and removing the item later crashed.
    'menu-section-changes-its-parent' => static function () use ($showMenu, $try, $pump): void {
        foreach (['attributes', 'links', 'link'] as $slot) {
            $section = new AnsweringLate();
            $section->append('x', 'app.x');
            $parent = new GMenu();
            $parent->append_section(null, $section);
            $section->slot = $slot;
            $section->answering = static fn() => $try(static fn() => $parent->append('late', 'app.late'));
            $showMenu($parent);
            $try(static fn() => $parent->remove($parent->get_n_items() - 1));
        }
        $pump();
    },
    // The same with emit(): the tracker was told of an item it never had, and taking it away crashed.
    'menu-announced-while-answering' => static function () use ($showMenu, $try, $pump): void {
        $m = new AnnouncingLate();
        foreach (['a', 'b', 'c'] as $label) {
            $m->append($label, "app.$label");
        }
        $m->try = $try;
        $showMenu($m);
        $m->shown = 2;
        $try(static fn() => $m->emit('items-changed', 2, 1, 0));
        $pump();
    },
    // The busy check comes before the walk over the menu, which asks the same override again.
    'menu-announced-in-its-links' => static function () use ($showMenu, $try, $pump): void {
        $m = new AnnouncingInLinks();
        $m->append('a', 'app.a');
        $m->try = $try;
        $showMenu($m);
        $pump();
    },
    // A menu that answers blocks only menus: GTK's menu tracker iterates no list model.
    'menu-answering-changes-a-list' => static function () use ($listView, $showMenu, $try, $pump): void {
        $store = new GListStore(GtkStringObject::class);
        $listView($store);
        $m = new AnsweringLate();
        $m->append('a', 'app.a');
        $m->slot = 'attributes';
        $m->answering = static fn() => $try(static fn() => $store->append(new GtkStringObject('x')));
        $showMenu($m);
        $pump();
    },
    // A handler of items-changed, connected before the view, changed the model again: the view heard of that
    // second change first, and then of the first one, for rows that were gone (issue 171).
    'handler-before-view-strings' => static fn() => $changesAgain(
        new GtkStringList(['a', 'b']),
        $listView,
        'handler',
        $clearStrings,
        static fn(GtkStringList $s) => $s->append('c'),
    ),
    'handler-before-view-store' => static fn() => $changesAgain(
        new GListStore(GtkStringObject::class),
        $listView,
        'handler',
        static fn(GListStore $s) => $s->remove_all(),
        static fn(GListStore $s) => $s->append(new GtkStringObject('c')),
    ),
    // splice() converts its list before the guard: the refusal frees it again
    'handler-before-view-store-splice' => static fn() => $changesAgain(
        new GListStore(GtkStringObject::class),
        $listView,
        'handler',
        static fn(GListStore $s) => $s->splice(0, $s->get_n_items(), [new GtkStringObject('d')]),
        static fn(GListStore $s) => $s->append(new GtkStringObject('c')),
    ),
    'handler-before-view-menu' => static fn() => $changesAgain(
        $menu(),
        $showMenu,
        'handler',
        static fn(GMenu $m) => $m->remove_all(),
        static fn(GMenu $m) => $m->append('c', 'app.c'),
    ),
    'handler-before-view-php-model' => static function () use ($changesAgain, $listView): void {
        $model = new ArrayModel();
        $model->fill(2);
        $changesAgain($model, $listView, 'handler', static function (ArrayModel $m): void {
            $m->fill(0);
            try {
                $m->emit('items-changed', 0, 3, 0);
            } catch (LogicException $e) {
                $m->fill(3);  // as it was announced
                throw $e;
            }
        }, static fn(ArrayModel $m) => $m->push(3));
    },
    // the same through a selection model over the list, the view's model
    'handler-of-a-selection-before-view' => static function () use ($try, $show, $pump): void {
        $strings = new GtkStringList(['a', 'b']);
        $selection = new GtkNoSelection($strings);
        $selection->connect('items-changed', static function () use ($strings, $try): void {
            if ($strings->get_n_items() === 3) {
                $try(static fn() => $strings->splice(0, 3, []));
            }
        });
        $factory = new GtkSignalListItemFactory();
        $show(new GtkListView($selection, $factory));
        $strings->append('c');
        $pump();
        echo $selection->get_n_items(), "\n";
        $try(static fn() => $strings->append('d'));
        $pump();
        echo $selection->get_n_items(), "\n";
    },
    // accepted: a handler changes another list, whose view hears of it in order
    'handler-changes-another-list' => static function () use ($listView, $try, $pump): void {
        $a = new GtkStringList(['a']);
        $b = new GtkStringList(['b']);
        $a->connect('items-changed', static fn() => $try(static fn() => $b->append('c')));
        $listView($a);
        $listView($b);
        $a->append('x');
        $pump();
        echo $a->get_n_items(), ' ', $b->get_n_items(), "\n";
    },
    // accepted: with no view connected after the handler, every handler hears of the changes in their order
    'handler-after-class-handler' => static fn() => $changesAgain(
        new GtkStringList(['a', 'b']),
        $listView,
        'after',
        $clearStrings,
        static fn(GtkStringList $s) => $s->append('c'),
    ),
    'handler-after-view' => static fn() => $changesAgain(
        new GtkStringList(['a', 'b']),
        $listView,
        'view',
        $clearStrings,
        static fn(GtkStringList $s) => $s->append('c'),
    ),
    'handler-without-view' => static fn() => $changesAgain(
        new GtkStringList(['a', 'b']),
        null,
        'handler',
        $clearStrings,
        static fn(GtkStringList $s) => $s->append('c'),
    ),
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
    // GTK bugs (issue 172): a GtkPopoverMenuBar's own menu tracker changed the first copy of a menu that is a section
    // twice in it, from both handlers, and ran off its list (SIGSEGV); the same menu elsewhere survives it.
    'menu-section-twice-in-bar' => static function () use ($menu, $show, $inner, $try, $pump): void {
        $shared = new GMenu();  // a bar shows submenus only
        $shared->append_submenu('File', $menu());
        $shared->append_submenu('Edit', $menu());
        $nested = new GMenu();  // twice as well, below it
        $nested->append_submenu('View', $menu());
        $shared->append_section(null, $nested);
        $top = new GMenu();
        $top->append_section(null, $shared);
        $top->append_section(null, $shared);
        $bar = GtkPopoverMenuBar::new_from_model($top);  // in no window
        $try(static fn() => $shared->remove(1));
        $try(static fn() => $shared->append('c', 'app.c'));
        $try(static fn() => $shared->prepend('c', 'app.c'));
        $try(static fn() => $shared->insert(1, 'c', 'app.c'));
        $try(static fn() => $shared->items_changed(0, 1, 1));
        $try(static fn() => $nested->remove(0));
        $top->remove(1);  // the bar's own menu may change, and then the one copy left
        $try(static fn() => $shared->remove(1));
        $top->append_section(null, $inner($shared));  // a second way, through another section, in a shown bar
        $show($bar);
        $try(static fn() => $shared->remove_all());
        $pump();
    },
    'menu-section-twice-elsewhere' => static function () use ($menu, $show, $showMenu, $try, $pump): void {
        $twice = static function (string $link, GMenu $shared): GMenu {
            $m = new GMenu();
            $link === 'section' ? $m->append_section(null, $shared) : $m->append_submenu('one', $shared);
            $link === 'section' ? $m->append_section(null, $shared) : $m->append_submenu('two', $shared);
            return $m;
        };
        $showMenu($twice('section', $a = $menu()));  // a GtkPopoverMenu gives each section a tracker of its own
        $try(static fn() => $a->append('b', 'app.b'));
        $try(static fn() => $a->remove(0));
        $show(GtkPopoverMenuBar::new_from_model($twice('submenu', $b = $menu())));
        $try(static fn() => $b->remove(0));
        $file = new GMenu();
        $file->append_submenu('File', $twice('section', $c = $menu()));  // in the bar's popover
        $show(GtkPopoverMenuBar::new_from_model($file));
        $try(static fn() => $c->remove(0));
        $d = new GMenu();
        $d->append_submenu('File', $menu());
        $d->append_submenu('Edit', $menu());
        for ($i = 0; $i < 2; $i++) {  // once in each of two bars
            $one = new GMenu();
            $one->append_section(null, $d);
            $show(GtkPopoverMenuBar::new_from_model($one));
        }
        $try(static fn() => $d->remove(0));
        $pump();
    },
    // A sliding GtkPopoverMenu names its pages after the submenus' labels and removed the first page of the name: the
    // one the removed item sat on, whose tracker was running, when the labels match (use after free, SIGSEGV).
    'menu-submenu-in-its-namesake' => static function () use ($menu, $show, $showMenu, $try, $pump): void {
        set_error_handler(static function (int $level, string $message): bool {
            echo "$message\n";  // GTK's word on the pages of one name
            return true;
        });
        $namesake = static function (?GMenu $section = null) use ($menu): array {
            $sub = new GMenu();
            ($section ?? $sub)->append_submenu('Sub', $menu());
            if ($section !== null) {
                $sub->append_section(null, $section);
            }
            $root = new GMenu();
            $root->append_submenu('Sub', $sub);
            return [$root, $section ?? $sub];
        };
        [$root, $sub] = $namesake();
        $popover = GtkPopoverMenu::new_from_model($root);  // in no window
        $try(static fn() => $sub->remove(0));
        $try(static fn() => $sub->remove_all());
        $try(static fn() => $sub->append('b', 'app.b'));  // a change that removes nothing
        [$root, $section] = $namesake(new GMenu());  // through a section of the page
        $showMenu($root);
        $try(static fn() => $section->remove(0));
        $main = $menu();
        $main->append_submenu('main', $menu());  // the popover's own page is "main"
        $button = new GtkMenuButton();
        $button->set_menu_model($main);
        $show($button);
        $try(static fn() => $main->remove(1));
        $later = new GMenu();
        $root = new GMenu();
        $root->append_submenu('Sub', $later);
        $showMenu($root);
        $later->append_submenu('Sub', $menu());  // built while shown
        $try(static fn() => $later->remove(0));
        $counted = new CountedMenu();  // a menu PHP counts, announcing the item once more
        $counted->append_submenu('Sub', $menu());
        $root = new GMenu();
        $root->append_submenu('Sub', $counted);
        $showMenu($root);
        $try(static fn() => $counted->items_changed(0, 1, 1));
        $pump();
    },
    // Sections a menu answers afresh each time it is asked: the walk holds each until it is over, so the next one
    // cannot take its address and pass for it (a menu reached twice in the bar, or a page walked already).
    'menu-answering-fresh-sections' => static function () use ($menu, $show, $showMenu, $try, $pump): void {
        set_error_handler(static function (int $level, string $message): bool {
            echo "$message\n";
            return true;
        });
        $fresh = static fn(Closure $section): GMenu => new class ($section) extends GMenu {
            /** @param Closure(int): GMenu $section the section of item `$item_index`, made anew */
            public function __construct(private readonly Closure $section)
            {
                parent::__construct();
                $this->append_section(null, new GMenu());
                $this->append_section(null, new GMenu());
            }

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return $link === 'section' ? ($this->section)($item_index) : null;
            }
        };
        $once = new GMenu();
        $once->append_submenu('File', $menu());
        $show(GtkPopoverMenuBar::new_from_model($fresh(static function (int $i) use ($once, $menu): GMenu {
            $m = new GMenu();
            $i === 0 ? $m->append_section(null, $once) : $m->append_submenu('Edit', $menu());
            return $m;
        })));
        $try(static fn() => $once->append_submenu('View', $menu()));
        $page = new GMenu();
        $page->append_submenu('Sub', $menu());
        $root = $fresh(static function (int $i) use ($page): GMenu {
            $m = new GMenu();
            $i === 0 ? $m->append('a', 'app.a') : $m->append_submenu('Sub', $page);
            return $m;
        });
        $showMenu($root);
        $try(static fn() => $page->remove(0));
        $pump();
    },
    // An answer to the walk that takes the walked menu bar out of its window, or its menu out of the bar: the
    // walk holds what it still looks at (it read the freed bar, a GTK critical here).
    'menu-answer-drops-what-is-walked' => static function () use ($menu, $show, $try, $pump): void {
        set_error_handler(static function (int $level, string $message): bool {
            echo "$message\n";
            return true;
        });
        foreach (['bar', 'menu'] as $dropped) {
            $section = new class extends GMenu {
                public ?Closure $drop = null;

                public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
                {
                    [$drop, $this->drop] = [$this->drop, null];
                    if ($drop !== null) {
                        $drop();
                    }
                    return parent::vfunc_get_item_link($item_index, $link);
                }
            };
            $section->append_submenu('File', $menu());
            $top = new GMenu();
            $top->append_section(null, $section);
            $top->append_submenu('Help', $menu());  // still to be walked after the section
            $box = new GtkBox(GtkOrientation::Vertical, 0);
            $box->append(GtkPopoverMenuBar::new_from_model($top));
            $box->append(new GtkLabel('after'));
            unset($top);  // the bar holds it alone
            $show($box);
            $section->drop = static function () use ($box, $dropped): void {
                $bar = $box->get_first_child();
                assert($bar instanceof GtkPopoverMenuBar);
                $dropped === 'bar' ? $box->remove($bar) : $bar->set_menu_model(null);
                echo "dropped the $dropped\n";
            };
            $try(static fn() => $section->append_submenu('Edit', $menu()));
            $pump();
        }
    },
    'menu-submenu-in-another' => static function () use ($menu, $show, $showMenu, $try, $pump): void {
        set_error_handler(static function (int $level, string $message): bool {
            echo "$message\n";
            return true;
        });
        $chain = static function (string ...$labels) use ($menu): array {
            $menus = [$menu()];
            foreach (array_reverse($labels) as $label) {
                $outer = new GMenu();
                $outer->append_submenu($label, $menus[0]);
                array_unshift($menus, $outer);
            }
            return $menus;
        };
        [$root, $sub] = $chain('Sub', 'Sub');
        $show(GtkPopoverMenu::new_from_model_full($root, GtkPopoverMenuFlags::NESTED));
        $try(static fn() => $sub->remove(0));
        [$root, $sub] = $chain('Sub', 'Other');
        $showMenu($root);
        $try(static fn() => $sub->remove(0));
        [$root, , $mid] = $chain('Sub', 'Mid', 'Sub');  // labelled like the page above its own
        $showMenu($root);
        $try(static fn() => $mid->remove(0));
        [$root, $sub] = $chain('Sub', 'Sub');
        $showMenu($root);
        $try(static fn() => $root->remove(0));  // the outer one goes
        $try(static fn() => $sub->remove(0));  // and with it its page
        $siblings = new GMenu();
        $siblings->append_submenu('Sub', $menu());
        $siblings->append_submenu('Sub', $menu());
        $showMenu($siblings);
        $try(static fn() => $siblings->remove(1));
        [$root, $sub] = $chain('Sub', 'Sub', 'x');
        $bar = new GMenu();
        $bar->append_submenu('Top', $root);
        $show(GtkPopoverMenuBar::new_from_model($bar));  // its popovers are nested
        $try(static fn() => $sub->remove(0));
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
