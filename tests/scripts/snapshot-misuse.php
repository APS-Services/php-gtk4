<?php

/**
 * GtkSnapshot calls in an order GTK aborts on (`gtk_snapshot_get_current_state: assertion failed`)
 * or warns about: each case has to end in an exception the script catches, or in nodes, never in
 * the end of the process. Run by SnapshotTest as `snapshot-misuse.php <case>`; prints one line per
 * exception and result (`<class>: <message>`, `to_node: ok`, `node: <type>`, `handler: <class>`),
 * then `survived`. Exit code 77: no display.
 */

declare(strict_types=1);

use Gtk4\GdkPaintable;
use Gtk4\GdkRGBA;
use Gtk4\GdkSnapshot;
use Gtk4\GdkTexture;
use Gtk4\GLib;
use Gtk4\GObject;
use Gtk4\GrapheneRect;
use Gtk4\GskBlendMode;
use Gtk4\GskMaskMode;
use Gtk4\GskRoundedRect;
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkOrientation;
use Gtk4\GtkPicture;
use Gtk4\GtkSnapshot;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

if (!Gtk::init()) {
    exit(77);
}
// what a vfunc lets escape to GTK
Gtk::set_exception_handler(static function (\Throwable $e): void {
    echo 'handler: ', $e::class, "\n";
});

// A widget whose vfunc_snapshot() runs what the case gives it, and keeps the snapshot it got.
$widget = static fn(\Closure $paint) => new class ($paint) extends GtkWidget {
    public ?GtkSnapshot $lent = null;

    /** @param \Closure(GtkSnapshot): void $paint */
    public function __construct(private readonly \Closure $paint)
    {
        parent::__construct();
    }

    /** @return array{int, int, int, int} */
    public function vfunc_measure(GtkOrientation $orientation, int $for_size): array
    {
        return [20, 20, -1, -1];
    }

    public function vfunc_snapshot(GtkSnapshot $snapshot): void
    {
        $this->lent = $snapshot;
        try {
            ($this->paint)($snapshot);
        } catch (\LogicException $e) {
            echo $e::class, ': ', $e->getMessage(), "\n";
        }
    }
};

// A paintable whose snapshot() runs what the case gives it.
$paintable = static fn(\Closure $paint) => new class ($paint) extends GObject implements GdkPaintable {
    /** @param \Closure(GtkSnapshot): void $paint */
    public function __construct(private readonly \Closure $paint)
    {
        parent::__construct();
    }

    public function get_current_image(): GdkPaintable
    {
        return $this;
    }

    public function get_flags(): int
    {
        return 0;
    }

    public function get_intrinsic_aspect_ratio(): float
    {
        return 1.0;
    }

    public function get_intrinsic_height(): int
    {
        return 4;
    }

    public function get_intrinsic_width(): int
    {
        return 4;
    }

    public function snapshot(GdkSnapshot $snapshot, float $width, float $height): void
    {
        if (!$snapshot instanceof GtkSnapshot) {
            throw new \RuntimeException('GDK handed the paintable no GtkSnapshot');
        }
        try {
            ($this->paint)($snapshot);
        } catch (\LogicException $e) {
            echo $e::class, ': ', $e->getMessage(), "\n";
        }
    }
};

// Paint a widget the way a parent does, through a snapshot of its own (or $snapshot) on which the
// caller has already pushed an opacity (and pops it afterwards) where $pushFirst says so.
$paint = static function (GtkWidget $widget, bool $pushFirst = false, ?GtkSnapshot $snapshot = null): void {
    $box = new GtkBox(GtkOrientation::Vertical, 0);
    $box->append($widget);
    $window = new GtkWindow();
    $window->set_child($box);
    $window->present();
    $box->allocate(40, 40);
    $snapshot ??= new GtkSnapshot();
    if ($pushFirst) {
        $snapshot->push_opacity(0.5);
    }
    $box->snapshot_child($widget, $snapshot);
    if ($pushFirst) {
        $snapshot->pop();
    }
    $snapshot->to_node();
    echo "to_node: ok\n";
    $window->destroy();
};

$s = new GtkSnapshot();
$red = static function (GtkSnapshot $s): void {
    $s->append_color(new GdkRGBA('#ff0000'), GrapheneRect::alloc()->init(0.0, 0.0, 4.0, 4.0));
};

// A drawing area whose draw func, which GTK calls while snapshot_child() draws, runs $draw on
// $s - the snapshot the case hands snapshot_child() - and reports what it refused.
$drawing = static function (\Closure $draw) use ($s): GtkDrawingArea {
    $area = new GtkDrawingArea();
    $area->set_content_width(4);
    $area->set_content_height(4);
    $area->set_draw_func(static function () use ($draw, $s): void {
        try {
            $draw($s);
        } catch (\LogicException $e) {
            echo $e::class, ': ', $e->getMessage(), "\n";
        }
    });
    return $area;
};

