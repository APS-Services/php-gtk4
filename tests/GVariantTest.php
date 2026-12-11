<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GSimpleAction;
use Gtk4\GVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Gtk4\GVariant: a value with a type PHP spelled, accepted wherever a plain value would be
 * inferred - the way to put a tuple inside a variant or a byte array under a `v`.
 */
final class GVariantTest extends GtkTestCase
{
    /** A dbusmenu layout item: `(ia{sv}av)`, the shape inference cannot spell inside a `v`. */
    private const ITEM = '(ia{sv}av)';

    public function testCarriesTheTypeAndTheValue(): void
    {
        $item = new GVariant(self::ITEM, [2, ['label' => 'Quit'], []]);
        self::assertSame(self::ITEM, $item->get_type_string());
        self::assertSame([2, ['label' => 'Quit'], []], $item->unpack());
        self::assertSame("(2, {'label': <'Quit'>}, [])", $item->print());
        self::assertSame("(2, {'label': <'Quit'>}, @av [])", $item->print(true), 'types annotated');
        ob_start();
        var_dump($item);
        $dump = (string) ob_get_clean();
        self::assertStringContainsString(self::ITEM, $dump, 'var_dump() shows the type');
        self::assertStringContainsString('Quit', $dump, 'var_dump() shows the value');
    }

    /** Inside a `v` a plain list infers to `av`; the handle keeps its tuple. */
    public function testATupleInsideAVariantNeedsTheHandle(): void
    {
        $plain = new GVariant('(u(ia{sv}av))', [1, [0, [], [[2, ['label' => 'Quit'], []]]]]);
        self::assertSame(
            "(uint32 1, (0, @a{sv} {}, [<[<2>, <{'label': <'Quit'>}>, <@as []>]>]))",
            $plain->print(true),
            'a nested list under v is an av, which no dbusmenu client accepts',
        );

        $child = new GVariant(self::ITEM, [2, ['label' => 'Quit'], []]);
        $typed = new GVariant('(u(ia{sv}av))', [1, [0, [], [$child]]]);
        self::assertSame(
            "(uint32 1, (0, @a{sv} {}, [<(2, {'label': <'Quit'>}, @av [])>]))",
            $typed->print(true),
            'the handle is wrapped under the v with its tuple intact',
        );
        self::assertSame([1, [0, [], [[2, ['label' => 'Quit'], []]]]], $typed->unpack());
    }

    public function testAHandleUnderItsOwnTypeIsAcceptedAndUnderAnotherRefused(): void
    {
        $int = new GVariant('x', 5);
        self::assertSame('(x)', new GVariant('(x)', [$int])->get_type_string(), 'own type');
        self::assertSame('(v)', new GVariant('(v)', [$int])->get_type_string(), 'wrapped');
        self::assertSame('(<int64 5>,)', new GVariant('(v)', [$int])->print(true), 'the x survives inside the v');
        self::assertSame(5, new GVariant('v', $int)->unpack(), 'a v holding it unpacks to the inner value');

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('cannot convert a GVariant of type x to GVariant type s');
        new GVariant('(s)', [$int]);
    }

    /** A byte array under inference is a string (`s`); the handle spells `ay`. */
    public function testBytesAndWideIntegers(): void
    {
        $bytes = new GVariant('ay', "\x00\x01\xff");
        self::assertSame([0, 1, 255], $bytes->unpack());
        self::assertSame('[byte 0x00, 0x01, 0xff]', $bytes->print(true));

        $wide = new GVariant('t', PHP_INT_MAX);
        self::assertSame(PHP_INT_MAX, $wide->unpack());
        self::assertSame('uint64 ' . PHP_INT_MAX, $wide->print(true));
    }

    /** Wherever a plain value is inferred the handle passes as it is: an action's state. */
    public function testAHandleTypesAnActionState(): void
    {
        $action = GSimpleAction::new_stateful('mode', null, new GVariant('x', 5));
        self::assertSame('x', $action->get_state_type(), 'an int would have inferred to i');
        self::assertSame(5, $action->get_state());

        $action->set_state(new GVariant('x', 6));
        self::assertSame(6, $action->get_state());
        $action->set_property('state', new GVariant('x', 7));
        self::assertSame(7, $action->state, 'a property write takes the handle too');
    }

    public function testConvertsLikeATypedParameter(): void
    {
        self::assertSame(3, new GVariant('i', 3)->unpack());
        self::assertNull(new GVariant('ms', null)->unpack());
        self::assertSame(['a' => 1, 'b' => 'x'], new GVariant('a{sv}', ['a' => 1, 'b' => 'x'])->unpack());
        self::assertSame(['x', 'y'], new GVariant('as', ['x', 'y'])->unpack());

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('cannot convert string to GVariant type i');
        new GVariant('(i)', ['x']);
    }

    public function testRefusesARangeViolationLikeAParameter(): void
    {
        $this->expectException(\ValueError::class);
        new GVariant('u', -1);
    }

    public function testRefusesAnIndefiniteOrInvalidTypeString(): void
    {
        $this->assertThrows(\ValueError::class, '"a*" given', fn() => new GVariant('a*', []));
        $this->assertThrows(\ValueError::class, '"(" given', fn() => new GVariant('(', []));
        $this->assertThrows(\ValueError::class, 'definite GVariant type string', fn() => new GVariant('', 1));
    }

