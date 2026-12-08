<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GtkAccessibleAutocomplete;
use Gtk4\GtkLabel;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkAccessibleAutocomplete
 * The possible values for the %GTK_ACCESSIBLE_PROPERTY_AUTOCOMPLETE accessible…
 *
 * GENERATED skeleton (gen/gir.php): lists every one of the enum's cases. Replace it
 * with a page that shows the enum in action and move the class out of the
 * 'Generated' section.
 *
 *   bin/php-gtk4 examples/demo.php GtkAccessibleAutocomplete
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkAccessibleAutocomplete',
    'The possible values for the %GTK_ACCESSIBLE_PROPERTY_AUTOCOMPLETE accessible…',
    function (GtkWindow $win): GtkWidget {
        $label = new GtkLabel();
        $rows = array_map(
            static fn(\BackedEnum $c): string => sprintf('%s = %d', $c->name, $c->value),
            GtkAccessibleAutocomplete::cases(),
        );
        $label->set_markup("<b>GtkAccessibleAutocomplete</b>\n" . implode("\n", $rows));
        return $label;
    },
);
