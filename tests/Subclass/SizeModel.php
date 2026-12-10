<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GListModel;
use Gtk4\GObject;

/**
 * An empty GListModel implemented in PHP whose size slot throws and catches on its own (it moves
 * the engine's record of where the running frame threw), or throws once when armed with `$fail`.
 */
final class SizeModel extends GObject implements GListModel
{
    public int $asked = 0;
    public bool $fail = false;

    public function get_item_type(): string
    {
        return 'PhpValue';
    }

    public function get_n_items(): int
    {
        $this->asked++;
        if ($this->fail) {
            $this->fail = false;
            throw new \UnexpectedValueException('from the slot');
        }
        try {
            throw new \RuntimeException('inside the slot, and caught');
        } catch (\RuntimeException) {
            return 0;
        }
    }

    public function get_item(int $position): ?GObject
    {
        return null;
    }
}
