<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GtkActionable;
use Gtk4\GtkWidget;

/**
 * A widget implementing GtkActionable from PHP. GObject routes the interface's `action-name`
 * and `action-target` properties to these accessors - the second to the `_value` pair the
 * interface names. Drives tests/ActionableTest.php.
 */
final class PhpActionable extends GtkWidget implements GtkActionable
{
    /** @var list<string> accessor calls in order */
    public array $calls = [];

    public ?string $action = null;

    public mixed $target = null;

    public function get_action_name(): ?string
    {
        $this->calls[] = 'get_action_name';

        return $this->action;
    }

    public function set_action_name(?string $action_name): void
    {
        $this->calls[] = 'set_action_name';
        $this->action = $action_name;
    }

    public function get_action_target_value(): mixed
    {
        $this->calls[] = 'get_action_target_value';

        return $this->target;
    }

    public function set_action_target_value(mixed $target_value = null): void
    {
        $this->calls[] = 'set_action_target_value';
        $this->target = $target_value;
    }
}
