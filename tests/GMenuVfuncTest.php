<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\GThemedIcon;
use Gtk4\GtkLabel;
use Gtk4\GtkPopoverMenu;
use Gtk4\GtkWidget;
use PhpGtk4\Tests\Subclass\AnsweringMenu;
use PhpGtk4\Tests\Subclass\RecordingMenu;

/**
 * GMenuModel's six slots, reached from a PHP subclass of GMenu: GMenuModel itself refuses
 * `new` (private constructor, gen/skip.txt), GMenu fills them, and the PHP override sits above both.
 * The attribute slot returns a variant, converted from whatever the override answers.
 */
final class GMenuVfuncTest extends GtkTestCase
{
    public function testEverySlotRunsAndChains(): void
    {
        $menu = new RecordingMenu();
        $menu->append('One', 'app.one');
        $section = new GMenu();
        $menu->append_section('More', $section);

        self::assertSame(2, $menu->get_n_items());
        self::assertTrue($menu->is_mutable());
        self::assertSame('One', $menu->get_item_attribute_value(0, 'label', 's'));
        self::assertSame('app.one', $menu->get_item_attribute_value(0, 'action', null));
        self::assertNull($menu->get_item_link(0, 'section'));
        self::assertSame($section, $menu->get_item_link(1, 'section'));

        self::assertContains('get_n_items', $menu->calls);
        self::assertContains('is_mutable', $menu->calls);
        self::assertContains('get_item_attribute_value(0,label,s)', $menu->calls);
        self::assertContains('get_item_attribute_value(0,action,null)', $menu->calls);
        self::assertContains('get_item_link(1,section)', $menu->calls);
    }

    public function testAnOverrideCanAnswerForItself(): void
    {
        $menu = new class extends GMenu {
            public function vfunc_get_n_items(): int
            {
                return 42;
            }

            public function vfunc_get_item_attribute_value(
                int $item_index,
                string $attribute,
                ?string $expected_type,
            ): mixed {
                return $attribute === 'label' ? "item $item_index" : null;
            }

            public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
            {
                return $link === 'section' ? $this : null;
            }
        };

        self::assertSame(42, $menu->get_n_items());
        self::assertSame('item 7', $menu->get_item_attribute_value(7, 'label', null));
        self::assertNull($menu->get_item_attribute_value(7, 'icon', null));
        self::assertSame($menu, $menu->get_item_link(7, 'section'));  // the claimed count bounds its own answers
    }

    /** GTK reads an item through two slots of its own: PHP answers for the items GMenu does not store. */
    public function testAPopoverShowsTheItemsAnOverrideAnswersFor(): void
    {
        $menu = new AnsweringMenu();
        $menu->append('stored', 'app.stored');
        $menu->section = new GMenu();
        $menu->section->append('in the section', 'app.section');

        self::assertSame('answered 1', $menu->get_item_attribute_value(1, 'label', 's'));
        self::assertSame($menu->section, $menu->get_item_link(2, 'section'));
        self::assertNull($menu->get_item_link(1, 'section'));
        self::assertSame(['stored', 'answered 1', 'in the section'], $this->shownLabels($menu));
    }

    /** PHP reads a plain value, which does not say it was an int64 or an icon's `(sv)`. */
    public function testAnAttributeHandedBackKeepsItsType(): void
    {
        $menu = new AnsweringMenu();
        $menu->append('one', 'app.one(int64 5)');
        $item = new GMenuItem('two', 'app.two');
        $item->set_icon(new GThemedIcon('edit-copy'));
        $menu->append_item($item);

        self::assertSame(5, $menu->get_item_attribute_value(0, 'target', 'x'));
        self::assertNotNull($menu->get_item_attribute_value(1, 'icon', '(sv)'));
        $menu->attributes = ['target' => 6];   // a new value: its type is inferred
        self::assertNull($menu->get_item_attribute_value(0, 'target', 'x'));
        self::assertSame(6, $menu->get_item_attribute_value(0, 'target', 'i'));
    }

    /** A wrong answer goes to the exception handler, and the item shows what came before it. */
    public function testAWrongTableIsReported(): void
    {
        $menu = new AnsweringMenu();
        $menu->attributes = ['label' => 'kept', 'not a name' => 'x'];
        $captured = $this->captureHandlerException(function () use ($menu): void {
            self::assertSame('kept', $menu->get_item_attribute_value(0, 'label', null));
        });
        self::assertStringContainsString('must be keyed by names of letters, digits and dashes', $captured[0] ?? '');

        $menu->attributes = ["label\0z" => 'x'];
        $captured = $this->captureHandlerException(function () use ($menu): void {
            self::assertNull($menu->get_item_attribute_value(0, 'label', null));
        });
        self::assertStringContainsString('must be keyed by names', $captured[0] ?? '');

        // @phpstan-ignore assign.propertyType (the wrong value is the point)
        $menu->links = ['section' => 'no menu'];
        $captured = $this->captureHandlerException(function () use ($menu): void {
            self::assertNull($menu->get_item_link(0, 'section'));
        });
        self::assertStringContainsString('must hold only GMenuModel, string given', $captured[0] ?? '');
    }

    public function testTheNativeTablesHoldWhatGMenuStores(): void
    {
        $section = new GMenu();
        $menu = new AnsweringMenu();
        $menu->append_section('More', $section);

        self::assertSame(['label' => 'More'], $menu->vfunc_get_item_attributes(0));
        self::assertSame(['section' => $section], $menu->vfunc_get_item_links(0));
        self::assertSame(['label' => 'More'], $menu->native_attributes(0));
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be the position of an item the menu stores');
        $menu->native_attributes(1);
    }

    /** @return list<string> the text of every label in a popover showing $menu */
    private function shownLabels(GMenu $menu): array
    {
        $labels = [];
        $collect = function (GtkWidget $widget) use (&$collect, &$labels): void {
            if ($widget instanceof GtkLabel && $widget->get_text() !== '') {
                $labels[] = $widget->get_text();
            }
            for ($child = $widget->get_first_child(); $child !== null; $child = $child->get_next_sibling()) {
                $collect($child);
            }
        };
        $collect(GtkPopoverMenu::new_from_model($menu));

        return $labels;
    }

    /** Calling the native slot on a plain GMenu is chaining from nowhere: refused, not a crash. */
    public function testTheNativeSlotIsForChainingOnly(): void
    {
        $this->expectException(\LogicException::class);
        new GMenu()->vfunc_get_n_items();
    }

    public function testTheNativeTablesAreForChainingOnly(): void
    {
        $menu = new GMenu();
        $menu->append('One', 'app.one');
        $this->expectException(\LogicException::class);
        $menu->vfunc_get_item_attributes(0);
    }
}
