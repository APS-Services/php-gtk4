<?php

declare(strict_types=1);

/*
 * Stress/shutdown script for the sanitizer and coverage runs (not a PHPUnit
 * test): churns through every runtime path - handles, identity, signals,
 * user data, disconnect, exceptions in handlers, destroy vs. release order -
 * many times, then exits normally so that module shutdown runs with live and
 * dead objects around. ASan/LSan report use-after-free, overflows and leaks.
 */

use Gtk4\ExceptionMode;
use Gtk4\GLib;
use Gtk4\GListModel;
use Gtk4\GMainLoop;
use Gtk4\GObject;
use Gtk4\Gtk;
use Gtk4\GtkApplication;
use Gtk4\GtkBitset;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkCssProvider;
use Gtk4\GtkCssSection;
use Gtk4\GtkLabel;
use Gtk4\GtkListItem;
use Gtk4\GtkListScrollFlags;
use Gtk4\GtkListView;
use Gtk4\GtkOrientation;
use Gtk4\GtkScrollInfo;
use Gtk4\GtkShortcut;
use Gtk4\GtkShortcutController;
use Gtk4\GtkShortcutTrigger;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkSingleSelection;
use Gtk4\GtkStringList;
use Gtk4\GtkStringObject;
use Gtk4\GtkStyleProviderPriority;
use Gtk4\GtkTreeListModel;
use Gtk4\GtkWindow;
use Gtk4\GVariant;
use PhpGtk4\Tests\Scripts\StressSquare;

// GTK's test accessibility backend keeps what update_property()/update_relation() store, so the
// reference lists GTK takes over below really change hands (with `none` GTK drops them unseen).
if (getenv('GTK_A11Y') === false) {
    putenv('GTK_A11Y=test');
}
if (!Gtk::init()) {
    fwrite(STDERR, "no display\n");
    exit(1);
}

$rounds = (int) ($argv[1] ?? 200);

require_once __DIR__ . '/StressSquare.php';
require_once __DIR__ . '/../Subclass/AnsweringMenu.php';
$reported = 0;
Gtk::set_exception_handler(function () use (&$reported): void {
    $reported++;
});

