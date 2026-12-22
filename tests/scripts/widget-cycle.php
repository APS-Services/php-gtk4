<?php

/**
 * A widget put inside itself, or inside one of its own descendants: GTK walks the widget tree
 * without a cycle check, so each of these hung the process or ended it (SIGSEGV) before the
 * binding refused them. Run by WidgetCycleTest as `widget-cycle.php <case>`, one process per case;
 * prints `<exception class>: <message>` per attempt, `ACCEPTED` for one that went through.
 */

declare(strict_types=1);

use Gtk4\ExceptionMode;
use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\GObject;
use Gtk4\Gtk;
use Gtk4\GtkActionBar;
use Gtk4\GtkAdjustment;
use Gtk4\GtkAspectFrame;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkButton;
use Gtk4\GtkCenterBox;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkEntry;
use Gtk4\GtkExpander;
use Gtk4\GtkFixed;
use Gtk4\GtkFlowBox;
use Gtk4\GtkFrame;
use Gtk4\GtkGrid;
use Gtk4\GtkHeaderBar;
use Gtk4\GtkLabel;
use Gtk4\GtkListBox;
use Gtk4\GtkListHeader;
use Gtk4\GtkListItem;
use Gtk4\GtkListView;
use Gtk4\GtkMenuButton;
use Gtk4\GtkNoSelection;
use Gtk4\GtkNotebook;
use Gtk4\GtkOrientation;
use Gtk4\GtkOverlay;
use Gtk4\GtkPaned;
use Gtk4\GtkPopover;
use Gtk4\GtkRevealer;
use Gtk4\GtkScrollable;
use Gtk4\GtkScrolledWindow;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkStack;
use Gtk4\GtkStringList;
use Gtk4\GtkTextView;
use Gtk4\GtkTextWindowType;
use Gtk4\GtkTooltip;
use Gtk4\GtkViewport;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}

$box = static fn(): GtkBox => new GtkBox(GtkOrientation::Vertical, 0);
$spin = static function (): void {
    $loop = new GMainLoop();
    GLib::timeout_add(300, static function () use ($loop): bool {
        $loop->quit();
        return false;
    });
    $loop->run();
};
$ui = static fn(string $objects): bool => new GtkBuilder()->add_from_string("<interface>$objects</interface>");
// $objects added to a builder that already holds $earlier
$after = static function (string $earlier, string $objects): void {
    $builder = new GtkBuilder();
    $builder->add_from_string("<interface>$earlier</interface>");
    $builder->add_from_string("<interface>$objects</interface>");
};
// a builder whose label l PHP gave $mnemonic, then a button whose child is bound to the mnemonic widget of
// that, $hops times over
$held = static function (GtkWidget $mnemonic, int $hops = 1): void {
    $builder = new GtkBuilder();
    $builder->add_from_string('<interface><object class="GtkLabel" id="l"/></interface>');
    $label = $builder->get_object('l');
    assert($label instanceof GtkLabel);
    $label->set_mnemonic_widget($mnemonic);
    $builder->add_from_string('<interface><object class="GtkButton"><binding name="child">'
        . str_repeat('<lookup name="mnemonic-widget">', $hops) . 'l' . str_repeat('</lookup>', $hops)
        . '</binding></object></interface>');
};
// a GtkBuilderListItemFactory whose own document holds $objects
$inFactory = static fn(string $objects): string => '<object class="GtkBuilderListItemFactory"><property '
    . "name=\"bytes\"><![CDATA[<interface>$objects</interface>]]></property></object>";

