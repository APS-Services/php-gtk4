<?php

declare(strict_types=1);

namespace PhpGtk4\Tests\Subclass;

use Gtk4\GtkLabel;
use Gtk4\GtkTooltip;

/** A label that fills its tooltip itself, through the query_tooltip slot (GtkTooltipTest). */
final class TooltipLabel extends GtkLabel
{
    /** @var list<GtkTooltip> */
    public array $asked = [];

    public function vfunc_query_tooltip(int $x, int $y, bool $keyboard_tooltip, GtkTooltip $tooltip): bool
    {
        $this->asked[] = $tooltip;
        $tooltip->set_text('from the vfunc');
        return true;
    }
}
