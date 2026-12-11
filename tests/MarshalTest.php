<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GError;
use Gtk4\GtkAdjustment;
use PHPUnit\Framework\Attributes\DataProvider;

/** src/core/marshal: GValue <-> Php::Value through get/set_property. */
final class MarshalTest extends GtkTestCase
{
    /** @return iterable<string, array{string, mixed, mixed}> property, value to set, expected read-back */
    public static function scalarProperties(): iterable
    {
        yield 'string'          => ['title', 'hello', 'hello'];
        yield 'string null'     => ['title', null, null];
        yield 'int'             => ['default-width', 321, 321];
        yield 'bool true'       => ['resizable', true, true];
        yield 'bool false'      => ['resizable', false, false];
        yield 'double from int' => ['opacity', 1, 1.0];  // widening: allowed under strict_types too
        yield 'enum from int'   => ['halign', 2, \Gtk4\GtkAlign::End];   // GTK_ALIGN_END -> PHP enum
        yield 'enum from case'  => ['halign', \Gtk4\GtkAlign::Center, \Gtk4\GtkAlign::Center];
    }

    #[DataProvider('scalarProperties')]
    public function testScalarRoundTrip(string $property, mixed $set, mixed $expected): void
    {
        $w = $this->window();
        $w->set_property($property, $set);
        $got = $w->get_property($property);
        self::assertSame($expected, $got);
    }

    /**
     * The value converts like the equivalent setter's parameter, under the rules of the file that
     * makes the call: weak coercion where strict_types is not declared (an eval'd closure runs
     * without this file's declaration), a TypeError here.
     *
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function coercedProperties(): iterable
    {
        yield 'int from float' => ['default-width', 12.0, 12];
        yield 'bool from int'  => ['resizable', 0, false];
        yield 'string from int' => ['title', 42, '42'];
    }

    #[DataProvider('coercedProperties')]
    public function testWeakCallersAreCoerced(string $property, mixed $set, mixed $expected): void
    {
        $w = $this->window();
        $weak = eval('return static fn(\Gtk4\GObject $o, string $n, mixed $v) => $o->set_property($n, $v);');
        self::assertIsCallable($weak);

        $weak($w, $property, $set);

        self::assertSame($expected, $w->get_property($property));
    }

    #[DataProvider('coercedProperties')]
    public function testStrictCallersAreNot(string $property, mixed $set, mixed $expected): void
    {
        $w = $this->window();
        self::assertNotSame($set, $expected, 'the row is a coercion');

        $this->expectException(\TypeError::class);
        $w->set_property($property, $set);
    }

    /**
     * Zend's weak conversion of a string to float (and of anything to bool) answers differently
     * from PHP 8.6 on - the value, NAN for "does not convert", or a status - and parse_double_weak()
     * / parse_bool_weak() in php_gtk4.h map that back. GtkAdjustment's `value` keeps a double exactly
     * (opacity is quantised to 8 bit).
     */
    public function testWeakCallersConvertANumericStringToFloat(): void
    {
        $adjustment = new GtkAdjustment(0.0, 0.0, 10.0, 1.0, 1.0, 0.0);
        $weak = eval('return static fn(\Gtk4\GObject $o, string $n, mixed $v) => $o->set_property($n, $v);');
        self::assertIsCallable($weak);

        $weak($adjustment, 'value', '2.5');

        self::assertSame(2.5, $adjustment->get_property('value'));
    }

    /**
     * ...and what does not convert is still refused: a NAN taken for a value, or an error status
     * for `false`, would have stored it silently.
     *
     * @return iterable<string, array{string, mixed}>
     */
    public static function unconvertibleProperties(): iterable
    {
        yield 'float from a word' => ['value', 'abc'];
        yield 'bool from an array' => ['resizable', []];
    }