// Shows a list whose factory sets up its first item (or a header, a cell) with $put($item, $window).
$inList = static function (Closure $put, string $kind = 'item'): void {
    $factory = new GtkSignalListItemFactory();
    $model = new GtkNoSelection(new GtkStringList(['a']));
    if ($kind === 'cell') {
        $list = new GtkColumnView($model);
        $list->append_column(new GtkColumnViewColumn('c', $factory));
    } else {
        $list = new GtkListView($model, $kind === 'item' ? $factory : new GtkSignalListItemFactory());
        if ($kind === 'header') {
            $list->set_header_factory($factory);
        }
    }
    $window = new GtkWindow();
    $thrown = null;
    $factory->connect('setup', static function (GObject $f, GObject $item) use ($put, $window, &$thrown): void {
        try {
            $put($item, $window);
        } catch (Throwable $e) {
            $thrown = $e;
        }
    });
    $window->set_child($list);
    $window->present();
    for ($i = 0; $i < 5000 && $thrown === null; $i++) {
        GLib::main_context_iteration(false) || usleep(1000);
    }
    $window->destroy();
    throw $thrown ?? new RuntimeException('nothing refused');
};

/** @var array<string, list<Closure(): mixed>> $cases */
$cases = [
    'window-self' => [static fn() => ($w = new GtkWindow())->set_child($w)],
    'box-self' => [static fn() => ($b = $box())->append($b)],
    'box-ancestor' => [static function () use ($box): void {
        [$a, $c] = [$box(), $box()];
        $a->append($c);
        $c->append($a);
    }],
    'property-self' => [static function (): void {
        $button = new GtkButton();
        $button->child = $button;
    }],
    'set-property-ancestor' => [static function (): void {
        [$frame, $button] = [new GtkFrame(null), new GtkButton()];
        $frame->set_child($button);
        $button->set_property('child', $frame);
    }],
    'set-parent-descendant' => [static function () use ($box): void {
        [$a, $c] = [$box(), new GtkButton()];
        $a->append($c);
        $a->set_parent($c);
    }],
    'builder-self' => [
        static fn() => $ui('<object class="GtkWindow" id="a"><property name="child">a</property></object>'),
    ],
    'builder-each-other' => [static fn() => $ui('<object class="GtkButton" id="a"><property name="child">b</property>'
        . '</object><object class="GtkButton" id="b"><property name="child">a</property></object>')],
    'builder-nested' => [static fn() => $ui('<object class="GtkBox" id="a"><child><object class="GtkButton">'
        . '<property name="child">a</property></object></child></object>')],
    // the usual GTK 4 spelling: the child inline as the property's value
    'builder-inline-property' => [static fn() => $ui('<object class="GtkButton" id="a"><property name="child">'
        . '<object class="GtkButton"><property name="child">a</property></object></property></object>')],
    // GTK reads through a <placeholder> as if it were not there
    'builder-placeholder' => [
        static fn() => $ui('<object class="GtkButton" id="a"><property name="child"><placeholder><object '
            . 'class="GtkButton"><property name="child">a</property></object></placeholder></property></object>'),
        static fn() => $ui('<object class="GtkBox" id="a"><child><placeholder><object class="GtkButton">'
            . '<property name="child">a</property></object></placeholder></child></object>'),
    ],
    // GTK names an <object> without an id ___object_N___, counting only those, and resolves the name
    'builder-anonymous' => [
        static fn() => $ui('<object class="GtkLabel" id="l"/><object class="GtkButton">'
            . '<property name="child">___object_1___</property></object>'),
        static fn() => $ui('<object class="GtkLabel"/><object class="GtkButton">'
            . '<property name="child">___object_2___</property></object>'),
    ],
    // GTK builds the cycle before it reaches the markup error after it
    'builder-malformed-tail' => [static fn() => $ui('<object class="GtkBox" id="a"><child><object class="GtkButton">'
        . '<property name="child">a</property></object></child></object></wrong>')],
    // a bound property still gets its initial value from the document first
    'builder-bound' => [static fn() => $ui('<object class="GtkButton" id="c"/><object class="GtkButton" id="a">'
        . '<property name="child" bind-source="c" bind-property="child">b</property></object>'
        . '<object class="GtkButton" id="b"><property name="child">a</property></object>')],
    // the handle a factory gets is no widget: the window the list is in as its child
    'list-item' => [
        static fn() => $inList(static fn(GtkListItem $item, GtkWindow $w) => $item->set_child($w)),
        static fn() => $inList(static function (GtkListItem $item, GtkWindow $w): void {
            $item->child = $w;
        }),
        static fn() => $inList(static function (GtkListHeader $header, GtkWindow $w): void {
            $header->child = $w;
        }, 'header'),
        static fn() => $inList(static fn(GtkColumnViewCell $cell, GtkWindow $w) => $cell->set_child($w), 'cell'),
        static fn() => $inList(static fn(GtkListHeader $header, GtkWindow $w) => $header->set_child($w), 'header'),
        // with a child in place already
        static fn() => $inList(static function (GtkListItem $item, GtkWindow $w): void {
            $item->set_child(new GtkLabel('first'));
            $item->set_child($w);
        }),
        // a window put into the row's child after it went into the row
        static fn() => $inList(static function (GtkListItem $item) use ($box): void {
            $item->set_child($b = $box());
            $b->append(new GtkWindow());
        }),
    ],
    // A window inside a widget: shown before or after, GTK aborted at the next frame
    // (gtk_css_node_validate(): its CSS node has a parent then).
    'window-inside' => [
        static function () use ($box, $spin): void {
            $outer = new GtkWindow();
            $outer->set_child($b = $box());
            $outer->present();
            ($window = new GtkWindow())->present();
            try {
                $b->append($window);
            } finally {
                $spin();
                $window->destroy();
                $outer->destroy();
            }
        },
        static function () use ($box, $spin): void {
            $window = new GtkWindow();
            try {
                $box()->append($window);
            } finally {
                $window->present();
                $spin();
                $window->destroy();
            }
        },
        static function () use ($box): void {
            new GtkWindow()->set_parent($box());
        },
        static function (): void {
            $frame = new GtkFrame(null);
            $frame->child = new GtkWindow();
        },
        static function (): void {
            new GtkButton()->set_property('child', new GtkWindow());
        },
        static fn() => new GtkWindow()->set_titlebar(new GtkWindow()),
        static fn() => new GtkWindow()->insert_after($box(), null),
        static fn() => new GtkWindow()->insert_before($box(), null),
    ],
    // A window placed where no method of the widget takes it: a tooltip's custom widget, what a
    // bound box's create function returns, a GtkBuilder document. Shown, GTK aborted the same way.
    'window-elsewhere' => [
        static function () use ($spin): void {
            ($window = new GtkWindow())->present();
            try {
                new GtkTooltip()->set_custom($window);
            } finally {
                $spin();
                $window->destroy();
            }
        },
        static function () use ($spin): void {
            foreach ([new GtkListBox(), new GtkFlowBox()] as $bound) {
                $outer = new GtkWindow();
                $outer->set_child($bound);
                $outer->present();
                $window = new GtkWindow();
                Gtk::set_exception_handler(static function (Throwable $e): void {
                    echo $e::class, ': ', $e->getMessage(), "\n";
                });
                $bound->bind_model(new GtkStringList(['a']), static fn(): GtkWindow => $window);
                $window->present();
                $spin();
                Gtk::set_exception_handler(null);
                $window->destroy();
                $outer->destroy();
            }
        },
        static fn() => $ui('<object class="GtkBox"><child><object class="GtkWindow"/></child></object>'),
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkFrame">'
            . '<property name="child">w</property></object>'),
        // through an object that is no widget, a stack's page
        static fn() => $ui('<object class="GtkStack"><child><object class="GtkStackPage"><property name="child">'
            . '<object class="GtkWindow"/></property></object></child></object>'),
        // a list store's items are no widgets' children
        static fn() => $ui('<object class="GListStore"><property name="item-type">GtkWindow</property>'
            . '<child><object class="GtkWindow"/></child></object>'),
        // a window as the parent, not the child
        static function (): void {
            $window = new GtkWindow();
            $label = new GtkLabel('x');
            $label->set_parent($window);
            $label->unparent();
            $window->destroy();
        },
    ],
    // a window as the child of the row, cell or header a factory's template sets up: GTK aborted once
    // it was shown in the list
    'builder-factory' => [
        static fn() => $ui($inFactory('<template class="GtkListItem"><property name="child"><object '
            . 'class="GtkWindow"/></property></template>')),
        static fn() => $ui($inFactory('<template class="GtkListItem"><property name="child">w</property></template>'
            . '<object class="GtkWindow" id="w"/>')),
        static fn() => $ui($inFactory('<template class="GtkColumnViewCell"><property name="child"><object '
            . 'class="GtkWindow"/></property></template>')),
        static fn() => $ui($inFactory('<template class="GtkListHeader"><property name="child"><object '
            . 'class="GtkWindow"/></property></template>')),
        static fn() => $ui($inFactory('<object class="GtkWindow" id="w"/><template class="GtkListItem">'
            . '<binding name="child"><constant>w</constant></binding></template>')),
    ],
    // a window a list store or a page outside its stack holds (no widget's child yet), a label names as its
    // mnemonic widget (bound too, or set by PHP) or a widget has as its parent, bound to a button's child, or one
    // filed under the empty id that an empty `child` names; a label the same way, a window the store holds
    // alone, a bound `child` without an initial value next to that window and an entry as the mnemonic widget
    // still build
    'builder-bound-window' => [
        static fn() => $ui('<object class="GListStore"><property name="item-type">GtkWindow</property><child>'
            . '<object class="GtkWindow" id="w"/></child></object><object class="GtkButton"><binding name="child">'
            . '<constant>w</constant></binding></object>'),
        static fn() => $ui('<object class="GtkStackPage"><property name="child"><object class="GtkWindow" id="w"/>'
            . '</property></object><object class="GtkButton"><binding name="child"><constant>w</constant></binding>'
            . '</object>'),
        static fn() => $ui('<object class="GListStore"><property name="item-type">GtkLabel</property><child>'
            . '<object class="GtkLabel" id="l"/></child></object><object class="GtkButton"><binding name="child">'
            . '<constant>l</constant></binding></object>'),
        static fn() => $ui('<object class="GListStore"><property name="item-type">GtkWindow</property><child>'
            . '<object class="GtkWindow"/></child></object>'),
        // through a lookup of a lone page's child, a lookup or bind-property of a label's mnemonic widget spelt
        // with an underscore
        static fn() => $ui('<object class="GtkStackPage" id="p"><property name="child"><object class="GtkWindow"/>'
            . '</property></object><object class="GtkButton"><binding name="child"><lookup name="child">p</lookup>'
            . '</binding></object>'),
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkLabel" id="l"><property '
            . 'name="mnemonic-widget">w</property></object><object class="GtkButton"><binding name="child"><lookup '
            . 'name="mnemonic_widget">l</lookup></binding></object>'),
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkLabel" id="l"><property '
            . 'name="mnemonic-widget">w</property></object><object class="GtkButton"><property name="child" '
            . 'bind-source="l" bind-property="mnemonic_widget" bind-flags="sync-create"/></object>'),
        // a lone page's child by id; the parent of the builder's earlier label, a window
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkStackPage" id="p"><property '
            . 'name="child">w</property></object><object class="GtkButton"><binding name="child"><lookup '
            . 'name="child">p</lookup></binding></object>'),
        static fn() => $after('<object class="GtkLabel" id="l"/>', '<object class="GtkWindow"><property '
            . 'name="child">l</property></object><object class="GtkButton"><binding name="child"><lookup '
            . 'name="parent">l</lookup></binding></object>'),
        // a mnemonic widget bound to the window, then looked up; the same through the builder's earlier label
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkLabel" id="l"><binding '
            . 'name="mnemonic-widget"><constant>w</constant></binding></object><object class="GtkButton"><binding '
            . 'name="child"><lookup name="mnemonic-widget">l</lookup></binding></object>'),
        static fn() => $after('<object class="GtkWindow" id="w"/><object class="GtkLabel" id="l"><property '
            . 'name="mnemonic-widget">w</property></object>', '<object class="GtkButton"><binding name="child">'
            . '<lookup name="mnemonic-widget">l</lookup></binding></object>'),
        // a window filed under the empty id, which an empty `child` names; a bound `child` with no initial value
        // is not that id and still builds
        static fn() => $ui('<object class="GtkWindow" id=""/><object class="GtkButton"><property name="child">'
            . '</property></object>'),
        static fn() => $ui('<object class="GtkWindow" id=""/><object class="GtkLabel" id="l"/><object '
            . 'class="GtkButton"><property name="child" bind-source="l" bind-property="mnemonic-widget" '
            . 'bind-flags="sync-create"/></object>'),
        // ... but one whose initial value is a space (GTK skips only an empty one), and an empty <constant>,
        // which names the empty id (only an empty <lookup> means the binding's own object)
        static fn() => $ui('<object class="GtkWindow" id=""/><object class="GtkLabel" id="l"/><object '
            . 'class="GtkButton"><property name="child" bind-source="l" bind-property="mnemonic-widget" '
            . 'bind-flags="sync-create"> </property></object>'),
        static fn() => $ui('<object class="GtkWindow" id=""/><object class="GtkLabel" id="l"><binding '
            . 'name="mnemonic-widget"><constant></constant></binding></object><object class="GtkButton"><binding '
            . 'name="child"><lookup name="mnemonic-widget">l</lookup></binding></object>'),
        // the bound mnemonic widget again, the button first, then through a chain of three labels last to first
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkButton"><binding name="child">'
            . '<lookup name="mnemonic-widget">l</lookup></binding></object><object class="GtkLabel" id="l"><binding '
            . 'name="mnemonic-widget"><constant>w</constant></binding></object>'),
        static fn() => $ui('<object class="GtkWindow" id="w"/><object class="GtkButton"><binding name="child">'
            . '<lookup name="mnemonic-widget">l3</lookup></binding></object><object class="GtkLabel" id="l3"><property '
            . 'name="mnemonic-widget" bind-source="l2" bind-property="mnemonic-widget" bind-flags="sync-create"/>'
            . '</object><object class="GtkLabel" id="l2"><binding name="mnemonic-widget"><lookup '
            . 'name="mnemonic-widget">l1</lookup></binding></object><object class="GtkLabel" id="l1"><binding '
            . 'name="mnemonic-widget"><constant>w</constant></binding></object>'),
        // a window PHP made the mnemonic widget of the builder's label, directly or through a label of its own;
        // an entry there still builds
        static fn() => $held(new GtkWindow()),
        static function () use ($held): void {
            $own = new GtkLabel('');
            $own->set_mnemonic_widget(new GtkWindow());
            $held($own, 2);
        },
        static fn() => $held(new GtkEntry()),
    ],
    // a PHP getter the check asks for a bound path's step throws (Rethrow mode): the call throws that, no other
    // getter runs after it, and GTK builds nothing
    'builder-throwing-getter' => [
        static function (): void {
            $scrolls = new class extends GtkDrawingArea implements GtkScrollable {
                public bool $throws = true;

                public function get_hadjustment(): null
                {
                    if ($this->throws) {
                        throw new RuntimeException('no adjustment');
                    }
                    echo "a getter ran after the throw\n";
                    return null;
                }

                public function set_hadjustment(?GtkAdjustment $adjustment): void {}

                public function get_vadjustment(): null
                {
                    return null;
                }

                public function set_vadjustment(?GtkAdjustment $adjustment): void {}
            };
            $quiet = new ($scrolls::class)();
            $quiet->throws = false;
            $builder = new GtkBuilder();
            $builder->expose_object('s', $scrolls);
            $builder->expose_object('q', $quiet);
            Gtk::set_exception_mode(ExceptionMode::Rethrow);
            try {
                $builder->add_from_string('<interface><object class="GtkScrollbar" id="b"><binding '
                    . 'name="adjustment"><lookup name="hadjustment">s</lookup></binding></object><object '
                    . 'class="GtkScrollbar"><binding name="adjustment"><lookup name="hadjustment">q</lookup></binding>'
                    . '</object></interface>');
            } finally {
                Gtk::set_exception_mode(ExceptionMode::Log);
                echo $builder->get_object('b') === null ? "nothing built\n" : "built\n";
            }
        },
    ],
    // an id declared twice: GTK stops at the second, after it has put the window w into the box; or
    // declared again in a builder that has a window w, which the frame gets before the label replaces it.
    // Still built: the label declared before the frame names it, a factory's own w (GTK gives it a
    // builder of its own), an unnamed label GTK files under the name an earlier document's unnamed window had,
    // the label w a button gets after a window's transient-for got the window w, and what add_objects_from_*()
    // builds as GTK does (below).
    'builder-duplicate-id' => [
        static fn() => $ui('<object class="GtkBox"><child><object class="GtkWindow" id="w"/></child></object>'
            . '<object class="GtkLabel" id="w"/>'),
        ...array_map(static fn(string $objects): Closure => static function () use ($objects): void {
            $builder = new GtkBuilder();
            $builder->add_from_string('<interface><object class="GtkWindow" id="w"/><object class="GtkLabel"/>'
                . '<object class="GtkWindow"/></interface>');
            $builder->add_from_string("<interface>$objects</interface>");
        }, [
            '<object class="GtkFrame"><property name="child">w</property></object><object class="GtkLabel" id="w"/>',
            '<object class="GtkLabel" id="w"/><object class="GtkFrame"><property name="child">w</property></object>',
            $inFactory('<template class="GtkListItem"><property name="child"><object class="GtkLabel" id="w"/>'
                . '</property></template>'),
            '<object class="GtkBox"><child><object class="GtkLabel"/></child></object>',
            // the first reference (a window's transient-for) gets the builder's window w, the button's child the
            // label w declared in between
            '<object class="GtkWindow"><property name="transient-for">w</property></object>'
                . '<object class="GtkLabel" id="w"/><object class="GtkButton"><property name="child">w</property>'
                . '</object>',
        ]),
        // GTK looks a by-id value up when it builds the value's object: the window w built inside the frame first
        // replaces the builder's label w; the button inside the label w, built first, gets the builder's window w,
        // and so does a label's mnemonic widget the label w declared later does not replace
        static fn() => $after('<object class="GtkLabel" id="w"/>', '<object class="GtkWindow"><property '
            . 'name="child">w</property><property name="transient-for"><object class="GtkWindow" id="w"/></property>'
            . '</object>'),
        static fn() => $after('<object class="GtkWindow" id="w"/>', '<object class="GtkLabel" id="w"><property '
            . 'name="mnemonic-widget"><object class="GtkButton"><property name="child">w</property></object>'
            . '</property></object>'),
        static fn() => $after('<object class="GtkWindow" id="w"/>', '<object class="GtkLabel" id="l"><property '
            . 'name="mnemonic-widget">w</property></object><object class="GtkLabel" id="w"/><object '
            . 'class="GtkButton"><binding name="child"><lookup name="mnemonic-widget">l</lookup></binding></object>'),
        // loaded selectively, from a string and from a file: GTK skips the label w nobody asked for, so the button
        // gets the window w; asked for, the label replaces it
        ...array_map(static fn(array $load): Closure => static function () use ($load): void {
            [$file, $ids] = $load;
            $builder = new GtkBuilder();
            $builder->add_from_string('<interface><object class="GtkWindow" id="w"/></interface>');
            $objects = '<interface><object class="GtkLabel" id="w"/><object class="GtkButton" id="b"><property '
                . 'name="child">w</property></object></interface>';
            if (!$file) {
                $builder->add_objects_from_string($objects, $ids);
                return;
            }
            $path = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-cycle');
            file_put_contents($path, $objects);
            try {
                $builder->add_objects_from_file($path, $ids);
            } finally {
                unlink($path);
            }
        }, [[false, ['b']], [true, ['b']], [false, ['w', 'b']], [true, ['w', 'b']]]),
        // GTK skips a template outside the requested objects without counting it as an unnamed object
        static fn() => new GtkBuilder()->add_objects_from_string('<interface><template/><object class="GtkBox">'
            . '<child><object class="GtkWindow"/></child></object></interface>', ['___object_1___']),
        // ... and counts the unnamed objects it skips: the button's child ___object_2___ is the inline label, not
        // the builder's earlier window
        static function (): void {
            $builder = new GtkBuilder();
            $builder->add_from_string('<interface><object class="GtkLabel"/><object class="GtkWindow"/></interface>');
            $builder->add_objects_from_string(
                '<interface><object class="GtkLabel"/><object class="GtkLabel" id="b">'
                . '<property name="mnemonic-widget"><object class="GtkLabel"/></property></object><object '
                . 'class="GtkButton" id="c"><property name="child">___object_2___</property></object></interface>',
                ['b', 'c'],
            );
        },
        // a requested window inside a box GTK skips stays a toplevel, although the builder has a box under that id
        static function (): void {
            $builder = new GtkBuilder();
            $builder->add_from_string('<interface><object class="GtkBox" id="x"/></interface>');
            $builder->add_objects_from_string('<interface><object class="GtkBox" id="x"><child><object '
                . 'class="GtkWindow" id="w"/></child></object></interface>', ['w']);
            $window = $builder->get_object('w');
            if (!$window instanceof GtkWindow || $window->get_parent() !== null) {
                throw new RuntimeException('the window is no toplevel');
            }
        },
    ],
    // bound to a property that names a widget elsewhere, here the button itself or one around it
    'builder-bound-elsewhere' => [
        static fn() => $ui('<object class="GtkBox" id="b"><child><object class="GtkButton" id="a"><property '
            . 'name="child" bind-source="a" bind-property="parent" bind-flags="sync-create"/>'
            . '</object></child></object>'),
        static fn() => $ui('<object class="GtkWindow"><property name="child"><object class="GtkButton" id="a">'
            . '<property name="child" bind-source="a" bind-property="root" bind-flags="sync-create"/>'
            . '</object></property></object>'),
        static fn() => $ui('<object class="GtkLabel" id="l"><property name="mnemonic-widget">a</property></object>'
            . '<object class="GtkButton" id="a"><binding name="child"><lookup name="mnemonic-widget">l</lookup>'
            . '</binding></object>'),
        // two lookups, the inner one through a <constant>
        static fn() => $ui('<object class="GtkLabel" id="l"><property name="mnemonic-widget">m</property></object>'
            . '<object class="GtkLabel" id="m"><property name="mnemonic-widget">b</property></object>'
            . '<object class="GtkBox" id="b"><child><object class="GtkButton"><binding name="child"><lookup '
            . 'name="mnemonic-widget" type="GtkLabel"><lookup name="mnemonic-widget" type="GtkLabel"><constant>l'
            . '</constant></lookup></lookup></binding></object></child></object>'),
        // the stack inline as the value that names it
        static fn() => $ui('<object class="GtkStackSwitcher" id="s"><property name="stack"><object class="GtkStack">'
            . '<child><object class="GtkButton"><property name="child" bind-source="s" bind-property="stack" '
            . 'bind-flags="sync-create"/></object></child></object></property></object>'),
    ],
    // ... through the builder's earlier label w: its parent, the overlay, becomes the button's child
    'builder-bound-earlier' => [static fn() => $after('<object class="GtkLabel" id="w"/>', '<object '
        . 'class="GtkOverlay"><property name="child">w</property><child type="overlay"><object class="GtkButton">'
        . '<binding name="child"><lookup name="parent">w</lookup></binding></object></child></object>')],
    'builder-bound-constant' => [static fn() => $ui('<object class="GtkButton" id="a"><binding name="child">'
        . '<constant>a</constant></binding></object>')],
    // every container's own way of taking a child, the widget itself as that child
    'every-container' => [
        static fn() => ($w = new GtkActionBar())->pack_start($w),
        static fn() => ($w = new GtkActionBar())->set_center_widget($w),
        static fn() => ($w = new GtkAspectFrame(0.5, 0.5, 1.0, true))->set_child($w),
        static fn() => ($w = $box())->prepend($w),
        static fn() => ($w = $box())->insert_child_after($w, null),
        static fn() => ($w = new GtkButton())->set_child($w),
        static fn() => ($w = new GtkCenterBox())->set_center_widget($w),
        static fn() => ($w = new GtkExpander(null))->set_child($w),
        static fn() => ($w = new GtkExpander(null))->set_label_widget($w),
        static fn() => ($w = new GtkFixed())->put($w, 0.0, 0.0),
        static fn() => ($w = new GtkFlowBox())->append($w),
        static fn() => ($w = new GtkFlowBox())->insert($w, -1),
        static fn() => ($w = new GtkFrame(null))->set_label_widget($w),
        static fn() => ($w = new GtkGrid())->attach($w, 0, 0, 1, 1),
        static fn() => ($w = new GtkHeaderBar())->pack_start($w),
        static fn() => ($w = new GtkHeaderBar())->set_title_widget($w),
        static fn() => ($w = new GtkListBox())->append($w),
        static fn() => ($w = new GtkListBox())->insert($w, -1),
        static fn() => ($w = new GtkListBox())->set_placeholder($w),
        static fn() => ($w = new GtkNotebook())->append_page($w, null),
        static function (): void {
            [$notebook, $page] = [new GtkNotebook(), new GtkBox(GtkOrientation::Vertical, 0)];
            $page->append($notebook);
            $notebook->append_page(new GtkButton(), $page);  // the tab label holds the notebook
        },
        static fn() => ($w = new GtkOverlay())->set_child($w),
        static fn() => ($w = new GtkOverlay())->add_overlay($w),
        static fn() => ($w = new GtkPaned(GtkOrientation::Horizontal))->set_start_child($w),
        static fn() => ($w = new GtkPaned(GtkOrientation::Horizontal))->set_end_child($w),
        static fn() => ($w = new GtkPopover())->set_child($w),
        static function (): void {
            [$popover, $button] = [new GtkPopover(), new GtkMenuButton()];
            $popover->set_child($button);
            $button->set_popover($popover);
        },
        static fn() => ($w = new GtkRevealer())->set_child($w),
        static fn() => ($w = new GtkScrolledWindow())->set_child($w),
        static fn() => ($w = new GtkStack())->add_child($w),
        static fn() => ($w = new GtkTextView())->add_overlay($w, 0, 0),
        static fn() => ($w = new GtkTextView())->set_gutter(GtkTextWindowType::Left, $w),
        static fn() => ($w = new GtkViewport(null, null))->set_child($w),
        static fn() => ($w = new GtkWindow())->set_titlebar($w),
    ],
];

foreach ($cases[$argv[1] ?? ''] ?? [] as $attempt) {
    try {
        $attempt();
        echo "ACCEPTED\n";
    } catch (Throwable $e) {
        echo $e::class, ': ', $e->getMessage(), "\n";
    }
}
echo "done\n";
