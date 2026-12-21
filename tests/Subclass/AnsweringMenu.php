<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GMenu;
use Gtk4\GMenuModel;

/** A GMenu that shows two more items than it stores, and answers for them itself. Drives GMenuVfuncTest. */
final class AnsweringMenu extends GMenu
{
    public ?GMenu $section = null;

    /** @var array<string, mixed>|null answered for every item instead, when set */
    public ?array $attributes = null;

    /** @var array<string, GMenuModel>|null the same for the links */
    public ?array $links = null;

    public function vfunc_get_n_items(): int
    {
        return parent::vfunc_get_n_items() + 2;
    }

    /** @return array<string, mixed> */
    public function vfunc_get_item_attributes(int $item_index): array
    {
        if ($this->attributes !== null) {
            return $this->attributes;
        }
        $stored = parent::vfunc_get_n_items();
        if ($item_index < $stored) {
            return parent::vfunc_get_item_attributes($item_index);
        }

        return $item_index === $stored ? ['label' => "answered $item_index", 'action' => 'app.answered'] : [];
    }

    /** @return array<string, GMenuModel> */
    public function vfunc_get_item_links(int $item_index): array
    {
        if ($this->links !== null) {
            return $this->links;
        }
        $stored = parent::vfunc_get_n_items();
        if ($item_index < $stored) {
            return parent::vfunc_get_item_links($item_index);
        }

        return $item_index > $stored && $this->section !== null ? ['section' => $this->section] : [];
    }

    /** @return array<string, mixed> */
    public function native_attributes(int $item_index): array
    {
        return parent::vfunc_get_item_attributes($item_index);
    }
}