$keep = [];
$hits = 0;
for ($i = 0; $i < $rounds; $i++) {
    $w = new GtkWindow();
    $w->set_title("w$i");
    $w->set_default_size(100 + $i, 100);

    $ids = [];
    for ($j = 0; $j < 5; $j++) {
        $ids[] = $w->connect('notify::title', function (GObject $o, Gtk4\GParamSpec $p) use (&$hits, $j): void {
            $hits += $j;
        });
    }
    $ids[] = $w->connect_after('notify::title', fn() => null);
    $w->connect('notify::title', function (): void {
        throw new RuntimeException('expected');
    });
    $w->set_title("x$i");

    // toggle ref: a child kept alive by its parent only, PHP state intact, freed on remove
    $box = new GtkBox(GtkOrientation::Horizontal, 0);
    StressSquare::$round = $i;
    $box->append(new GtkButton());
    $child = $box->get_first_child();
    if (!$child instanceof GtkButton) {
        fwrite(STDERR, "no child\n");
        exit(1);
    }
    $child->set_name("b$i");
    unset($child);
    $child = $box->get_first_child();
    if (!$child instanceof GtkButton || $child->get_name() !== "b$i") {
        fwrite(STDERR, "toggle hold broken\n");
        exit(1);
    }
    $box->remove($child);
    unset($child);

    // PHP subtype: vfunc dispatch, exception in a vfunc (Log mode: reported), construction churn
    $sq = new StressSquare();
    $want = $i % 3 === 2 ? 0 : 40 + $i % 3;  // a throwing vfunc leaves GTK the zero fallback
    if ($sq->measure(GtkOrientation::Horizontal, -1)[0] !== $want) {
        fwrite(STDERR, "vfunc dispatch broken\n");
        exit(1);
    }
    $box->append($sq);
    unset($sq);
    $sq = $box->get_first_child();
    if (!$sq instanceof StressSquare) {
        fwrite(STDERR, "subtype identity broken\n");
        exit(1);
    }
    $box->remove($sq);
    unset($sq);
    $w->set_child($box);
    unset($box);

    // CSS: a provider attached to the display and detached again, a stylesheet reloaded
    // (GTK keeps and frees the old one), and a parsing error handing over a GtkCssSection
    // handle that only the handler's frame holds.
    $display = $w->get_display();
    $css = new GtkCssProvider();
    $css->connect('parsing-error', function (GtkCssProvider $p, GtkCssSection $s) use (&$sections): void {
        $sections = ($sections ?? 0) + strlen($s->to_string()) + $s->get_start_location()['bytes'];
    });
    $css->load_from_string(".stress-$i { color: rgb(1,2,3); }");
    Gtk::add_provider_for_display($display, $css, GtkStyleProviderPriority::APPLICATION);
    $css->load_from_string(".stress-$i { color: nonsense-value; }");   // one parsing error
    $w->add_css_class("stress-$i");
    Gtk::remove_provider_for_display($display, $css);
    if ($i % 2 === 0) {
        unset($css);          // dropped while its handlers are still connected
    } else {
        $keep[] = $css;       // outlives the loop
    }

    // list views: a selection model over a store, rows built by a factory, and a tree whose
    // create function is a PHP callable GTK owns (notified scope + the qdata teardown hook).
    $strings = new GtkStringList(["a$i", "b$i", 'leaf']);
    $selection = new GtkSingleSelection($strings);
    $selection->select_item(1, true);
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
        // The row widget is still floating here (GTK inserts it after bind): a handle on it
        // borrows and is dropped right away, which must leave GTK's reference alone (#58).
        $child?->get_parent();
    });
    $list = new GtkListView($selection, $factory);
    $list->scroll_to(0, GtkListScrollFlags::SELECT, new GtkScrollInfo());
    $listWindow = new GtkWindow();
    $listWindow->set_child($list);
    $listWindow->present();
    for ($n = 0; $n < 5; $n++) {
        GLib::main_context_iteration(false);
    }
    $strings->splice(0, 0, ["new$i"]);   // a row created and bound before it is inserted
    for ($n = 0; $n < 5; $n++) {
        GLib::main_context_iteration(false);
    }
    $listWindow->destroy();
    $set = $selection->get_selection();
    $union = clone $set;
    $union->union(GtkBitset::new_range(0, 3));
    $tree = new GtkTreeListModel(
        $strings,
        false,
        $i % 2 === 0,
        // Children for the roots only: with autoexpand on, a tree that keeps answering with
        // children would unfold forever.
        fn(GObject $item): ?GListModel => $item instanceof GtkStringObject
            && str_starts_with($item->get_string(), 'a') ? new GtkStringList(['leaf']) : null,
    );
    $tree->get_row(0)?->set_expanded(true);
    if ($i % 2 === 0) {
        $keep[] = $tree;     // outlives the loop: its create func is released at shutdown
    }
    // A create func changing the root GTK is iterating for it: refused (core/callback's busy mark).
    $refused = 0;
    $before = $strings->get_n_items();
    new GtkTreeListModel($strings, false, true, function (GObject $item) use ($strings, &$refused): null {
        try {
            $strings->remove(0);
        } catch (LogicException) {
            $refused++;
        }
        return null;
    });
    if ($refused === 0 || $strings->get_n_items() !== $before) {
        fwrite(STDERR, "a change to the iterated root was not refused\n");
        exit(1);
    }
    // A shortcut's PHP callable: activated with arguments, throwing every third round, owned by a
    // controller on a widget; every other one outlives the loop and is released at shutdown.
    $shortcutTarget = new GtkButton();
    $controller = new GtkShortcutController();
    $shortcut = new GtkShortcut(
        GtkShortcutTrigger::parse_string('<Control>k'),
        new GtkCallbackAction(static function (GtkButton $b, mixed $args) use ($i): bool {
            if ($i % 3 === 2) {
                throw new RuntimeException("shortcut $i");
            }
            return $args === [$i];
        }),
    );
    $shortcut->set_arguments([$i]);
    $controller->add_shortcut($shortcut);
    $shortcutTarget->add_controller($controller);
    $shortcut->get_action()?->activate(0, $shortcutTarget, $shortcut->get_arguments());
    if ($i % 2 === 1) {
        $keep[] = $shortcutTarget;
    }
    unset($list, $listWindow, $factory, $selection, $tree, $strings, $set, $union);
    unset($shortcutTarget, $controller, $shortcut);

    // owner-holding handles (object_hold_owner, BOXED_OWNERS): a composite widget and the private
    // child it handed out, a buffer and one of its iters - dropped together, collected together
    $owner = new \Gtk4\GtkScale(\Gtk4\GtkOrientation::Horizontal, null);
    $gizmo = $owner->get_first_child();
    unset($owner, $gizmo);
    $buffer = new \Gtk4\GtkTextBuffer(null);
    $buffer->set_text('owner');
    $iter = $buffer->get_start_iter();
    unset($buffer);
    $iter->forward_char();
    unset($iter);
    if ($i % 10 === 0) {
        gc_collect_cycles();
    }

    // a snapshot's booked stack (qdata, freed with the snapshot): a blend with its empty node, a
    // refused pop, the snapshot finished and dropped
    $snapshot = new \Gtk4\GtkSnapshot();
    $snapshot->push_blend(\Gtk4\GskBlendMode::Multiply);
    $snapshot->pop();
    $snapshot->pop();
    try {
        $snapshot->pop();
    } catch (\LogicException) {
        $snapshot->to_node();
    }
    unset($snapshot);

    // identity + object property round trip
    $other = new GtkWindow();
    $w->set_property('transient-for', $other);
    if ($w->get_property('transient-for') !== $other) {
        fwrite(STDERR, "identity broken\n");
        exit(1);
    }
    $w->set_property('transient-for', null);

    foreach ($ids as $k => $id) {
        if ($k % 2 === 0) {
            $w->handler_disconnect($id);
        }
    }
    $w->set_title("y$i");

    // mix of lifetimes: some destroyed, some only released, some kept alive
    switch ($i % 4) {
        case 0:
            $w->present();
            $w->destroy();
            break;
        case 1:
            $w->destroy();
            unset($w);
            break;
        case 2:
            unset($w);
            break;
        case 3:
            $keep[] = $w;   // outlives the loop; freed at shutdown
            break;
    }
    unset($other);
}

