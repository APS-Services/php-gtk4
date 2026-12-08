<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GObject;
use Gtk4\GtkAccessible;
use Gtk4\GtkAccessiblePlatformState;
use Gtk4\GtkAccessibleProperty;
use Gtk4\GtkAccessibleRelation;
use Gtk4\GtkAccessibleRole;
use Gtk4\GtkAccessibleState;

/**
 * A plain GObject claiming GtkAccessible from PHP. GTK reaches an accessible through
 * get_at_context(), which nothing in PHP can answer, so `new` refuses it (AccessibleTest).
 */
final class PhpAccessible extends GObject implements GtkAccessible
{
    public function get_accessible_parent(): ?GtkAccessible
    {
        return null;
    }

    public function get_accessible_role(): GtkAccessibleRole
    {
        return GtkAccessibleRole::Generic;
    }

    /** @return array{int, int, int, int}|null */
    public function get_bounds(): ?array
    {
        return null;
    }

    public function get_first_accessible_child(): ?GtkAccessible
    {
        return null;
    }

    public function get_next_accessible_sibling(): ?GtkAccessible
    {
        return null;
    }

    public function get_platform_state(GtkAccessiblePlatformState $state): bool
    {
        return false;
    }

    public function reset_property(GtkAccessibleProperty $property): void
    {
        // never reached: `new` refuses the class
    }

    public function reset_relation(GtkAccessibleRelation $relation): void
    {
        // never reached: `new` refuses the class
    }

    public function reset_state(GtkAccessibleState $state): void
    {
        // never reached: `new` refuses the class
    }

    public function set_accessible_parent(?GtkAccessible $parent, ?GtkAccessible $next_sibling): void
    {
        // never reached: `new` refuses the class
    }

    public function update_property(GtkAccessibleProperty $property, mixed $value): void
    {
        // never reached: `new` refuses the class
    }

    public function update_relation(GtkAccessibleRelation $relation, mixed $value): void
    {
        // never reached: `new` refuses the class
    }

    public function update_state(GtkAccessibleState $state, mixed $value): void
    {
        // never reached: `new` refuses the class
    }
}
