<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GMenu;
use Gtk4\GMenuModel;

/** A GMenu subclass whose item links to a new menu like it at each question. Drives tests/ModelGuardTest.php. */
final class EndlessMenu extends GMenu
{
    public function __construct(private string $link)
    {
        parent::__construct();
        $this->append('a', 'app.a');
    }

    /** @return array<string, GMenuModel> */
    public function vfunc_get_item_links(int $item_index): array
    {
        return [$this->link => new self($this->link)];
    }
}