// main loops: bare loop with idle/timeout sources, then an application run
$loop = new GMainLoop();
$ticks = 0;
GLib::timeout_add(1, function () use (&$ticks, $loop): bool {
    if (++$ticks >= 5) {
        $loop->quit();
        return false;
    }
    return true;
});
$idleRan = false;
GLib::idle_add(function () use (&$idleRan): bool {
    $idleRan = true;
    throw new RuntimeException('expected idle');
});
$loop->run();
// With many windows alive the frame clocks outrank the idle and the timeouts may quit the loop
// first; make sure it has fired (in Log mode) before the mode changes below.
while (!$idleRan) {
    GLib::main_context_iteration(true);
}
// C-driven nested loop: a parked Throwable + a chained one, rethrown by run().
Gtk::set_exception_mode(ExceptionMode::Rethrow);
$nested = new GMainLoop();
GLib::idle_add(function (): bool {
    GLib::timeout_add(0, fn() => throw new RuntimeException('nested 1'));
    GLib::timeout_add(0, fn() => throw new RuntimeException('nested 2'));
    Gtk::testing_iterate_nested(2);
    return false;
});
try {
    $nested->run();
    fwrite(STDERR, "nested rethrow missing\n");
    exit(1);
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'nested 1' || $e->getPrevious()?->getMessage() !== 'nested 2') {
        fwrite(STDERR, "nested chain wrong\n");
        exit(1);
    }
}
// Typed variants: handles nested in handles, accepted, wrapped and refused, cloned and compared.
for ($i = 0; $i < $rounds; $i++) {
    $child = new GVariant('(ia{sv}av)', [$i, ['label' => "item $i"], []]);
    $root = new GVariant('(u(ia{sv}av))', [$i, [0, [], [$child, clone $child]]]);
    $expected = [$i, [0, [], [$child->unpack(), $child->unpack()]]];
    if ($root->unpack() !== $expected || !($child == clone $child)) {
        fwrite(STDERR, "variant round trip wrong\n");
        exit(1);
    }
    $action = Gtk4\GSimpleAction::new_stateful("s$i", null, new GVariant('x', $i));
    $action->set_state(new GVariant('x', $i + 1));
    try {
        $action->set_state(new GVariant('s', 'no'));
        fwrite(STDERR, "variant type mismatch accepted\n");
        exit(1);
    } catch (TypeError) {
    }
    if ($i % 10 === 0) {
        $keep[] = $root;
    }
}
// GValue arguments (GtkDropTarget::drop): a boxed copy in, the held value out, a refusal.
$target = new Gtk4\GtkDropTarget('string', Gtk4\GdkDragAction::COPY);
$dropped = [];
$target->connect('drop', function (Gtk4\GtkDropTarget $t, mixed $value) use (&$dropped): bool {
    $dropped[] = $value;
    return true;
});
for ($i = 0; $i < $rounds; $i++) {
    $target->emit('drop', $i % 2 === 0 ? "drop $i" : $target, 0.0, 0.0);
    try {
        $target->emit('drop', [$i], 0.0, 0.0);
        fwrite(STDERR, "an array crossed as a GValue\n");
        exit(1);
    } catch (TypeError) {
    }
}
if (count($dropped) !== $rounds || $dropped[0] !== 'drop 0' || ($rounds > 1 && $dropped[1] !== $target)) {
    fwrite(STDERR, "GValue drop wrong\n");
    exit(1);
}
$dropped = [];
$target = null;

