<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GMenu;

/** A GMenu subclass that shows `$shown` items, however many it stores. Drives tests/ModelGuardTest.php. */
final class CountedMenu extends GMenu
{
    public int $shown = 1;

    public function vfunc_get_n_items(): int
    {
        return $this->shown;
    }
}
