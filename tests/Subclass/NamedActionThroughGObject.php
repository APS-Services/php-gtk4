<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkNamedAction;

/** Skips GtkNamedAction's constructor (and its name) through GObject's: must be refused. */
final class NamedActionThroughGObject extends GtkNamedAction
{
    public function __construct()
    {
        GObject::__construct();
    }
}
