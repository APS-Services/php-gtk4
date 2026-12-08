<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GLib;
use Gtk4\GtkBox;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkTooltip;
use Gtk4\GtkWidget;
use PhpGtk4\Tests\Subclass\TooltipLabel;

/**
 * A tooltip is only ever asked for by GTK, when the pointer rests on a widget with has-tooltip:
 * real input through XTEST (tests/XInput.php), like EventControllerTest.
 */
final class GtkTooltipTest extends GtkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!GtkInstances::canFakeInput()) {
            self::markTestSkipped(GtkInstances::NEEDS_FAKE_INPUT);
        }
    }

    /** $widget alone in a presented 200x200 window, the pointer resting on it until $until(). */
    private function hover(GtkWidget $widget, callable $until): void
    {
        $widget->set_hexpand(true);
        $widget->set_vexpand(true);
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $box->append($widget);
        $win = $this->window();
        $win->set_default_size(200, 200);
        $win->set_child($box);
        $win->present();
        $deadline = microtime(true) + 3.0;
        $nextMove = 0.0;
        $x = 90;
        while (!$until() && microtime(true) < $deadline) {
            // GTK asks once the pointer has rested for its hover delay (500 ms), which every motion
            // restarts: move, then leave it a full second before moving again
            if (microtime(true) >= $nextMove) {
                XInput::move($x++, 90);
                $nextMove = microtime(true) + 1.0;
            }
            GLib::main_context_iteration(false);
            usleep(2000);
        }
    }

    public function testQueryTooltipHandsTheHandlerATooltipToFill(): void
    {
        $label = new GtkLabel('hover me');
        $label->set_has_tooltip(true);
        $asked = [];
        $label->connect('query-tooltip', static function (
            GtkLabel $label,
            int $x,
            int $y,
            bool $keyboard,
            GtkTooltip $tooltip,
        ) use (&$asked): bool {
            $asked[] = [$x, $y, $keyboard, $tooltip];
            $tooltip->set_markup('<b>filled</b> by PHP');
            $tooltip->set_icon_from_icon_name('dialog-information');
            return true;
        });

        $this->hover($label, static function () use (&$asked): bool {
            return $asked !== [];
        });

        self::assertNotSame([], $asked, 'GTK asked for the tooltip');
        [$x, $y, $keyboard, $tooltip] = $asked[0];
        self::assertInstanceOf(GtkTooltip::class, $tooltip);
        self::assertFalse($keyboard, 'asked for by the pointer, not the keyboard');
        self::assertGreaterThanOrEqual(0, $x);
        self::assertGreaterThanOrEqual(0, $y);
    }

    public function testASubclassAnswersThroughTheQueryTooltipSlot(): void
    {
        $label = new TooltipLabel('hover me');
        $label->set_has_tooltip(true);

        $this->hover($label, static fn(): bool => $label->asked !== []);

        self::assertNotSame([], $label->asked, 'GTK called vfunc_query_tooltip()');
        self::assertInstanceOf(GtkTooltip::class, $label->asked[0]);
    }

    public function testSetTextRefusesWhatIsNotText(): void
    {
        $tooltip = new GtkTooltip();
        $tooltip->set_text(null);
        $tooltip->set_markup(null);

        $this->expectException(\ValueError::class);
        $tooltip->set_text("not\0text");
    }
}
