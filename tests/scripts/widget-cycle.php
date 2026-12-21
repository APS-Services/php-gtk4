<?php

/**
 * A widget put inside itself, or inside one of its own descendants: GTK walks the widget tree
 * without a cycle check, so each of these hung the process or ended it (SIGSEGV) before the
 * binding refused them. Run by WidgetCycleTest as `widget-cycle.php <case>`, one process per case;
 * prints `<exception class>: <message>` per attempt, `ACCEPTED` for one that went through.
 */

declare(strict_types=1);

use Gtk4\GLib;
use Gtk4\GMainLoop;
use Gtk4\GObject;
use Gtk4\Gtk;
use Gtk4\GtkActionBar;
use Gtk4\GtkAspectFrame;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkButton;
use Gtk4\GtkCenterBox;
use Gtk4\GtkColumnView;
use Gtk4\GtkColumnViewCell;
use Gtk4\GtkColumnViewColumn;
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
use Gtk4\GtkScrolledWindow;
use Gtk4\GtkSignalListItemFactory;
use Gtk4\GtkStack;
use Gtk4\GtkStringList;
use Gtk4\GtkTextView;
use Gtk4\GtkTextWindowType;
use Gtk4\GtkTreeExpander;
use Gtk4\GtkViewport;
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
        // a window further down in the child; not the list's own, which GTK warns about once it is in a box
        static fn() => $inList(static function (GtkListItem $item) use ($box): void {
            [$outer, $inner] = [$box(), $box()];
            $outer->append($inner);
            $inner->append(new GtkWindow());
            $item->set_child($outer);
        }),
        static fn() => $inList(static function (GtkListItem $item): void {
            $expander = new GtkTreeExpander();
            $expander->set_child(new GtkWindow());
            $item->child = $expander;
        }),
        static fn() => $inList(static function (GtkColumnViewCell $cell) use ($box): void {
            ($b = $box())->append(new GtkWindow());
            $cell->set_child($b);
        }, 'cell'),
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
