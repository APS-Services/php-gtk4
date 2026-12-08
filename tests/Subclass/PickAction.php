<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GtkNamedAction;

/** gtk_named_action_new(name) sets "action-name": gen/ctor-props.txt maps it for the subtype path. */
final class PickAction extends GtkNamedAction
{
    public const string NAME = 'x.pick';
}
