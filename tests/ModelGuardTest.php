<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\GListStore;
use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\Gtk;
use Gtk4\GtkNoSelection;
use Gtk4\GtkPopoverMenuBar;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextView;
use Gtk4\PhpValue;
use PhpGtk4\Tests\Subclass\ArrayModel;
use PhpGtk4\Tests\Subclass\ClaimingMenu;
use PhpGtk4\Tests\Subclass\CountedMenu;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A model handed what is not its own or what contradicts it: a GtkTextMark of another buffer
 * (deleting or moving it unlinked it from the wrong tree, and freeing the other buffer aborted),
 * a GMenu that contains itself (a GtkPopoverMenu showing it recursed until SIGSEGV or aborted in
 * GTK's menu tracker) or is asked for an item it does not store, an items-changed with counts the
 * model does not have or GTK was not told of (a GtkListView or a menu tracker read past its rows,
 * SIGSEGV, or aborted), a change from a handler of items-changed that a view connected after the
 * handler has not heard of yet (it was told of rows that were gone, SIGSEGV). The refusals run in a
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
        $length = 'ValueError: Gtk4\GtkTextBuffer::vfunc_insert_text(): Argument #3 ($new_text_length) must be -1 '
            . 'or a byte length of the text that cuts no UTF-8 character in half';
        yield 'a text shorter than the length given with it' => ['text-slot-length', [
            $length,
            $length,
            $length,
            $length,
            'ACCEPTED',
        ]];
        $stale = "php-gtk4: a handler of '%s' changed the buffer's text and left the signal's GtkTextIter stale, "
            . 'so the signal stops there; give the iterator its new place with GtkTextIter::assign()';
        yield 'a text handler that leaves its iterator stale' => ['text-stale-handler', [
            sprintf($stale, 'insert-text'),
            'insert-text: ""',
            sprintf($stale, 'delete-range'),
            'delete-range: ""',
            sprintf($stale, 'delete-range'),
            'delete-range: "01X23456789\nabc"',
            sprintf($stale, 'apply-tag'),
            'apply-tag: ""',
            sprintf($stale, 'insert-child-anchor'),
            'insert-child-anchor: ""',
            'insert-text: "xyz"',   // the handler gave its iterator a new place
            'insert-text: ""',      // connect_after(): the text was in by then
            'mark-set: ""',
        ]];
        $null = 'ValueError: Gtk4\\GObject::emit(): Argument #%d must be a GtkTextIter, not null';
        yield 'a null iterator for extend-selection' => ['text-extend-selection-null', [
            sprintf($null, 3),
            sprintf($null, 4),
            sprintf($null, 5),
            'ACCEPTED',
        ]];
        // they take over or compare the struct; get_text() and 19 more read NULL
        yield 'a method called on a stale iterator' => ['text-stale-self', ['assign', 'equal']];
        $menu = 'ValueError: Gtk4\GMenu::%s(): Argument #%d ($%s) must not be this menu, contain it or itself, '
            . 'or nest more than 1000 deep';
        $item = 'ValueError: Gtk4\GMenu::%s(): Argument #%d ($item) must not link to this menu or a menu containing it '
            . 'or itself';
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
        yield 'a menu that answers get_item_link() alone' => ['menu-answering-one-slot', [
            'kept',
            'new',
            'one, one, below',
            'one, a',
            'from one of two',
        ]];
        yield 'a menu that answers a section only the time GTK asks whether there is one' => [
            'menu-answering-a-section-once',
            ['x'],
        ];
        yield 'two items that each answer a section only the time GTK asks whether there is one' => [
            'menu-answering-sections-once',
            ['x, y'],
        ];
        yield 'a menu that throws once GTK takes the links of the section it was told of' => [
            'menu-throwing-after-a-section',
            ['RuntimeException: asked again', 'x'],
        ];
        yield 'a change to the menu drops the section GTK was told of' => ['menu-section-forgotten-on-a-change', [
            'none',
        ]];
        yield 'a menu hiding from get_item_link() the submenu that closes a loop' => ['menu-hiding-a-link', [
            sprintf($menu, 'append_submenu', 2, 'submenu'),
        ]];
        yield 'a menu that claims no items while it stores a link back' => ['menu-hiding-its-items', [
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            sprintf($menu, 'append_section', 2, 'section'),
            sprintf($item, 'append_item', 1),
            sprintf($menu, 'append_submenu', 2, 'submenu'),
            'ACCEPTED',
        ]];
        $shown = 'ValueError: Gtk4\%s::%s(): Argument #%d ($%s) must not contain itself or nest more than '
            . '1000 deep, through its own links or those of a menu in it';
        $written = 'ValueError: Gtk4\%s: the menu must not contain itself or nest more than 1000 deep, through its own '
            . 'links or those of a menu in it';
        $itself = 'the menu contains itself or nests more than 1000 deep, through its own links or those of a menu in it';
        yield 'a menu that answers a link with itself, wherever GTK takes one' => ['menu-answering-itself', [
            sprintf($shown, 'GtkPopoverMenu', 'new_from_model', 1, 'model'),
            sprintf($shown, 'GtkPopoverMenuBar', 'new_from_model', 1, 'model'),
            sprintf($shown, 'GtkPopoverMenu', 'set_menu_model', 1, 'model'),
            sprintf($shown, 'GtkMenuButton', 'set_menu_model', 1, 'menu_model'),
            sprintf($shown, 'GtkLabel', 'set_extra_menu', 1, 'model'),
            sprintf($written, 'GtkMenuButton::$menu_model'),
            sprintf($written, 'GtkText::$extra_menu'),
            'ValueError: Gtk4\GtkBuilder::add_from_string(): Argument #1 ($buffer) must not hold a menu that contains '
                . 'itself or nests more than 1000 deep (line 1)',
            sprintf($menu, 'append_section', 2, 'section'),
        ]];
        $ui = 'ValueError: Gtk4\GtkBuilder::add_from_string(): Argument #1 ($buffer) must not hold a menu that contains '
            . 'itself or nests more than 1000 deep (line 1)';
        yield 'such a menu as the constant of a binding' => ['menu-answering-itself-in-ui', [$ui, $ui]];
        yield 'such a menu as the menubar' => ['menu-answering-itself-as-menubar', [
            sprintf($shown, 'GtkApplication', 'set_menubar', 1, 'menubar'),
        ]];
        yield 'a finite menu, and one too deep' => ['menu-nested-deep', [
            'ACCEPTED',
            sprintf($shown, 'GtkPopoverMenu', 'new_from_model', 1, 'model'),
        ]];
        yield 'two menus that answer their submenu with each other' => ['menu-answering-each-other', [
            sprintf($shown, 'GtkPopoverMenu', 'new_from_model', 1, 'model'),
        ]];
        yield 'a menu that answers a new menu each time' => ['menu-answering-anew', [
            sprintf($shown, 'GtkPopoverMenu', 'new_from_model', 1, 'model'),
            sprintf($shown, 'GtkPopoverMenu', 'new_from_model', 1, 'model'),
        ]];
        yield 'a shown menu that answers itself later' => ['menu-answering-itself-later', [
            "LogicException: items_changed(): $itself",
            "LogicException: GObject::emit(): $itself",
        ]];
        $answer = 'ValueError: GMenuModel::vfunc_get_item_%s(): Return value must not be this menu, contain it or '
            . 'itself, or nest more than 1000 deep';
        yield 'a shown menu that answers itself for what it appends' => ['menu-answering-itself-on-append', [
            sprintf($answer, 'link'),
            sprintf($answer, 'links'),
            'bool(true)',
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
        $emitGone = 'ValueError: Gtk4\GObject::emit(): Argument #3 plus argument #2 (the position) must not pass the '
            . 'end of the model as last announced';
        $early = 'ValueError: Gtk4\GObject::emit(): Argument #4 plus the count a view was told, less argument #3, must be '
            . 'the model\'s count now (%d items): announce a change after it is made, all of it at once, and none without '
            . '(views told different counts take none)';
        yield 'a change to a model PHP implements announced before it is made' => ['php-model-announced-early', [
            sprintf($early, 3),
            'ACCEPTED',
            sprintf($early, 4),
            'ACCEPTED',
        ]];
        yield 'more items gone from a model PHP implements than a list view has' => ['php-model-items-removed', [
            $emitGone,
            $emitGone,
            'ACCEPTED',
            $emitGone,
            'ACCEPTED',
        ]];
        yield 'more items gone than the first of two views has' => ['second-view-told-more', [
            $emitGone,
            sprintf($early, 0),
            'ACCEPTED',
        ]];
        yield 'a change right for the second of two views only' => ['second-view-right-only', [sprintf($early, 3)]];
        yield 'a change right for both of two views' => ['second-view-agrees', ['ACCEPTED']];
        yield 'more items gone than the view that stayed has' => ['second-view-gone', [$emitGone, 'ACCEPTED']];
        yield 'more items gone after a handler of PHP came and went' => ['php-handler-gone', [$emitGone, 'ACCEPTED']];
        yield 'more items gone while a fiber still counts' => ['count-in-a-fiber', [$emitGone, 'ACCEPTED']];
        $gone = 'ValueError: Gtk4\GMenuModel::items_changed(): Argument #2 ($removed) plus $position must not pass the '
            . 'end of the menu as last announced';
        $fewer = 'LogicException: %s(): vfunc_get_n_items() showed GTK fewer items than the menu stores, '
            . 'and not the one at this position - announce them with items_changed() first';
        yield 'a menu that shows fewer items than it stores' => ['menu-showing-fewer', [
            $gone,
            $emitGone,
            sprintf($fewer, 'append'),
            sprintf($fewer, 'insert_section'),
            sprintf($fewer, 'remove'),
            sprintf($fewer, 'remove_all'),
            'ACCEPTED',
            'ACCEPTED',
            'ACCEPTED',
        ]];
        yield 'many views of one model' => ['many-views', ['quick']];
        yield 'a menu in one context menu after another' => ['menu-in-one-after-another', ['ACCEPTED']];
        yield 'a menu whose attributes throw next to a section' => ['menu-attributes-throwing', [
            'RuntimeException: no label',
        ]];
        yield 'a link that goes while it is checked' => ['menu-link-by-reference', ['ACCEPTED']];
        $index = 'ValueError: Gtk4\GMenuItem::new_from_model(): Argument #2 ($item_index) must be the position of an item';
        yield 'an item made from a position without one' => ['menu-item-of-no-index', [$index, $index, $index, 'ACCEPTED']];
        yield 'an item gone that the first of two menu bars never had' => ['menu-in-two-bars', [$gone]];
        yield 'an item gone that the first of two popovers never had' => ['menu-in-two-popovers', [
            sprintf($fewer, 'remove'),
        ]];
        $answering = 'LogicException: append(): GTK is iterating this Php__AnsweringLate for the callback of '
            . 'GMenuModel::vfunc_get_item_%s, which is still running - change it after the callback returns';
        yield 'a menu changed while it answers for an item' => ['menu-changed-while-answering', [
            sprintf($answering, 'attributes'),
            'ACCEPTED',
            sprintf($answering, 'links'),
            'ACCEPTED',
            sprintf($answering, 'link'),
            'ACCEPTED',
        ]];
        $parent = 'LogicException: append(): GTK may be iterating this GMenu for the callback of '
            . 'GMenuModel::vfunc_get_item_%s, which is still running - change it after the callback returns';
        yield 'a menu changed while a section of it answers for an item' => ['menu-section-changes-its-parent', [
            sprintf($parent, 'attributes'),
            'ACCEPTED',
            sprintf($parent, 'links'),
            'ACCEPTED',
            sprintf($parent, 'link'),
            'ACCEPTED',
        ]];
        $again = 'LogicException: %s(): a handler of items-changed on this %s is running, and one GTK connected after '
            . 'it has not heard of the change yet - change it after the handler returns, or connect the handler later';
        yield 'a list changed again before its view heard of the change' => ['handler-before-view-strings', [
            sprintf($again, 'splice', 'GtkStringList'),
            '3',
            'ACCEPTED',
            '4',
        ]];
        yield 'a store changed again before its view heard of the change' => ['handler-before-view-store', [
            sprintf($again, 'remove_all', 'GListStore'),
            '1',
            'ACCEPTED',
            '2',
        ]];
        yield 'a store spliced again before its view heard of the change' => ['handler-before-view-store-splice', [
            sprintf($again, 'splice', 'GListStore'),
            '1',
            'ACCEPTED',
            '2',
        ]];
        yield 'a menu changed again before its popover heard of the change' => ['handler-before-view-menu', [
            sprintf($again, 'remove_all', 'GMenu'),
            '2',
            'ACCEPTED',
            '3',
        ]];
        yield 'a PHP model announcing again before its view heard of the change' => ['handler-before-view-php-model', [
            'LogicException: emit(): a handler of items-changed on this Php__PhpGtk4__Tests__Subclass__ArrayModel is '
                . 'running, and one GTK connected after it has not heard of the change yet - announce it after the '
                . 'handler returns, and keep the items as last announced until then',
            '3',
            'ACCEPTED',
            '4',
        ]];
        yield 'a list changed again before the view of its selection model heard of the change' => [
            'handler-of-a-selection-before-view',
            [
                'LogicException: splice(): a handler of items-changed on a GtkNoSelection over this model is running, '
                    . 'and one GTK connected after it has not heard of the change yet - change it after the handler '
                    . 'returns, or connect the handler later',
                '3',
                'ACCEPTED',
                '4',
            ],
        ];
        yield 'a list changed again by a handler connected after the class handler' => [
            'handler-after-class-handler',
            ['ACCEPTED', '0', 'ACCEPTED', '1'],
        ];
        yield 'another list changed by a handler connected before the view' => [
            'handler-changes-another-list',
            ['ACCEPTED', '2 2'],
        ];
        yield 'a list changed again by a handler connected after its view' => [
            'handler-after-view',
            ['ACCEPTED', '0', 'ACCEPTED', '1'],
        ];
        yield 'a list changed again by a handler without a view' => [
            'handler-without-view',
            ['ACCEPTED', '0', 'ACCEPTED', '1'],
        ];
        yield 'a list changed while a menu answers for an item' => ['menu-answering-changes-a-list', ['ACCEPTED']];
        yield 'a menu announcing a change while it answers for an item' => ['menu-announced-while-answering', [
            'LogicException: emit(): GTK is iterating this Php__AnnouncingLate for the callback of '
                . 'GMenuModel::vfunc_get_item_attributes, which is still running - change it after the callback returns',
            $emitGone,
        ]];
        $inLinks = 'LogicException: %s(): GTK is iterating this Php__AnnouncingInLinks for the callback of '
            . 'GMenuModel::vfunc_get_item_links, which is still running - change it after the callback returns';
        yield 'a menu announcing a change while it answers for its links' => ['menu-announced-in-its-links', [
            sprintf($inLinks, 'items_changed'),
            sprintf($inLinks, 'emit'),
        ]];
        $menuPast = 'ValueError: Gtk4\GMenuModel::items_changed(): Argument #3 ($added) must not be negative, and '
            . '$position plus it must not pass the end of the menu (get_n_items())';
        $twiceInBar = 'LogicException: %s(): the menu is a section twice in a GtkPopoverMenuBar, which GTK crashes on '
            . 'when it changes - use a second menu with the same items for one';
        yield 'a menu that is a section twice in a menu bar' => ['menu-section-twice-in-bar', [
            sprintf($twiceInBar, 'remove'),
            sprintf($twiceInBar, 'append'),
            sprintf($twiceInBar, 'prepend'),
            sprintf($twiceInBar, 'insert'),
            sprintf($twiceInBar, 'items_changed'),
            sprintf($twiceInBar, 'remove'),
            'ACCEPTED',
            sprintf($twiceInBar, 'remove_all'),
        ]];
        yield 'a menu that is a section twice in a popover, or a submenu twice in a bar' => [
            'menu-section-twice-elsewhere',
            ['ACCEPTED', 'ACCEPTED', 'ACCEPTED', 'ACCEPTED', 'ACCEPTED'],
        ];
        $ownPage = 'LogicException: %s(): the item is a submenu labelled like the submenu it sits in, which a sliding '
            . 'GtkPopoverMenu crashes on when it is removed - give it another label, or show the menu with '
            . 'GtkPopoverMenuFlags::NESTED';
        $pageTwice = 'Gtk: While adding page: duplicate child name in GtkStack: %s';
        yield 'a submenu labelled like the submenu it sits in' => ['menu-submenu-in-its-namesake', [
            sprintf($pageTwice, 'Sub'),
            sprintf($ownPage, 'remove'),
            sprintf($ownPage, 'remove_all'),
            'ACCEPTED',
            sprintf($pageTwice, 'Sub'),
            sprintf($ownPage, 'remove'),
            sprintf($pageTwice, 'main'),
            sprintf($ownPage, 'remove'),
            sprintf($pageTwice, 'Sub'),
            sprintf($ownPage, 'remove'),
            sprintf($pageTwice, 'Sub'),
            sprintf($ownPage, 'items_changed'),
        ]];
        yield 'menus a menu answers afresh, met one after another' => ['menu-answering-fresh-sections', [
            'ACCEPTED',
            sprintf($pageTwice, 'Sub'),
            sprintf($ownPage, 'remove'),
        ]];
        yield 'an answer that drops the bar or the menu being walked' => ['menu-answer-drops-what-is-walked', [
            'dropped the bar',
            'ACCEPTED',
            'dropped the menu',
            'ACCEPTED',
        ]];
        yield 'a submenu labelled like another, or nested' => ['menu-submenu-in-another', [
            'ACCEPTED',
            'ACCEPTED',
            sprintf($pageTwice, 'Sub'),
            'ACCEPTED',
            sprintf($pageTwice, 'Sub'),
            'ACCEPTED',
            'ACCEPTED',
            sprintf($pageTwice, 'Sub'),
            'ACCEPTED',
            'ACCEPTED',
        ]];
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

    /** PHP's get_n_items() is not called any more then, which GLib's log says; the view keeps its rows. */
    public function testAListViewMayOutliveTheScript(): void
    {
        $out = $this->runCase('list-view-at-the-end');
        self::assertContains('done', $out, implode("\n", $out));  // GLib's log may come first
        self::assertStringNotContainsString('assertion failed', implode("\n", $out));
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

    /** What nobody was told, nobody relies on: a model may be filled without a word while no view has it. */
    public function testAModelRefilledWhileNoViewHasItMayAnnounceAllOfIt(): void
    {
        $model = new ArrayModel();
        $model->push('a');
        $model->connect('items-changed', fn() => null);   // stays when the view lets go
        $view = new GtkNoSelection($model);
        self::assertSame(1, $view->get_n_items());
        $view->set_model(null);
        $model->fill(5);
        $view->set_model($model);
        self::assertSame(5, $view->get_n_items());
        $model->fill(1);
        $model->emit('items-changed', 0, 5, 1);
        self::assertSame(1, $view->get_n_items());

        // a handler PHP connects was told nothing by the view that came before it
        $later = new ArrayModel();
        $later->push('a');
        $view->set_model($later);
        $view->set_model(null);
        $later->fill(5);
        $heard = [];
        $later->connect('items-changed', function (ArrayModel $m, int ...$counts) use (&$heard): void {
            $heard = $counts;
        });
        $later->fill(1);
        $later->emit('items-changed', 0, 5, 1);
        self::assertSame([0, 5, 1], $heard);

        // GMenu's own count is asked between a change and its announcement: that is no look of GTK's
        $menu = new CountedMenu();
        $menu->shown = 3;
        $menu->connect('items-changed', function (GMenu $m, int ...$counts) use (&$seen): void {
            $seen = $counts;
        });
        $menu->shown = 1;
        $menu->items_changed(0, 3, $menu->get_n_items());
        self::assertSame([0, 3, 1], $seen);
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

    /** What a PHP answer inside a state check threw (Rethrow mode) is what the call throws, not a refusal over it. */
    public function testAThrowingPhpAnswerIsWhatAStateCheckThrows(): void
    {
        $links = new class extends GMenu {
            public static bool $throws = false;

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return self::$throws ? throw new \RuntimeException("no $link") : parent::vfunc_get_item_link($item_index, $link);
            }
        };
        $links->append_submenu('File', new GMenu());
        $changed = new GMenu();
        $changed->append_submenu('Edit', new GMenu());
        $top = new GMenu();
        $top->append_section(null, $links);
        $top->append_section(null, $changed);
        $bar = GtkPopoverMenuBar::new_from_model($top);  // the walk of menu_twice_in_bar() asks $links
        $links::$throws = true;
        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $thrown = [];
            $calls = [
                fn() => $changed->append_submenu('View', new GMenu()),
                fn() => $links->items_changed(0, 1, 1),  // menu_is_endless() asks first, through its links
            ];
            foreach ($calls as $call) {
                try {
                    $call();
                    $thrown[] = 'ACCEPTED';
                } catch (\Throwable $e) {
                    $thrown[] = $e::class . ': ' . $e->getMessage() . ($e->getPrevious() === null ? '' : ' after another');
                }
            }
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
            $links::$throws = false;
        }
        self::assertSame(['RuntimeException: no section', 'RuntimeException: no section'], $thrown);
        self::assertSame(1, $changed->get_n_items());
        unset($bar);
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

        self::assertFalse($status['running'], "the process never ended:\n$out");
        if ($status['exitcode'] === 77) {
            self::markTestSkipped('no display');
        }
        self::assertSame(0, $status['exitcode'], "the process ended with {$status['exitcode']}"
            . ($status['signaled'] ? " (signal {$status['termsig']})" : '') . ":\n$out");
        return explode("\n", trim($out));
    }
}
