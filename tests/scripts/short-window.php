<?php

/** Shows a window with a menu for a moment and ends. Run by ShutdownTest. */

declare(strict_types=1);

use Gtk4\GLib;
use Gtk4\GMenu;
use Gtk4\Gtk;
use Gtk4\GtkMenuButton;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}
$menu = new GMenu();
$menu->append('a', 'app.a');
$button = new GtkMenuButton();
$button->set_menu_model($menu);
$window = new GtkWindow();
$window->set_child($button);
$window->present();
$button->popup();
for ($i = 0; $i < 30; $i++) {
    GLib::main_context_iteration(false) || usleep(2000);
}
$window->destroy();
