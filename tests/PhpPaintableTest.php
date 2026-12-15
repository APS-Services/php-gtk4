<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GdkPaintable;
use Gtk4\GdkPaintableFlags;
use Gtk4\GdkSnapshot;
use Gtk4\GObject;
use Gtk4\GtkBox;
use Gtk4\GtkOrientation;
use Gtk4\GtkPicture;
use Gtk4\GtkSnapshot;
use PhpGtk4\Tests\Subclass\PhpPaintable;

/**
 * A GdkPaintable written in PHP. Nothing here calls the interface methods directly - a
 * GtkPicture does, while it measures and draws - so what is under test is the generated
 * iface thunk that turns GDK's call into a PHP one.
 */
final class PhpPaintableTest extends GtkTestCase
{
    public function testThePhpObjectIsAPaintable(): void
    {
        $paintable = new PhpPaintable();

        self::assertInstanceOf(GdkPaintable::class, $paintable);
        self::assertSame([], $paintable->calls, 'nothing asked yet');
    }

    public function testAPictureAsksThePhpPaintableForItsSizeAndDrawing(): void
    {
        $paintable = new PhpPaintable();
        $picture = new GtkPicture();
        $picture->set_paintable($paintable);

        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $box->append($picture);
        $window = $this->window();
        $window->set_child($box);
        $window->present();
        $box->allocate(80, 40);
        $box->snapshot_child($picture, new GtkSnapshot());

        self::assertContains('get_intrinsic_width', $paintable->calls);
        self::assertContains('get_intrinsic_height', $paintable->calls);
        self::assertContains('get_flags', $paintable->calls);
        self::assertContains('get_intrinsic_aspect_ratio', $paintable->calls, 'the picture sized it');
        self::assertContains('snapshot', $paintable->calls, 'GDK asked PHP to paint');
    }

    /**
     * The flags answer has to stay within GdkPaintableFlags' bits, as a flags argument does: it
     * reached GDK as it was (99, bits GDK does not define), and a non-int quietly became 0.
     */
    public function testFlagsOutsideTheTypeAreRefused(): void
    {
        $paintable = new PhpPaintable();
        $paintable->flags = 99;
        $picture = new GtkPicture();

        // GtkPicture asks for the flags as it takes the paintable and as it lets it go (static
        // ones need no signals)
        $seen = $this->captureHandlerException(function () use ($picture, $paintable): void {
            $picture->set_paintable($paintable);
            $picture->set_paintable(null);
        });

        self::assertContains('get_flags', $paintable->calls);
        self::assertNotNull($seen);
        self::assertStringContainsString('GdkPaintableFlags: invalid flags value 99', $seen[0]);
        self::assertSame('GdkPaintable::get_flags', $seen[1]);
    }

    /** A get_flags() declared function &() hands back a reference: its value still answers GDK. */
    public function testFlagsReturnedByReferenceAreAccepted(): void
    {
        $paintable = new class extends PhpPaintable {
            public function &get_flags(): int
            {
                $this->calls[] = 'get_flags';
                $flags = GdkPaintableFlags::SIZE;

                return $flags;
            }
        };
        $picture = new GtkPicture();

        $seen = $this->captureHandlerException(function () use ($picture, $paintable): void {
            $picture->set_paintable($paintable);
            $picture->set_paintable(null);
        });

        self::assertContains('get_flags', $paintable->calls);
        self::assertNull($seen, 'a valid answer, by reference, is no error');
    }
    /** Flags beyond the type's mask (here beyond 32 bits) are refused, not truncated to 0. */
    public function testFlagsBeyondTheTypeAreRefused(): void
    {
        $paintable = new class extends GObject implements GdkPaintable {
            public function get_current_image(): GdkPaintable
            {
                return $this;
            }

            public function get_flags(): int
            {
                return 1 << 40;
            }

            public function get_intrinsic_aspect_ratio(): float
            {
                return 0.0;
            }

            public function get_intrinsic_height(): int
            {
                return 0;
            }

            public function get_intrinsic_width(): int
            {
                return 0;
            }

            public function snapshot(GdkSnapshot $snapshot, float $width, float $height): void
            {
                unset($snapshot, $width, $height);  // never drawn
            }
        };

        $this->assertFlagsRefused($paintable);
    }

    /** A function &() hands back a reference: its value is checked like a plain return, both ways. */
    public function testFlagsReturnedByReferenceAreCheckedToo(): void
    {
        $paintable = new class extends GObject implements GdkPaintable {
            public int $flags = GdkPaintableFlags::SIZE | GdkPaintableFlags::CONTENTS;

            public function get_current_image(): GdkPaintable
            {
                return $this;
            }

            public function &get_flags(): int
            {
                return $this->flags;
            }

            public function get_intrinsic_aspect_ratio(): float
            {
                return 0.0;
            }

            public function get_intrinsic_height(): int
            {
                return 0;
            }

            public function get_intrinsic_width(): int
            {
                return 0;
            }

            public function snapshot(GdkSnapshot $snapshot, float $width, float $height): void
            {
                unset($snapshot, $width, $height);  // never drawn
            }
        };

        self::assertNull($this->flagsReport($paintable), 'flags the type has are no error');
        $paintable->flags = 1 << 40;
        $this->assertFlagsRefused($paintable);
    }

    /**
     * What the exception handler got while a picture asked $paintable for its flags.
     *
     * @return array{0:string,1:string,2:int}|null
     */
    private function flagsReport(GdkPaintable $paintable): ?array
    {
        $picture = new GtkPicture();

        // the picture asks for the flags when it takes the paintable and when it lets go
        return $this->captureHandlerException(function () use ($picture, $paintable): void {
            $picture->set_paintable($paintable);
            $picture->set_paintable(null);
        });
    }

    private function assertFlagsRefused(GdkPaintable $paintable): void
    {
        $reported = $this->flagsReport($paintable);

        self::assertNotNull($reported, 'the answer was truncated without a word');
        self::assertStringContainsString('GdkPaintableFlags: invalid flags value 1099511627776', $reported[0]);
        self::assertSame('GdkPaintable::get_flags', $reported[1]);
    }

    public function testCurrentImageGoesThroughThePhpSlot(): void
    {
        $paintable = new PhpPaintable();

        self::assertSame($paintable, $paintable->get_current_image());
        self::assertSame(['get_current_image'], $paintable->calls);
    }
}
