<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkShortcutAction;

/** Reaches GtkShortcutAction's private constructor's job through GObject's: must be refused. */
final class ActionThroughGObject extends GtkShortcutAction
{
    public function __construct()
    {
        GObject::__construct();
    }
}
