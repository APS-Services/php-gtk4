<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;

/** ErrorTest: a handle whose own __destruct throws, freed inside a main loop dispatch. */
final class ThrowingDestructObject extends GObject
{
    public function __destruct()
    {
        throw new \RuntimeException('from __destruct');
    }
}