    #[DataProvider('unconvertibleProperties')]
    public function testWeakCallersStillRefuseWhatDoesNotConvert(string $property, mixed $set): void
    {
        $object = $property === 'value' ? new GtkAdjustment(0.0, 0.0, 10.0, 1.0, 1.0, 0.0) : $this->window();
        $weak = eval('return static fn(\Gtk4\GObject $o, string $n, mixed $v) => $o->set_property($n, $v);');
        self::assertIsCallable($weak);

        $this->expectException(\TypeError::class);
        $weak($object, $property, $set);
    }

    public function testDoubleRoundTrip(): void
    {
        $w = $this->window();
        $w->set_property('opacity', 0.5);
        $got = $w->get_property('opacity');
        self::assertIsFloat($got);
        self::assertEqualsWithDelta(0.5, $got, 1 / 255, 'GTK quantizes opacity to 8 bit');
    }

    public function testReadBackTypesAreNative(): void
    {
        $w = $this->window();
        self::assertIsString($w->get_property('title') ?? '');
        self::assertIsInt($w->get_property('default-width'));
        self::assertIsBool($w->get_property('resizable'));
        self::assertIsFloat($w->get_property('opacity'));
        self::assertInstanceOf(\Gtk4\GtkAlign::class, $w->get_property('halign'), 'registered enums are PHP enums');
        self::assertIsInt($w->get_property('scale-factor'));
    }

    public function testUnknownPropertyThrows(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage("no property 'no-such-prop' on GtkWindow");
        $this->window()->get_property('no-such-prop');
    }

    public function testUnknownPropertyOnSetThrows(): void
    {
        $this->expectExceptionMessage("no property 'no-such-prop' on GtkWindow");
        $this->window()->set_property('no-such-prop', 1);
    }

    public function testUnsupportedGTypeIsAnExceptionNotACrash(): void
    {
        // GtkLabel:attributes is a PangoAttrList - a boxed type without a PHP class (yet).
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageMatches('/PangoAttrList/');
        new \Gtk4\GtkLabel()->set_property('attributes', 'x');
    }

    /**
     * G_TYPE_GTYPE: GListStore:item-type is the only GType-valued property PHP can reach.
     * It comes back as the numeric GType, which is what the marshaller has to offer - there
     * is no PHP class for a GType itself.
     */
    /** A `GType` property is a type name, as the constructor takes it and get_item_type() answers. */
    public function testGTypePropertyIsATypeName(): void
    {
        $store = new \Gtk4\GListStore(\Gtk4\PhpValue::class);

        self::assertSame('PhpValue', $store->get_property('item-type'));
        self::assertSame($store->get_item_type(), $store->item_type, 'the property handler agrees');

        $filter = new \Gtk4\GtkFilterListModel(null, null);
        $filter->set_property('model', new \Gtk4\GListStore('GtkLabel'));
        self::assertSame('GtkLabel', $filter->get_model()?->get_item_type());
    }

    /**
     * G_TYPE_VARIANT, both ways: core/variant converts on the way in and on the way back out,
     * so a stateful action's state is a plain PHP value at the property boundary.
     */
    public function testVariantPropertyRoundTrip(): void
    {
        $action = \Gtk4\GSimpleAction::new_stateful('mode', null, 'hello');
        self::assertSame('hello', $action->get_property('state'));

        $action->set_property('state', 'world');
        self::assertSame('world', $action->get_property('state'));
        self::assertSame('world', $action->state, 'the property handler agrees with get_property()');
    }

    /**
     * A `Gtk4\GVariant` handle is a value already typed: the G_TYPE_VARIANT arm passes it through
     * where a plain value would be inferred, so a state can be an `x` where an int infers to `i`.
     */
    public function testVariantHandleTypesAPropertyWrite(): void
    {
        $action = \Gtk4\GSimpleAction::new_stateful('mode', null, new \Gtk4\GVariant('x', 1));
        self::assertSame('x', $action->get_state_type());

        $action->set_property('state', new \Gtk4\GVariant('x', 2));
        self::assertSame(2, $action->get_property('state'), 'read back as the plain value');

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('cannot convert a GVariant of type s to GVariant type x');
        $action->set_property('state', new \Gtk4\GVariant('s', 'no'));
    }

