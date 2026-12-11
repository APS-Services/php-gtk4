<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GMenu;

/**
 * A GMenu subclass that claims more items than it stores (as GMenuVfuncTest's override does):
 * what reads its links has to go by the items GMenu stores. Drives tests/ModelGuardTest.php.
 */
final class ClaimingMenu extends GMenu
{
    public function vfunc_get_n_items(): int
    {
        return 42;
    }
}