// Refused arguments after a conversion that allocated: a string list, then an io priority out of
// range, an empty list (a precondition), and a dead callback never made (LSan finds any of them).
$clipboard = Gtk4\GdkDisplay::get_default()?->get_clipboard();
for ($i = 0; $clipboard !== null && $i < $rounds; $i++) {
    foreach ([[['text/plain'], PHP_INT_MAX], [[], 0]] as [$types, $priority]) {
        try {
            $clipboard->read_async($types, $priority, null, static fn() => null);
            fwrite(STDERR, "a refused clipboard read went through\n");
            exit(1);
        } catch (ValueError) {
        }
    }
}
$clipboard = null;

// A PHP subclass built with arguments its C constructor takes over (transfer full): g_object_new()
// copies and refs them itself, so the copy and the reference the C constructor needs must not be
// taken (LSan/valgrind find a leak) nor given back twice (ASan finds the handle's own one freed).
$model = new Gtk4\GListStore('Gtk4\GObject');
$formats = new Gtk4\GdkContentFormats(['text/plain']);
for ($i = 0; $i < $rounds; $i++) {
    $filtered = new class ($model, new Gtk4\GtkCustomFilter(null)) extends Gtk4\GtkFilterListModel {
        public int $round = 0;
    };
    $target = new class ($formats, Gtk4\GdkDragAction::COPY) extends Gtk4\GtkDropTargetAsync {
        public int $round = 0;
    };
    try {
        new Gtk4\GtkDropTargetAsync($formats, -1);   // refused after conversion: nothing taken over leaks
    } catch (ValueError) {
    }
    if ($filtered->get_model() !== $model || $target->get_formats()?->contain_mime_type('text/plain') !== true) {
        fwrite(STDERR, "a subclass lost its constructor arguments\n");
        exit(1);
    }
}
$filtered = $target = null;

// accessible attributes: a reference list GTK takes over (weak refs on its labels), one whose
// target goes away first, one refused halfway through (the part built is freed), and resets
for ($i = 0; $i < $rounds; $i++) {
    $row = new GtkBox(GtkOrientation::Horizontal, 0);
    $name = new GtkLabel("name $i");
    $row->update_property(Gtk4\GtkAccessibleProperty::Label, "row $i");
    $row->update_relation(Gtk4\GtkAccessibleRelation::LabelledBy, [$name, new GtkLabel('gone')]);
    $row->update_relation(Gtk4\GtkAccessibleRelation::ActiveDescendant, $name);
    try {
        $row->update_relation(Gtk4\GtkAccessibleRelation::DescribedBy, [$name, new GObject()]);
    } catch (TypeError) {
    }
    if ($i % 2 === 0) {
        $row->reset_relation(Gtk4\GtkAccessibleRelation::LabelledBy);
        $name = null;
    }
    $row->update_state(Gtk4\GtkAccessibleState::Checked, Gtk4\GtkAccessibleTristate::Mixed);
    $row = $name = null;
}

