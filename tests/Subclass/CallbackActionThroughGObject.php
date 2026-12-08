<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkCallbackAction;

/** Skips GtkCallbackAction's constructor (and its callback) through GObject's: must be refused. */
final class CallbackActionThroughGObject extends GtkCallbackAction
{
    public function __construct()
    {
        GObject::__construct();
    }
}