    /**
     * GLib reads a type string up to its first NUL: "s\0junk" was accepted as `s`. Refused like any
     * string with a null byte - in the constructor, a generated `GVariantType` parameter and a
     * hand-written one.
     */
    public function testRefusesATypeStringWithANullByte(): void
    {
        $menu = $this->menu('<attribute name="label">x</attribute>');
        $refusals = [
            fn() => new GVariant("s\0junk", 'x'),
            fn() => new GSimpleAction('typed', "s\0junk"),
            fn() => $menu->get_item_attribute_value(0, 'label', "s\0junk"),
        ];
        foreach ($refusals as $refusal) {
            $this->assertThrows(\ValueError::class, 'must not contain a null byte', $refusal);
        }
    }

    /**
     * A `t` above PHP_INT_MAX has no PHP int: it used to arrive negative (2**64 - 1 as -1). A float
     * instead, as PHP turns any int that overflows - D-Bus services use UINT64_MAX for "unlimited" -
     * also inside a container, and as a dictionary key its digits; PHP_INT_MAX still is an int.
     */
    public function testAnUnsignedValueAbovePhpIntMaxIsAFloatNotNegative(): void
    {
        $menu = $this->menu('<attribute name="top" type="t">' . PHP_INT_MAX . '</attribute>'
            . '<attribute name="over" type="t">18446744073709551615</attribute>'
            . '<attribute name="list" type="at">[1, 18446744073709551615]</attribute>'
            . '<attribute name="keys" type="a{tb}">'
            . '{9223372036854775808: true, 18446744073709551615: false}</attribute>');
        self::assertSame(PHP_INT_MAX, $menu->get_item_attribute_value(0, 'top', 't'));
        self::assertSame(2.0 ** 64, $menu->get_item_attribute_value(0, 'over', 't'));
        self::assertSame([1, 2.0 ** 64], $menu->get_item_attribute_value(0, 'list', 'at'));
        self::assertSame(
            ['9223372036854775808' => true, '18446744073709551615' => false],
            $menu->get_item_attribute_value(0, 'keys', 'a{tb}'),
            'two keys, neither lost to the other',
        );
    }

    /** A GMenu of one item with these attributes, as GtkBuilder parses them. */
    private function menu(string $attributes): \Gtk4\GMenuModel
    {
        $builder = new \Gtk4\GtkBuilder();
        $builder->add_from_string("<interface><menu id=\"m\"><item>$attributes</item></menu></interface>");
        $menu = $builder->get_object('m');
        self::assertInstanceOf(\Gtk4\GMenuModel::class, $menu);
        return $menu;
    }

    public function testImmutableCloneAndValueEquality(): void
    {
        $a = new GVariant(self::ITEM, [1, ['label' => 'a'], []]);
        $b = new GVariant(self::ITEM, [1, ['label' => 'a'], []]);
        $c = new GVariant(self::ITEM, [1, ['label' => 'b'], []]);
        self::assertTrue($a == $b);
        self::assertFalse($a == $c);
        self::assertFalse($a == new GVariant('i', 1), 'the type is part of the value');
        self::assertTrue($a == clone $a);
        self::assertNotSame($a, clone $a);
        self::assertSame($a->print(), (clone $a)->print());
    }

    /**
     * @param class-string<\Throwable> $class
     */
    private function assertThrows(string $class, string $needle, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString($needle, $e->getMessage());
            return;
        }
        self::fail("expected $class");
    }

    #[TestWith(['i'])]
    #[TestWith(['b'])]
    #[TestWith(['d'])]
    public function testNullIsNotAScalarForAWeakCallerEither(string $type): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage("cannot convert null to GVariant type $type");
        $this->weakly('return new \Gtk4\GVariant($type, null);', ['type' => $type]);
    }

    /**
     * Object-path and signature keys are strings too; they used to go through zval_get_long()
     * and land on index 0, each overwriting the last.
     *
     * @param array<mixed> $entries
     */
    #[TestWith(['a{os}', ['/a' => 'x', '/b' => 'y']])]
    #[TestWith(['a{gs}', ['i' => 'x', 's' => 'y']])]
    #[TestWith(['a{is}', [5 => 'x', 7 => 'y']])]
    public function testADictionaryKeepsEveryKey(string $type, array $entries): void
    {
        self::assertSame($entries, new GVariant($type, $entries)->unpack());
    }

    /**
     * A string key follows PHP's own array-key rule both ways: "1" is the int key 1, as in
     * ['1' => ...], and that key goes back as the string it was.
     */
    public function testANumericLookingStringKeyIsAnOrdinaryArrayKey(): void
    {
        $unpacked = new GVariant('a{ss}', ['1' => 'x', 'b' => 'y'])->unpack();

        self::assertSame([1 => 'x', 'b' => 'y'], $unpacked);
        self::assertSame('x', $unpacked['1']);
        self::assertSame("{'1': 'x', 'b': 'y'}", new GVariant('a{ss}', $unpacked)->print());
    }

    /**
     * The same rule makes a list a dictionary keyed "0", "1", ...: PHP cannot tell ['x', 'y'] from
     * ['0' => 'x', '1' => 'y'], and refusing int keys would refuse what unpack() itself hands out.
     */
    public function testAListIsADictionaryKeyedByItsPositions(): void
    {
        self::assertSame("{'0': 'x', '1': 'y'}", new GVariant('a{ss}', ['x', 'y'])->print());
    }

    /**
     * Only a string key type takes an int key as its string: no object path or signature is a
     * number, so an int under `o` or `g` is refused as the int it is.
     *
     * @return iterable<string, array{string}>
     */
    public static function pathAndSignatureDictionaries(): iterable
    {
        yield 'object path' => ['a{os}'];
        yield 'signature' => ['a{gs}'];
    }

    #[DataProvider('pathAndSignatureDictionaries')]
    public function testAnIntKeyIsNoObjectPathOrSignature(string $type): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('cannot convert int to GVariant type');
        new GVariant($type, [1 => 'x']);
    }
}