// callables that capture their own owner: a cycle through C the collector frees (the handle's
// get_gc reports them) - half of them collected here, half left for request shutdown
for ($i = 0; $i < $rounds; $i++) {
    $button = new GtkButton();
    $button->connect('clicked', function () use ($button): void {
        $button->set_label('clicked');
    });
    $area = new Gtk4\GtkDrawingArea();
    $area->set_draw_func(function () use ($area, $button): void {
        $button->set_label((string) $area->get_content_width());
    });
    $filter = null;
    $filter = new Gtk4\GtkCustomFilter(function () use (&$filter): bool {
        return $filter !== null;
    });
    // disconnected first: its finalize untracks it from the owner's index before the next connect may
    // reuse its address
    $gone = $button->connect('notify', function () use ($button): void {
        $button->set_label('notified');
    });
    $button->handler_disconnect($gone);
    // dispose emits `destroy`: not for a pair the collector frees, whose handler goes first
    $button->connect('destroy', function () use ($button, &$keep): void {
        $keep[] = $button;
    });
    // the same for a child handle a collected parent takes along (it holds the box as owner)
    $box = new Gtk4\GtkBox(Gtk4\GtkOrientation::Vertical, 0);
    $box->append(new GtkButton());
    $child = $box->get_first_child();
    $child?->connect('destroy', function () use ($child, &$keep): void {
        $keep[] = $child;
    });
    // and for one GTK does not hold (a stack's pages): dropping its handlers releases the handle
    $stack = new Gtk4\GtkStack();
    $stack->add_child(new Gtk4\GtkLabel('page'));
    $pages = $stack->get_pages();
    assert($pages instanceof GObject);
    $pages->connect('items-changed', function () use ($pages, &$keep): void {
        $keep[] = $pages;
    });
    $pages->connect('notify', function () use ($pages, &$keep): void {
        $keep[] = $pages;
    });
    // clearing one of a collected list box's functions makes GTK ask another: all are disarmed first
    $list = new Gtk4\GtkListBox();
    $list->append(new GtkButton());
    $list->set_filter_func(static fn(): bool => $list->get_visible());
    $list->set_header_func(static function () use ($list, &$keep): void {
        $keep[0] = $list->get_name();
    });
    // a selection GTK made, given up by the label's dispose
    $label = new GtkLabel('selected');
    $label->set_selectable(true);
    $label->activate_action('selection.select-all', null);
    $button->emit('clicked');
    unset($button, $area, $filter, $box, $child, $stack, $pages, $list, $label);
    if ($i % 2 === 0) {
        gc_collect_cycles();
    }
}

Gtk::set_exception_mode(ExceptionMode::Log);
$app = new GtkApplication(null, 1 << 5);
$app->connect('activate', function (GtkApplication $a): void {
    $w = new GtkWindow();
    $w->set_application($a);
    $w->present();
    $w->close();
});
$app->run();

Gtk::set_exception_handler(null);
// per round: two set_title() emissions (+ the throwing vfunc and the throwing shortcut every third
// round), plus the idle source, plus the two nested ones
$expected = 2 * $rounds + 2 * intdiv($rounds, 3) + 1 + 2;
if ($reported !== $expected) {
    fwrite(STDERR, "expected $expected reported exceptions, got $reported\n");
    exit(1);
}

// work GLib does on a thread of its own: in about every tenth round that thread lets go of the
// cancellable or the result last, and the main loop releases the handle - none stays until shutdown
$handles = [];
$answered = 0;
for ($i = 1; $i <= $rounds; $i++) {
    $cancellable = new Gtk4\GCancellable();
    $handles[] = WeakReference::create($cancellable);
    Gtk4\GdkPixbuf::get_file_info_async(
        __DIR__ . '/missing.png',
        $cancellable,
        static function (?object $source, Gtk4\GAsyncResult $result) use (&$handles, &$answered): void {
            $handles[] = WeakReference::create($result);
            $answered++;
        },
    );
    unset($cancellable);
    while ($answered < $i) {
        GLib::main_context_iteration(true);
    }
}
$deadline = microtime(true) + 10;
while (($left = count(array_filter($handles, static fn(WeakReference $h): bool => $h->get() !== null))) > 0) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "$left handles a worker thread let go of were not released\n");
        exit(1);
    }
    GLib::main_context_iteration(false);
    usleep(1000);  // the worker's turn: valgrind runs one thread at a time
}

// a menu whose items PHP answers for, as GTK's menu tracker reads them
$answering = new \PhpGtk4\Tests\Subclass\AnsweringMenu();
$answering->append('stored', 'app.stored');
$answering->section = new Gtk4\GMenu();
for ($i = 0; $i < 10; $i++) {
    Gtk4\GtkPopoverMenu::new_from_model($answering);
}

// a menu that answers a section only when GTK asks whether there is one: the menu keeps that answer
// for GTK's next question (core/model link_answered())
$once = new class extends Gtk4\GMenu {
    public int $asked = 0;

    public function vfunc_get_item_link(int $item_index, string $link): ?Gtk4\GMenuModel
    {
        if ($link !== 'section' || $this->asked++ % 2 !== 1) {
            return null;
        }
        $section = new Gtk4\GMenu();
        $section->append('x', 'app.x');
        return $section;
    }
};
$once->append('a', 'app.a');
for ($i = 0; $i < 10; $i++) {
    Gtk4\GtkPopoverMenu::new_from_model($once);
}

// column view rows only their handles keep, let go at shutdown
require __DIR__ . '/orphan-row.php';

echo "stress ok: $rounds rounds, ", count($keep), " handles alive at shutdown\n";
