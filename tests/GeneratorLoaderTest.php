<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PhpGtk4\Gen\Gir;

use const PhpGtk4\Gen\NS_GIR;

use PHPUnit\Framework\TestCase;

/**
 * gen/gir/loader.php: what each XPath query of the loader reads from a .gir file, on a small
 * namespace of its own, and that a failed query is an error rather than "no nodes".
 */
final class GeneratorLoaderTest extends TestCase
{
    private const GIR = <<<'XML'
        <?xml version="1.0"?>
        <repository version="1.2" xmlns="http://www.gtk.org/introspection/core/1.0"
            xmlns:c="http://www.gtk.org/introspection/c/1.0" xmlns:glib="http://www.gtk.org/introspection/glib/1.0">
          <namespace name="Ldr" c:identifier-prefixes="Ldr" c:symbol-prefixes="ldr">
            <alias name="Span" c:type="LdrSpan"><type name="gint64" c:type="gint64"/></alias>
            <class name="Widget" c:type="LdrWidget" parent="GObject.Object" glib:type-name="LdrWidget"
                glib:get-type="ldr_widget_get_type">
              <doc xml:space="preserve">  A widget.  </doc>
              <implements name="Shape"/>
              <constructor name="new" c:identifier="ldr_widget_new">
                <return-value transfer-ownership="none"><type name="Widget" c:type="LdrWidget*"/></return-value>
              </constructor>
              <method name="set_span" c:identifier="ldr_widget_set_span">
                <return-value transfer-ownership="none"><type name="none" c:type="void"/></return-value>
                <parameters>
                  <instance-parameter name="self"><type name="Widget" c:type="LdrWidget*"/></instance-parameter>
                  <parameter name="span" transfer-ownership="none"><type name="Span" c:type="LdrSpan"/></parameter>
                </parameters>
              </method>
              <function name="sum" c:identifier="ldr_widget_sum">
                <return-value transfer-ownership="none"><type name="gint" c:type="gint"/></return-value>
                <parameters>
                  <parameter name="values" transfer-ownership="none">
                    <array length="1" zero-terminated="0" c:type="const gint*"><type name="gint" c:type="gint"/></array>
                  </parameter>
                  <parameter name="n" transfer-ownership="none"><type name="gint" c:type="gint"/></parameter>
                  <parameter name="..." transfer-ownership="none"><varargs/></parameter>
                </parameters>
              </function>
              <virtual-method name="draw">
                <return-value transfer-ownership="none"><type name="none" c:type="void"/></return-value>
              </virtual-method>
              <property name="label" writable="1"><type name="utf8" c:type="gchar*"/></property>
              <glib:signal name="moved">
                <return-value transfer-ownership="none"><type name="none" c:type="void"/></return-value>
                <parameters>
                  <parameter name="x" transfer-ownership="none"><type name="gint" c:type="gint"/></parameter>
                  <parameter name="y" transfer-ownership="none"><type name="gint" c:type="gint"/></parameter>
                </parameters>
              </glib:signal>
            </class>
            <record name="WidgetClass" c:type="LdrWidgetClass" glib:is-gtype-struct-for="Widget">
              <field name="parent_class"><type name="GObject.ObjectClass" c:type="GObjectClass"/></field>
            </record>
            <record name="Point" c:type="LdrPoint">
              <field name="x" writable="1"><type name="gint" c:type="gint"/></field>
            </record>
            <interface name="Shape" c:type="LdrShape" glib:type-name="LdrShape" glib:get-type="ldr_shape_get_type">
              <prerequisite name="GObject.Object"/>
            </interface>
            <enumeration name="Side" c:type="LdrSide">
              <member name="left" value="0" c:identifier="LDR_SIDE_LEFT"/>
              <member name="right" value="1" c:identifier="LDR_SIDE_RIGHT"/>
            </enumeration>
            <constant name="MAX" value="7" c:type="LDR_MAX"><type name="gint" c:type="gint"/></constant>
          </namespace>
        </repository>
        XML;

    public static function setUpBeforeClass(): void
    {
        $gen = __DIR__ . '/../gen/gir';
        require_once $gen . '/config.php';
        require_once $gen . '/model.php';
        require_once $gen . '/loader.php';
    }

    public function testEveryQueryOfTheLoaderReadsItsElements(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'gir');
        self::assertIsString($file);
        try {
            file_put_contents($file, self::GIR);
            $gir = new Gir();
            $gir->load($file);
        } finally {
            unlink($file);
        }

        $widget = $gir->types['Ldr.Widget'];
        self::assertSame('A widget.', $widget->doc);
        self::assertSame(['Ldr.Shape'], $widget->implements);
        self::assertSame(['new', 'set_span', 'sum'], array_map(fn($f) => $f->name, $widget->funcs));
        self::assertSame('', $widget->funcs[0]->doc, 'no <doc> reads as an empty one');
        $span = $widget->funcs[1];
        self::assertSame('LdrWidget', $span->selfCtype);
        self::assertSame('gint64', $span->params[0]->type->name, 'read through the alias');
        $sum = $widget->funcs[2];
        self::assertTrue($sum->varargs);
        self::assertTrue($sum->params[0]->type->isArray);
        self::assertSame('gint', $sum->params[0]->type->element?->name);
        self::assertSame(['draw'], array_map(fn($f) => $f->name, $widget->vfuncs));
        self::assertSame('label', $widget->props[0]['name']);
        self::assertSame(['moved' => 2], $widget->signals);
        self::assertSame(['parent_class'], $gir->types['Ldr.WidgetClass']->fields);
        self::assertSame(['x'], array_column($gir->types['Ldr.Point']->recordFields, 'name'));
        self::assertSame(['GObject.Object'], $gir->types['Ldr.Shape']->prerequisites);
        self::assertSame(['left', 'right'], array_column($gir->types['Ldr.Side']->members, 'name'));
        self::assertSame(
            [['name' => 'MAX', 'value' => 7, 'deprecated' => false, 'version' => null]],
            $gir->types['Ldr.constants']->members,
        );
    }

    public function testAFailedQueryThrowsWhereAnEmptyResultIsNoNodes(): void
    {
        $doc = new \DOMDocument();
        $doc->loadXML(self::GIR);
        $x = new \DOMXPath($doc);
        $x->registerNamespace('g', NS_GIR);
        $query = new \ReflectionMethod(Gir::class, 'query');

        $none = $query->invoke(null, $x, '//g:nothing');
        self::assertInstanceOf(\DOMNodeList::class, $none);
        self::assertSame(0, $none->length);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XPath query failed: g:[');
        @$query->invoke(null, $x, 'g:[');
    }
}