    /**
     * A boxed type with a bound class travels in a GValue as itself: GtkPopover:pointing-to is
     * a GdkRectangle in and a GdkRectangle out, not an array and not an opaque handle.
     */
    public function testBoxedPropertyRoundTrip(): void
    {
        $popover = new \Gtk4\GtkPopover();
        $popover->set_property('pointing-to', new \Gtk4\GdkRectangle(1, 2, 3, 4));

        $got = $popover->get_property('pointing-to');
        self::assertInstanceOf(\Gtk4\GdkRectangle::class, $got);
        self::assertSame([1, 2, 3, 4], [$got->x, $got->y, $got->width, $got->height]);
    }

    /**
     * A `GVariantType` property is its type string (GSimpleAction's `parameter-type` and
     * `state-type`), both ways: read as a string or null, and written as the construct
     * property a PHP subclass' constructor hands to g_object_new() - the only writable shape
     * GLib gives it. (A string that is no type string is refused by the constructor itself; the
     * marshaller's own refusal is what PhpActionTest sees on an interface property.)
     */
    public function testVariantTypePropertyIsATypeString(): void
    {
        $action = new \Gtk4\GSimpleAction('typed', 's');

        self::assertSame('s', $action->parameter_type);
        self::assertNull($action->state_type);
        self::assertSame('s', $action->get_property('parameter-type'));
        self::assertSame('b', \Gtk4\GSimpleAction::new_stateful('flag', null, true)->state_type);

        $sub = new class ('sub', 'as') extends \Gtk4\GSimpleAction {
            // a PHP subtype: the constructor arguments travel as construct properties
        };
        self::assertSame('as', $sub->parameter_type);
    }

    /**
     * G_TYPE_STRV is a value mapping - `list<string>` in, `list<string>` out - and every
     * element crosses like a string parameter would: no null bytes, and a list, not a string.
     */
    public function testAStringListPropertyIsAListOfStrings(): void
    {
        $label = new \Gtk4\GtkLabel('x');
        $label->set_property('css-classes', ['a', 'b']);
        self::assertSame(['a', 'b'], $label->get_css_classes());
        self::assertSame(['a', 'b'], $label->css_classes, 'the property handler agrees');
        $label->css_classes = [];
        self::assertSame([], $label->get_property('css-classes'));

        try {
            $label->set_property('css-classes', ['a', "b\0c"]);
            self::fail('a null byte in an element');
        } catch (\ValueError $e) {
            self::assertStringContainsString('null byte', $e->getMessage());
        }
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('expected an array of strings');
        $label->set_property('css-classes', 'not-a-list');
    }

    // ---------------------------------------------------------------- the arms emit() reaches

    /**
     * G_TYPE_PARAM: `notify` carries a GParamSpec, a fundamental with a handle class of its own.
     * A spec that came out of one emission goes back in through emit() - the only way PHP hands
     * the marshaller a GParamSpec - and arrives as the same handle.
     */
    public function testAParamSpecTravelsThroughASignalArgument(): void
    {
        $w = $this->window();
        $spec = null;
        $w->connect('notify::title', function (\Gtk4\GObject $o, \Gtk4\GParamSpec $p) use (&$spec): void {
            $spec = $p;
        });
        $w->set_title('first');
        self::assertInstanceOf(\Gtk4\GParamSpec::class, $spec);

        $seen = null;
        $w->connect('notify', function (\Gtk4\GObject $o, \Gtk4\GParamSpec $p) use (&$seen): void {
            $seen = $p;
        });
        $w->emit('notify', $spec);
        self::assertSame($spec, $seen, 'the same GParamSpec, in and out');

        $this->expectException(\TypeError::class);
        $w->emit('notify', 'not a spec');
    }

