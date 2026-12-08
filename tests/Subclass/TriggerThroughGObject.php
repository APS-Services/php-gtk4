<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkShortcutTrigger;

/** Reaches GtkShortcutTrigger's private constructor's job through GObject's: must be refused. */
final class TriggerThroughGObject extends GtkShortcutTrigger
{
    public function __construct()
    {
        GObject::__construct();
    }
}
