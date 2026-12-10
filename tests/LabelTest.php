<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GdkDisplay;
use Gtk4\GtkButton;
use Gtk4\GtkJustification;
use Gtk4\GtkLabel;
use Gtk4\PangoEllipsizeMode;

/** GtkLabel beyond text in / text out: markup, mnemonics, layout enums (generated wave 0 API). */
final class LabelTest extends GtkTestCase
{
    public function testMarkupIsStrippedFromText(): void
    {
        $l = new GtkLabel();
        $l->set_use_markup(true);
        $l->set_label('<b>bold</b> and plain');
        self::assertTrue($l->get_use_markup());
        self::assertSame('<b>bold</b> and plain', $l->get_label(), 'get_label() keeps the markup');
        self::assertSame('bold and plain', $l->get_text(), 'get_text() is what is displayed');
    }

    public function testMnemonicKeyvalComesFromTheUnderscore(): void
    {
        $l = GtkLabel::new_with_mnemonic('_Quit');
        self::assertSame(ord('Q'), $l->get_mnemonic_keyval(), 'GDK_KEY_Q is the ASCII code of the letter as written');
        self::assertSame('Quit', $l->get_text(), 'the underscore is not part of the text');

        $target = new GtkButton();
        $l->set_mnemonic_widget($target);
        self::assertSame($target, $l->get_mnemonic_widget());
        $l->set_mnemonic_widget(null);
        self::assertNull($l->get_mnemonic_widget());
    }

    public function testLayoutEnumsRoundTrip(): void
    {
        $l = new GtkLabel();
        $l->set_justify(GtkJustification::Right);
        self::assertSame(GtkJustification::Right, $l->get_justify());
        $l->set_ellipsize(PangoEllipsizeMode::Middle);
        self::assertSame(PangoEllipsizeMode::Middle, $l->get_ellipsize(), 'a Pango enum works like a GTK one');
        $l->set_xalign(0.25);
        self::assertEqualsWithDelta(0.25, $l->get_xalign(), 1e-6);
        $l->set_lines(3);
        self::assertSame(3, $l->get_lines());
        // property access sees the same enum instance
        self::assertSame(GtkJustification::Right, $l->justify);
    }

    public function testWrapAndWidthChars(): void
    {
        $l = new GtkLabel();
        self::assertFalse($l->get_wrap());
        $l->set_wrap(true);
        $l->set_max_width_chars(12);
        $l->set_width_chars(4);
        self::assertTrue($l->get_wrap());
        self::assertSame(12, $l->get_max_width_chars());
        self::assertSame(4, $l->get_width_chars());
    }

    /**
     * A selection is the display's primary selection, and only unrealize took a label's content
     * off that clipboard: a label that was never shown left it there when it went, and GTK before
     * 4.14.6 left the content pointing at the freed label - the next claim on the clipboard, a
     * WebKit task in a later main loop iteration, wrote into it (issue 96).
     */
    public function testALabelThatGoesGivesUpThePrimarySelection(): void
    {
        $primary = GdkDisplay::get_default()?->get_primary_clipboard();
        self::assertNotNull($primary);
        $label = new GtkLabel('hello world');
        $label->set_selectable(true);
        $label->select_region(0, 5);
        self::assertSame([0, 5], $label->get_selection_bounds());
        self::assertNotNull($primary->get_content(), 'the selection is the primary selection');

        $gone = \WeakReference::create($label);
        unset($label);

        self::assertNull($gone->get());
        self::assertNull($primary->get_content(), 'and went with the label');
    }

    /** The next label's claim is what met the freed one: it is an ordinary claim now. */
    public function testASecondLabelTakesThePrimarySelectionOver(): void
    {
        $primary = GdkDisplay::get_default()?->get_primary_clipboard();
        self::assertNotNull($primary);
        $first = new GtkLabel('first');
        $first->set_selectable(true);
        $first->select_region(0, 5);
        unset($first);

        $second = new GtkLabel('second');
        $second->set_selectable(true);
        $second->select_region(0, 3);

        self::assertSame([0, 3], $second->get_selection_bounds());
        self::assertNotNull($primary->get_content());
        // made selectable again, a label has a new content provider: that one is given up too
        $second->set_selectable(false);
        $second->set_selectable(true);
        $second->select_region(1, 4);
        unset($second);
        self::assertNull($primary->get_content());
    }
}
