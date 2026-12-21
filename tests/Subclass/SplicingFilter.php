<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkFilter;
use Gtk4\GtkStringList;

/** A GtkFilter implemented in PHP that splices the list it filters (CallbackReentrancyTest). */
final class SplicingFilter extends GtkFilter
{
    public ?GtkStringList $list = null;

    public function vfunc_match(?GObject $item): bool
    {
        $this->list?->splice(0, 2, ['x']);

        return true;
    }
}