try {
    switch ($argv[1] ?? '') {
        case 'pop-without-push':
            $s->pop();
            break;
        case 'pop-twice':
            $s->push_opacity(0.5);
            $s->pop();
            $s->pop();
            break;
        case 'restore-without-save':
            $s->restore();
            break;
        case 'pop-across-save':
            $s->push_opacity(0.5);
            $s->save();
            $s->pop();
            break;
        case 'restore-across-push':
            $s->save();
            $s->push_opacity(0.5);
            $s->restore();
            break;
        case 'blend-popped-thrice':
            $s->push_blend(GskBlendMode::Multiply);
            $red($s);
            $s->pop();
            $red($s);
            $s->pop();
            $s->pop();
            break;
        case 'to-node-twice':
            $s->to_node();
            $s->to_node();
            break;
        case 'push-after-to-node':
            $s->to_node();
            $s->push_opacity(0.5);
            break;
        case 'save-after-to-paintable':
            $s->to_paintable(null);
            $s->save();
            break;
        case 'draw-after-to-node':
            $s->to_node();
            $red($s);
            break;
        case 'border-after-to-node':
            // append_border() is an override: its hook is hand-written
            $s->to_node();
            $ink = new GdkRGBA('#000000');
            $s->append_border(
                new GskRoundedRect(GrapheneRect::alloc()->init(0.0, 0.0, 4.0, 4.0)),
                [1.0, 1.0, 1.0, 1.0],
                [$ink, $ink, $ink, $ink],
            );
            break;
        case 'child-into-finished':
            $s->to_node();
            $parent = new GtkBox(GtkOrientation::Vertical, 0);
            $parent->append($child = new GtkBox(GtkOrientation::Vertical, 0));
            $parent->snapshot_child($child, $s);
            break;
        case 'pop-in-vfunc':
            $paint($widget(static function (GtkSnapshot $s): void {
                $s->pop();
            }));
            break;
        case 'restore-in-vfunc':
            $paint($widget(static function (GtkSnapshot $s): void {
                $s->restore();
            }));
            break;
        case 'to-node-in-vfunc':
            $paint($widget(static function (GtkSnapshot $s): void {
                $s->to_node();
            }));
            break;
        case 'pop-below-callers-push':
            $paint($widget(static function (GtkSnapshot $s): void {
                $s->pop();
            }), true);
            break;
        case 'mask-popped-thrice':
            $s->push_mask(GskMaskMode::Alpha);
            $s->pop();
            $s->pop();
            $s->pop();
            break;
        case 'cross-fade-popped-thrice':
            $s->push_cross_fade(0.5);
            $s->pop();
            $s->pop();
            $s->pop();
            break;
        case 'to-node-in-paintable':
            // a GtkPicture hands the paintable its snapshot through GDK, the way a frame does
            $picture = new GtkPicture();
            $picture->set_paintable($paintable(static function (GtkSnapshot $s): void {
                $s->to_node();
            }));
            $paint($picture);
            break;
        case 'pop-in-paintable-below-callers-push':
            $picture = new GtkPicture();
            $picture->set_paintable($paintable(static function (GtkSnapshot $s): void {
                $s->pop();
            }));
            $paint($picture, true);
            break;
        case 'finished-into-paintable':
            $s->to_node();
            GdkTexture::new_from_bytes((string) base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            ))->snapshot($s, 1.0, 1.0);
            break;
        case 'gdk-snapshot-subclass':
            $red($s);
            $notGtks = new class extends GdkSnapshot {
                public function __construct()
                {
                    parent::__construct();
                }
            };
            $s->to_paintable(null)?->snapshot($notGtks, 1.0, 1.0);
            break;
        case 'empty-blend':
            $s->push_blend(GskBlendMode::Multiply);
            $s->pop();
            $s->pop();
            echo 'node: ', get_debug_type($s->to_node()), "\n";
            break;
        case 'empty-blend-disposed':
            $s->push_blend(GskBlendMode::Multiply);
            $s->pop();
            $s = null;
            echo "node: disposed\n";
            break;
        case 'blend-left-open-in-vfunc':
            $paint($widget(static function (GtkSnapshot $s): void {
                $s->push_blend(GskBlendMode::Multiply);
                throw new \RuntimeException('drawing failed');
            }));
            break;
        case 'to-node-in-draw-func':
            $paint($drawing(static function (GtkSnapshot $s): void {
                $s->to_node();
            }), false, $s);
            break;
        case 'pop-in-draw-func-of-what-php-pushed':
            $paint($drawing(static function (GtkSnapshot $s): void {
                $s->pop();
            }), true, $s);
            break;
        case 'kept-after-frame':
            // a real frame: GTK makes the window's snapshot, lends it to the widget and frees it
            $painted = $widget($red);
            $window = new GtkWindow();
            $window->set_child($painted);
            $window->present();
            $deadline = microtime(true) + 10.0;
            while ($painted->lent === null && microtime(true) < $deadline) {
                GLib::main_context_iteration(false);
            }
            $window->destroy();
            if ($painted->lent === null) {
                echo "no frame was drawn\n";
                exit(1);
            }
            $red($painted->lent);
            break;
        default:
            throw new \RuntimeException('unknown case');
    }
} catch (\LogicException | \TypeError $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
}
echo "survived\n";
