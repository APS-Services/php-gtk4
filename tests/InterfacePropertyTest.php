<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\ExceptionMode;
use Gtk4\Gtk;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkLayoutManager;
use Gtk4\GtkOrientable;
use Gtk4\GtkOrientation;
use PhpGtk4\Tests\Subclass\PhpOrientable;

/**
 * The properties of an interface a PHP class implements. GObject requires the class to
 * override every one of them (it warns at class_init about each it does not find), and
 * php-gtk4 routes them to the PHP accessors of the same name - a written value reaches
 * set_x(), a read is what get_x() answers. GtkOrientable is the interface that is nothing but
 * a property.
 */
final class InterfacePropertyTest extends GtkTestCase
{
    public function testThePhpWidgetIsOrientable(): void
    {
        self::assertInstanceOf(GtkOrientable::class, new PhpOrientable());
    }

    public function testAWriteFromCReachesTheSetter(): void
    {
        $widget = new PhpOrientable();

        $widget->set_property('orientation', GtkOrientation::Vertical);

        self::assertSame(['set_orientation'], $widget->calls);
        self::assertSame(GtkOrientation::Vertical, $widget->orientation);
    }

    public function testAReadFromCIsWhatTheGetterAnswers(): void
    {
        $widget = new PhpOrientable();
        $widget->orientation = GtkOrientation::Vertical;

        self::assertSame(GtkOrientation::Vertical, $widget->get_property('orientation'));
        self::assertSame(['get_orientation'], $widget->calls);
    }

    /** `$widget->orientation` is the PHP property, not the GObject one: no accessor runs. */
    public function testOnThePhpSideItIsAPlainProperty(): void
    {
        $widget = new PhpOrientable();

        $widget->orientation = GtkOrientation::Vertical;

        self::assertSame(GtkOrientation::Vertical, $widget->orientation);
        self::assertSame([], $widget->calls);
    }

    /**
     * GTK reading and writing the property while a throw is on its way out still reaches the
     * PHP accessors: a GtkBox keeps its orientation in its layout manager, here a PHP one, and
     * the binding below sets the box from C right after a notify handler threw. The accessors
     * used to be skipped then - the box read the type's zero and the write never arrived.
     */
    public function testTheAccessorsStillRunWhileAThrowIsOnItsWayOut(): void
    {
        $layout = new class extends GtkLayoutManager implements GtkOrientable {
            public GtkOrientation $orientation = GtkOrientation::Vertical;

            public function get_orientation(): GtkOrientation
            {
                return $this->orientation;
            }

            public function set_orientation(GtkOrientation $orientation): void
            {
                $this->orientation = $orientation;
            }
        };
        $source = new GtkBox(GtkOrientation::Vertical, 0);
        $source->connect('notify::orientation', static function (): void {
            throw new \RuntimeException('from the handler');
        });
        $builder = new GtkBuilder();
        $builder->expose_object('source', $source);
        $builder->expose_object('layout', $layout);
        $builder->add_from_string('<interface><object class="GtkBox" id="box">'
            . '<property name="layout-manager">layout</property>'
            . '<property name="orientation" bind-source="source" bind-property="orientation"/>'
            . '</object></interface>');
        $box = $builder->get_object('box');
        self::assertInstanceOf(GtkBox::class, $box);

        Gtk::set_exception_mode(ExceptionMode::Rethrow);
        try {
            $source->set_orientation(GtkOrientation::Horizontal);
            self::fail('Rethrow mode was supposed to hand the throwable back');
        } catch (\RuntimeException $e) {
            self::assertSame('from the handler', $e->getMessage());
        } finally {
            Gtk::set_exception_mode(ExceptionMode::Log);
        }

        // the box writes only when what it reads differs: a skipped getter answered Horizontal (0),
        // the value it was asked to set, so either half missing leaves the layout Vertical
        // (not read back through the box: its get_property casts the layout manager to
        // GtkBoxLayout, which a GTK with cast checks, Windows' gvsbuild, complains about)
        self::assertSame(GtkOrientation::Horizontal, $layout->orientation, 'the read and the write reached PHP');
    }

    /** A native orientable keeps GObject property semantics: no PHP accessor is involved. */
    public function testANativeOrientableIsUntouched(): void
    {
        $box = new \Gtk4\GtkBox(GtkOrientation::Horizontal, 0);

        $box->orientation = GtkOrientation::Vertical;

        self::assertSame(GtkOrientation::Vertical, $box->get_orientation());
    }
}
