<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkOrdering;
use Gtk4\GtkSorter;
use Gtk4\GtkSorterChange;

/** A GtkSorter implemented in PHP that announces a change of itself once, while comparing (CallbackReentrancyTest). */
final class ChangingSorter extends GtkSorter
{
    private bool $tried = false;

    public function vfunc_compare(?GObject $item1, ?GObject $item2): GtkOrdering
    {
        if (!$this->tried) {
            $this->tried = true;
            $this->changed(GtkSorterChange::Different);
        }

        return GtkOrdering::Equal;
    }
}
