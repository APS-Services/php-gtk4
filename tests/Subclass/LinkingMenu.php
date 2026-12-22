<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GMenu;
use Gtk4\GMenuModel;

/**
 * A GMenu subclass whose get_item_link() - the slot GTK's menu tracker asks - answers every
 * item's section with `$section`, a menu it does not store. Drives tests/ModelGuardTest.php.
 */
final class LinkingMenu extends GMenu
{
    public ?GMenuModel $section = null;

    /** answers no link at all, not even the ones it stores */
    public bool $hidden = false;

    public function vfunc_get_item_link(int $item_index, string $link): ?GMenuModel
    {
        if ($this->hidden) {
            return null;
        }

        return $link === 'section' ? $this->section : parent::vfunc_get_item_link($item_index, $link);
    }
}