    /**
     * A fundamental with a handle class (GdkEvent) and a GVariant both take null in a GValue:
     * `event` on a legacy controller carries a GdkEvent PHP can never build, and `activate`
     * on an action carries a GVariant that is null for a parameterless action.
     */
    public function testNullTravelsAsAFundamentalAndAsAVariant(): void
    {
        $controller = new \Gtk4\GtkEventControllerLegacy();
        $got = 'unset';
        $controller->connect('event', function (\Gtk4\GtkEventControllerLegacy $c, mixed $event) use (&$got): bool {
            $got = $event;
            return false;
        });
        $controller->emit('event', null);
        self::assertNull($got, 'a null GdkEvent arrives as null');

        $action = new \Gtk4\GSimpleAction('plain', null);
        $param = 'unset';
        $action->connect('activate', function (\Gtk4\GSimpleAction $a, mixed $p) use (&$param): void {
            $param = $p;
        });
        $action->emit('activate', null);
        self::assertNull($param, 'a null GVariant arrives as null');

        $this->expectException(\TypeError::class);
        $controller->emit('event', 'not an event');
    }

    /** G_TYPE_ULONG, read: a memory output stream's data-size is a gulong property. */
    public function testAnUnsignedLongPropertyReadsAsInt(): void
    {
        $stream = \Gtk4\GMemoryOutputStream::new_resizable();
        self::assertSame(0, $stream->data_size);
        $stream->write_bytes('seven!!', null);
        self::assertSame(7, $stream->get_property('data-size'));
        self::assertSame($stream->get_data_size(), $stream->data_size, 'the getter agrees');
    }

    /**
     * The 64-bit integers, both ways - GTK has no signal of either type, and its few 64-bit
     * properties sit on classes php-gtk4 does not bind (GtkMediaStream, GdkDeviceTool,
     * GdkDmabufTextureBuilder), so WebKit's are where the arms get exercised: page-id is a guint64
     * read and Download::received-data carries a guint64 argument.
     */
    public function testTheWideIntegersTravelBothWays(): void
    {
        Features::requires('webkit');
        $view = new \Gtk4\WebKitWebView();
        self::assertGreaterThan(0, $view->page_id, 'a page id is assigned at construction');
        self::assertSame($view->get_page_id(), $view->page_id, 'the getter agrees');

        $download = $view->download_uri('about:blank');
        $got = 'unset';
        $download->connect('received-data', function (\Gtk4\WebKitDownload $d, int $length) use (&$got): void {
            $got = $length;
        });
        $download->emit('received-data', PHP_INT_MAX);
        self::assertSame(PHP_INT_MAX, $got, 'a guint64 argument round-trips at the top of the PHP range');
        $download->cancel();

        $this->expectException(\ValueError::class);
        $download->emit('received-data', -1);
    }

    /**
     * A guint64 above PHP_INT_MAX has no PHP int: it used to read as a negative one (2**63 as
     * PHP_INT_MIN), which a guint64 write refuses (check_range). GdkDeviceTool's serial is
     * construct-only, so only GtkBuilder can set it that high. var_dump() shows its digits.
     */
    public function testAnUnsignedValueAbovePhpIntMaxIsRefusedNotNegative(): void
    {
        $builder = new \Gtk4\GtkBuilder();
        $builder->add_from_string('<interface><object class="GdkDeviceTool" id="t">'
            . '<property name="serial">9223372036854775808</property>'
            . '<property name="hardware-id">' . PHP_INT_MAX . '</property></object></interface>');
        $tool = $builder->get_object('t');
        self::assertNotNull($tool);
        self::assertSame(PHP_INT_MAX, $tool->get_property('hardware-id'), 'the top of the PHP range still fits');

        ob_start();
        var_dump($tool);
        self::assertStringContainsString('9223372036854775808', (string) ob_get_clean(), 'a dump does not throw');

        $this->expectException(\OverflowException::class);
        $this->expectExceptionMessage('9223372036854775808 does not fit a PHP int');
        $tool->get_property('serial');
    }

