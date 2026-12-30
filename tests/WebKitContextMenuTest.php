<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GtkLabel;
use Gtk4\WebKitContextMenu;
use Gtk4\WebKitContextMenuAction;
use Gtk4\WebKitContextMenuItem;

/** A WebKit context menu built from a list of items (GIR's GList, a PHP list here). */
final class WebKitContextMenuTest extends GtkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Features::requires('webkit');
    }

    public function testAMenuTakesItsItemsAsAList(): void
    {
        $copy = WebKitContextMenuItem::new_from_stock_action(WebKitContextMenuAction::Copy);
        $menu = WebKitContextMenu::new_with_items([$copy, WebKitContextMenuItem::new_separator()]);
        self::assertSame(2, $menu->get_n_items());
        self::assertSame($copy, $menu->first());
        self::assertSame(WebKitContextMenuAction::Copy, $menu->get_items()[0]->get_stock_action());
        self::assertSame(0, WebKitContextMenu::new_with_items([])->get_n_items());
    }

    public function testAMenuRefusesWhatIsNoItem(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be a list of WebKitContextMenuItem, Gtk4\GtkLabel found in it');
        WebKitContextMenu::new_with_items([new GtkLabel()]);
    }
}
