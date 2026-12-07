<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GdkRGBA;
use Gtk4\GKeyFile;
use Gtk4\GrapheneRect;
use Gtk4\GskColorNode;
use Gtk4\GskContainerNode;
use Gtk4\GtkLabel;
use Gtk4\GVariant;

/**
 * A list argument whose element is a PHP reference converts like the value it refers to: the
 * element walkers in core/collections and the hand-written ones in gen/overrides used to see the
 * reference itself and refuse it as the wrong type.
 */
final class ArrayArgumentTest extends GtkTestCase
{
    /**
     * What `foreach ($list as &$item)` leaves behind: every element is a PHP reference.
     *
     * @template T
     * @param list<T> $list
     * @return list<T>
     */
    private static function withReference(array $list): array
    {
        foreach ($list as &$item) {
            // nothing: the reference is the point
        }
        return $list;
    }

    public function testAStringListWithAReferenceElement(): void
    {
        $label = new GtkLabel('x');
        $label->set_css_classes(self::withReference(['a', 'b']));
        self::assertSame(['a', 'b'], $label->get_css_classes());
        $label->css_classes = self::withReference(['c', 'd']);
        self::assertSame(['c', 'd'], $label->css_classes);
    }

    public function testNumberAndBoolListsWithAReferenceElement(): void
    {
        $file = new GKeyFile();
        $file->set_integer_list('g', 'i', self::withReference([1, 2]));
        $file->set_double_list('g', 'd', self::withReference([1.5, 2.5]));
        $file->set_boolean_list('g', 'b', self::withReference([true, false]));
        self::assertSame([1, 2], $file->get_integer_list('g', 'i'));
        self::assertSame([1.5, 2.5], $file->get_double_list('g', 'd'));
        self::assertSame([true, false], $file->get_boolean_list('g', 'b'));
    }

    public function testAnObjectListWithAReferenceElement(): void
    {
        $red = new GdkRGBA('red');
        $rect = GrapheneRect::alloc()->init(0.0, 0.0, 1.0, 1.0);
        $nodes = self::withReference([new GskColorNode($red, $rect), new GskColorNode($red, $rect)]);
        self::assertSame(2, new GskContainerNode($nodes)->get_n_children());
    }

    public function testAReferenceToTheWrongTypeIsStillRefusedByItsRealType(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('element is int');
        new GtkLabel('x')->set_property('css-classes', self::withReference(['a', 5]));
    }

    /** Inference reads the elements too: a list of strings is "as" whether or not they are references. */
    public function testAVariantInfersAStringListThroughReferences(): void
    {
        self::assertSame(
            new GVariant('v', ['a', 'b'])->print(),
            new GVariant('v', self::withReference(['a', 'b']))->print(),
        );
    }
}
