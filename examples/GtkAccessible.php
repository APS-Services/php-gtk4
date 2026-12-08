<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkAccessibleProperty;
use Gtk4\GtkAccessibleRelation;
use Gtk4\GtkAccessibleState;
use Gtk4\GtkAlign;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkGrid;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkAccessible - what a screen reader says about a widget. Every widget implements it.
 *
 * A table row of a check box, a name and an icon-only delete button shows nothing a screen
 * reader could read out: the check box has no text and the button only an icon. Each check box
 * is therefore "labelled by" its row's name label (update_relation), each delete button gets an
 * accessible name and a description (update_property), and a removed row's widgets are marked
 * hidden (update_state). The readout spells out what an assistive technology is told; Orca or
 * Accerciser show the same names on a desktop with accessibility enabled.
 *
 *   bin/php-gtk4 examples/demo.php GtkAccessible
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkAccessible',
    'Accessible names, relations and states - what a screen reader reads out',
    function (GtkWindow $win): GtkWidget {
        $grid = new GtkGrid();
        $grid->set_row_spacing(6);
        $grid->set_column_spacing(12);
        $grid->set_halign(GtkAlign::Center);
        $readout = Demo::label();

        foreach (Demo::people() as $row => $person) {
            $check = new GtkCheckButton();
            $name = new GtkLabel($person['name']);
            $name->set_halign(GtkAlign::Start);
            $delete = GtkButton::new_from_icon_name('user-trash-symbolic');

            // The check box says "Ada Lovelace, check box"; the button "Remove Ada Lovelace, button".
            $check->update_relation(GtkAccessibleRelation::LabelledBy, [$name]);
            $delete->update_property(GtkAccessibleProperty::Label, 'Remove ' . $person['name']);
            $delete->update_property(GtkAccessibleProperty::Description, 'Takes the row out of the list');
            $delete->set_tooltip_text('Remove ' . $person['name']);

            $delete->connect('clicked', function () use ($check, $name, $delete, $person, $readout): void {
                foreach ([$check, $name, $delete] as $widget) {
                    $widget->set_sensitive(false);
                    $widget->update_state(GtkAccessibleState::Hidden, true);
                }
                $readout->set_markup(sprintf(
                    '<b>%s</b> removed: its three widgets are <tt>Hidden</tt> to a screen reader now',
                    htmlspecialchars($person['name']),
                ));
                Demo::status($person['name'] . ' removed');
            });
            $check->connect('toggled', function (GtkCheckButton $c) use ($person, $readout): void {
                $readout->set_markup(sprintf(
                    'Screen reader: “%s, check box, %s”',
                    htmlspecialchars($person['name']),
                    $c->get_active() ? 'checked' : 'not checked',
                ));
            });

            $grid->attach($check, 0, $row, 1, 1);
            $grid->attach($name, 1, $row, 1, 1);
            $grid->attach($delete, 2, $row, 1, 1);
        }
        $readout->set_markup('Tick a box or remove a row: the check boxes are <i>labelled by</i> the '
            . 'names, the trash buttons carry an accessible <i>label</i> and <i>description</i>.');

        $page = new GtkBox(GtkOrientation::Vertical, 18);
        $page->set_valign(GtkAlign::Center);
        $page->append($grid);
        $page->append($readout);
        return $page;
    },
    520,
    360,
);