    /**
     * A GError argument, both ways: it reached PHP as a Gtk4\GError, and a Gtk4\GError handed to
     * emit() was refused ("expected GError, Gtk4\GError given") - only WebKit has such a signal.
     */
    public function testAGErrorArgumentTravelsBothWays(): void
    {
        Features::requires('webkit');
        $view = new \Gtk4\WebKitWebView();
        $got = null;
        $view->connect(
            'load-failed',
            function (\Gtk4\WebKitWebView $v, \Gtk4\WebKitLoadEvent $e, string $uri, GError $error) use (&$got): bool {
                $got = [$uri, $error->getMessage(), $error->getCode(), $error->getDomain()];
                return true;   // handled: no error page
            },
        );
        $sent = new GError('it failed', 7);
        self::assertTrue($view->emit('load-failed', \Gtk4\WebKitLoadEvent::Started, 'php-gtk4:x', $sent));
        self::assertSame(['php-gtk4:x', 'it failed', 7, 'php-gtk4-error-quark'], $got);

        // GLib would cut the message at the NUL and wrap the code to 0: refused, nothing emitted
        $view->connect('load-failed', $this->latch());
        foreach ([new GError("before\0after", 7), new GError('x', 1 << 32)] as $bad) {
            try {
                $view->emit('load-failed', \Gtk4\WebKitLoadEvent::Started, 'php-gtk4:x', $bad);
                self::fail('a GError GLib cannot carry was emitted');
            } catch (\ValueError) {
                self::assertFalse($this->latched(), 'the handler ran');
            }
        }

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('expected Gtk4\GError for GError, RuntimeException given');
        $view->emit('load-failed', \Gtk4\WebKitLoadEvent::Started, 'php-gtk4:x', new \RuntimeException('no'));
    }

    /**
     * A GValue argument - a value of any type, GtkDropTarget::drop's payload - carries the type
     * of the PHP value both ways; it was "unsupported GType GValue" before.
     */
    public function testAGValueArgumentCarriesTheValueItHolds(): void
    {
        $target = new \Gtk4\GtkDropTarget('string', \Gtk4\GdkDragAction::COPY);
        $got = [];
        $target->connect('drop', function (\Gtk4\GtkDropTarget $t, mixed $value) use (&$got): bool {
            $got[] = $value;
            return true;
        });
        $label = new \Gtk4\GtkLabel('x');
        foreach (['text', 42, 2.5, false, $label, null] as $value) {
            $target->emit('drop', $value, 0.0, 0.0);
        }
        self::assertSame(['text', 42, 2.5, false, $label, null], $got);

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('expected a string, int, float, bool or GObject handle for GValue, array given');
        $target->emit('drop', [], 0.0, 0.0);
    }

    /**
     * zval_get_string() answers "" when __toString() throws; the value was then written and the
     * exception arrived afterwards. Nothing is written now.
     */
    public function testAStringConversionThatThrowsWritesNothing(): void
    {
        $w = $this->window();
        $w->title = 'kept';
        $w->set_css_classes(['kept']);
        $thrower = new class {
            public function __toString(): string
            {
                throw new \RuntimeException('no string today');
            }
        };
        $attempts = [
            '$w->title = $o;',
            '$w->css_classes = ["a", $o];',
        ];
        foreach ($attempts as $code) {
            try {
                $this->weakly($code, ['w' => $w, 'o' => $thrower]);
                self::fail("$code did not throw");
            } catch (\RuntimeException $e) {
                self::assertSame('no string today', $e->getMessage());
            }
        }
        self::assertSame('kept', $w->title);
        self::assertSame(['kept'], $w->css_classes);
    }
}
