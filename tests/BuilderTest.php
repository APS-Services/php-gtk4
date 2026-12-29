<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GError;
use Gtk4\GObject;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkButton;
use Gtk4\GtkLabel;
use Gtk4\GtkShortcut;
use Gtk4\GtkWindow;

/**
 * A .ui document from PHP. Two things here are not the generator's mechanical translation: the
 * string-parsing methods take no length (GTK's `gssize` let a script read past the buffer), and
 * `set_handlers()` installs the GtkBuilderScope that resolves `<signal handler="...">` to a PHP
 * callable - GTK 4 dropped gtk_builder_connect_signals(), so without it every document with a
 * signal failed with "No function named".
 */
final class BuilderTest extends GtkTestCase
{
    private const string UI = <<<'XML'
        <interface>
          <object class="GtkBox" id="root">
            <property name="orientation">vertical</property>
            <child><object class="GtkLabel" id="lbl"><property name="label">from XML</property></object></child>
            <child><object class="GtkButton" id="btn">
              <property name="label">click</property>
              <signal name="clicked" handler="on_click"/>
            </object></child>
          </object>
        </interface>
        XML;

    /** The same document without the <signal> element, for the cases that do not need a handler. */
    private static function plainUi(): string
    {
        return str_replace('<signal name="clicked" handler="on_click"/>', '', self::UI);
    }

    public function testObjectsComeBackAsTheirOwnClasses(): void
    {
        $builder = new GtkBuilder();
        self::assertTrue($builder->add_from_string(self::plainUi()));
        self::assertInstanceOf(GtkBox::class, $builder->get_object('root'));
        self::assertInstanceOf(GtkLabel::class, $builder->get_object('lbl'));
        self::assertInstanceOf(GtkButton::class, $builder->get_object('btn'));
        self::assertNull($builder->get_object('nope'));
        self::assertCount(3, $builder->get_objects());
    }

    public function testPropertiesFromTheDocumentAreApplied(): void
    {
        $builder = new GtkBuilder();
        $builder->add_from_string(self::plainUi());
        $label = $builder->get_object('lbl');
        self::assertInstanceOf(GtkLabel::class, $label);
        self::assertSame('from XML', $label->get_label());
    }

    public function testAddFromStringTakesNoLength(): void
    {
        // GTK takes the length separately; a PHP string carries its own, and a wrong one read
        // past the end of the buffer.
        $method = new \ReflectionMethod(GtkBuilder::class, 'add_from_string');
        self::assertSame(1, $method->getNumberOfParameters());
    }

    public function testAnInvalidDocumentThrowsInsteadOfAborting(): void
    {
        // GtkBuilder::new_from_string() g_error()s (kills the process) on the same input, which is
        // why it is not bound at all.
        self::assertFalse(method_exists(GtkBuilder::class, 'new_from_string'));
        $this->expectException(GError::class);
        new GtkBuilder()->add_from_string('<interface><object class="NoSuchClass" id="x"/></interface>');
    }

    public function testMalformedXmlThrows(): void
    {
        $this->expectException(GError::class);
        new GtkBuilder()->add_from_string('not xml at all');
    }

    public function testHandlersAreCalledWithTheEmittingObject(): void
    {
        $seen = [];
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_click' => function (GtkButton $button) use (&$seen): void {
            $seen[] = $button->get_label();
        }]);
        $builder->add_from_string(self::UI);
        $button = $builder->get_object('btn');
        self::assertInstanceOf(GtkButton::class, $button);
        $button->emit('clicked');
        $button->emit('clicked');
        self::assertSame(['click', 'click'], $seen);
    }

    /** @return iterable<string, array{string}> */
    public static function threadedTypeSpellings(): iterable
    {
        yield 'class' => ['class="GDBusAuthObserver"'];
        // resolved through g_module_symbol(): on Windows it finds GIO's function, on Linux the
        // extension's libraries are loaded privately and GTK refuses the name before the scope's check
        yield 'type-func' => ['class="GDBusAuthObserver" type-func="g_dbus_auth_observer_get_type"'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('threadedTypeSpellings')]
    public function testATypeOtherThreadsReleaseIsNoObjectOfTheDocument(string $type): void
    {
        // a <signal> closure is tracked without its instance, and GLib's worker may finalize a
        // D-Bus object at any moment: the PHP scope refuses the type, however it is named
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_allow' => fn(): bool => true]);
        $this->expectException(GError::class);
        $builder->add_from_string("<interface><object $type id=\"o\">"
            . '<signal name="allow-mechanism" handler="on_allow"/></object></interface>');
    }

    public function testAnUnknownHandlerIsAParseError(): void
    {
        $builder = new GtkBuilder();
        $builder->set_handlers(['something_else' => fn() => null]);
        $this->expectExceptionMessage("No handler named 'on_click' was given to GtkBuilder::set_handlers()");
        $builder->add_from_string(self::UI);
    }

    public function testHandlersMustBeSetBeforeParsing(): void
    {
        // GTK connects while parsing, so a scope installed afterwards is too late to help.
        $builder = new GtkBuilder();
        $this->expectExceptionMessage("No handler named 'on_click'");
        $builder->add_from_string(self::UI);
    }

    /**
     * GTK's own scope resolves a handler name as a C symbol of the whole process, so a document
     * could name `abort` (or anything else exported) and have it called with the widget as its
     * argument. Every builder gets php-gtk4's scope from its constructor on: a name resolves
     * from set_handlers() or not at all.
     */
    public function testADocumentCannotNameACFunction(): void
    {
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_click' => fn() => null]);
        $this->expectExceptionMessage("No handler named 'abort'");
        $builder->add_from_string(str_replace('handler="on_click"', 'handler="abort"', self::UI));
    }

    /** A handler connected by the document is disconnected at shutdown like connect()'s. */
    public function testDocumentHandlersAreTornDownWithTheRequest(): void
    {
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_click' => fn() => null]);
        $builder->add_from_string(self::UI);

        self::assertInstanceOf(GtkButton::class, $builder->get_object('btn'));
        // the real assertion is tests/scripts/shutdown.php, which keeps such a widget alive into
        // RSHUTDOWN; here: setting handlers twice replaces the array, it does not stack scopes
        $builder->set_handlers(['on_click' => fn() => null]);
        self::assertTrue($builder->get_scope() === $builder->get_scope());
    }

    public function testSwappedIsRefusedForAPhpHandler(): void
    {
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_click' => fn() => null]);
        $this->expectExceptionMessage('swapped');
        $builder->add_from_string(str_replace('handler="on_click"', 'handler="on_click" swapped="yes"', self::UI));
    }

    public function testHandlersRejectsANonCallable(): void
    {
        $this->expectException(\TypeError::class);
        new GtkBuilder()->set_handlers(['on_click' => 'no_such_function_at_all']);
    }

    public function testHandlersRejectsAPositionalArray(): void
    {
        $this->expectException(\ValueError::class);
        new GtkBuilder()->set_handlers([fn() => null]);
    }

    public function testExposeObjectMakesAPhpObjectVisibleToTheDocument(): void
    {
        $builder = new GtkBuilder();
        $label = new GtkLabel('exposed');
        $builder->expose_object('outside', $label);
        self::assertSame($label, $builder->get_object('outside'));
    }

    public function testAddObjectsFromStringBuildsOnlyWhatItIsAskedFor(): void
    {
        $builder = new GtkBuilder();
        self::assertTrue($builder->add_objects_from_string(self::plainUi(), ['lbl']));
        self::assertInstanceOf(GtkLabel::class, $builder->get_object('lbl'));
        self::assertNull($builder->get_object('btn'), 'btn was not asked for');
    }

    /** GTK refuses an empty id list with a CRITICAL and builds nothing: a ValueError first. */
    public function testAddObjectsFromStringNeedsAnId(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($object_ids) must name at least one object');
        new GtkBuilder()->add_objects_from_string(self::plainUi(), []);
    }

    public function testTranslationDomainRoundTrips(): void
    {
        $builder = new GtkBuilder();
        self::assertNull($builder->get_translation_domain());
        $builder->set_translation_domain('php-gtk4');
        self::assertSame('php-gtk4', $builder->get_translation_domain());
    }

    public function testCurrentObjectRoundTrips(): void
    {
        $builder = new GtkBuilder();
        $label = new GtkLabel('current');
        self::assertNull($builder->get_current_object());
        $builder->set_current_object($label);
        self::assertSame($label, $builder->get_current_object());
    }

    public function testCurrentObjectCannotBeCleared(): void
    {
        // GIR says the parameter is nullable; GTK's own precondition rejects NULL (it CRITICALs
        // and changes nothing), so the binding does not offer it - passing null is a TypeError
        // the engine raises from the arginfo, which is what this pins.
        $parameter = new \ReflectionMethod(GtkBuilder::class, 'set_current_object')->getParameters()[0];
        self::assertFalse($parameter->allowsNull(), 'GTK CRITICALs on a NULL current object');
    }

    public function testAHandlerThatThrowsGoesThroughTheExceptionBoundary(): void
    {
        $builder = new GtkBuilder();
        $builder->set_handlers(['on_click' => function (): void {
            throw new \RuntimeException('from the .ui handler');
        }]);
        $builder->add_from_string(self::UI);
        $button = $builder->get_object('btn');
        self::assertInstanceOf(GtkButton::class, $button);

        $caught = $this->captureHandlerException(static fn() => $button->emit('clicked'));
        self::assertNotNull($caught);
        self::assertSame('from the .ui handler', $caught[0]);
        self::assertSame('on_click', $caught[1], 'the origin names the handler from the document');
    }

    public function testGetObjectsAnswersWithHandles(): void
    {
        $builder = new GtkBuilder();
        $builder->add_from_string(self::plainUi());
        foreach ($builder->get_objects() as $object) {
            self::assertInstanceOf(GObject::class, $object);
        }
    }

    /**
     * A handler given by reference: the signal closure kept the reference, not the object, so
     * reassigning the variable freed the handler while the closure still pointed at it.
     */
    public function testAHandlerGivenByReferenceLivesAsLongAsItsClosure(): void
    {
        $handler = new class {
            public int $calls = 0;

            public function __invoke(): void
            {
                $this->calls++;
            }
        };
        $weak = \WeakReference::create($handler);
        $handlers = ['on_click' => &$handler];
        $builder = new GtkBuilder();
        $builder->set_handlers($handlers);
        $builder->add_from_string(self::UI);
        $handler = null;
        unset($handlers);

        $alive = $weak->get();
        self::assertNotNull($alive, 'the closure keeps the handler alive');
        $button = $builder->get_object('btn');
        self::assertInstanceOf(GtkButton::class, $button);
        $button->emit('clicked');
        self::assertSame(1, $alive->calls);
    }

    /** @return array<string, array{string, string}> a document GTK's own parsers would end the process on */
    public static function documentsGtkCannotSurvive(): array
    {
        $many = implode('|', array_fill(0, 21, 'a'));
        $shortcut = static fn(string $properties): string => '<interface><object class="GtkShortcut" id="s">'
            . $properties . '</object></interface>';
        $refusedShortcut = $shortcut('<property name="action">signal(activate)</property>'
            . '<property name="arguments">(1,)</property>');
        // a factory whose document holds $item inside its list item (GTK parses it with its C scope)
        $factory = static fn(string $item): string => '<interface><object class="GtkBuilderListItemFactory" '
            . 'id="f"><property name="bytes">' . htmlspecialchars(
                '<interface><template class="GtkListItem"><property name="child">' . $item
                . '</property></template></interface>',
                ENT_XML1,
            ) . '</property></object></interface>';
        return [
            'a trigger of many alternatives' => [
                $shortcut("<property name=\"trigger\">$many</property>"),
                "must not hold a shortcut trigger of more than 20 alternatives ('|') (line 1)",
            ],
            'an alternative trigger of many alternatives' => [
                '<interface><object class="GtkAlternativeTrigger" id="s">'
                . "<property name=\"first\">$many</property><property name=\"second\">b</property>"
                . '</object></interface>',
                "must not hold a shortcut trigger of more than 20 alternatives ('|')",
            ],
            'a signal action with arguments' => [
                $refusedShortcut,
                'must not hold a GtkShortcut that pairs a signal action',
            ],
            'arguments before the signal action' => [
                $shortcut('<property name="arguments">(1,)</property>'
                    . '<property name="action">signal(activate)</property>'),
                'must not hold a GtkShortcut that pairs a signal action',
            ],
            'an indented signal action with arguments' => [
                $shortcut("<property name=\"action\">\n  signal(activate)\n</property>"
                    . '<property name="arguments">(1,)</property>'),
                'unchecked (line 3)',
            ],
            'an action bound at run time, with arguments' => [
                $shortcut('<binding name="action"><constant type="GtkShortcutAction">signal(activate)</constant>'
                    . '</binding><property name="arguments">(1,)</property>'),
                'an action bound at run time',
            ],
            'a class given by type-func' => [
                '<interface><object class="GtkLabel" type-func="gtk_shortcut_get_type" id="s">'
                . "<property name=\"trigger\">$many</property></object></interface>",
                'more than 20 alternatives',
            ],
            'a trigger constant in an expression' => [
                '<interface><object class="GtkLabel" id="s"><binding name="label">'
                . "<constant type=\"GtkShortcutTrigger\">$many</constant></binding></object></interface>",
                'more than 20 alternatives',
            ],
            'a child of an object that takes none' => [
                '<interface><object class="GtkAlternativeTrigger" id="s"><child><object class="GtkLabel"/>'
                . '</child></object></interface>',
                'must not hold a <child> of a GtkAlternativeTrigger, which is no GtkBuildable',
            ],
            "a list item factory's own document" => [
                '<interface><object class="GtkBuilderListItemFactory" id="s"><property name="bytes"><![CDATA['
                . $refusedShortcut . ']]></property></object></interface>',
                'unchecked (line 1 of the document in the `bytes` of the GtkBuilderListItemFactory at line 1)',
            ],
            'a signal action given as an object, with arguments' => [
                $shortcut('<property name="action"><object class="GtkSignalAction">'
                    . '<property name="signal-name">activate</property></object></property>'
                    . '<property name="arguments">(1,)</property>'),
                'must not hold a GtkShortcut that pairs a signal action',
            ],
            'a named action without its name' => [
                '<interface><object class="GtkNamedAction" id="s"/></interface>',
                'must not hold a GtkNamedAction without a `action-name` when GTK constructs it, which GTK asserts on',
            ],
            'a signal action with an empty name' => [
                '<interface><object class="GtkSignalAction" id="s"><property name="signal-name"></property>'
                . '</object></interface>',
                'must not hold a GtkSignalAction without a `signal-name`',
            ],
            'an action() without a name' => [
                $shortcut('<property name="action">action()</property>'),
                'must not hold a shortcut action `action()` or `signal()` without a name',
            ],
            'a signal() without a name, indented' => [
                $shortcut("<property name=\"action\">\n  signal()\n</property>"),
                'without a name, which GTK asserts on',
            ],
            'a named action whose name comes after a tag that constructs it' => [
                '<interface><object class="GtkNamedAction" id="s"><unknown/>'
                . '<property name="action-name">win.close</property></object></interface>',
                'must not hold a GtkNamedAction without a `action-name` when GTK constructs it',
            ],
            'a signal action whose name comes after a tag that constructs it' => [
                '<interface><object class="GtkSignalAction" id="s"><unknown/>'
                . '<property name="signal-name">activate</property></object></interface>',
                'must not hold a GtkSignalAction without a `signal-name` when GTK constructs it',
            ],
            'an unnamed action as the initial value of a bound property' => [
                '<interface><object class="GtkLabel" id="l"/><object class="GtkShortcut" id="s">'
                . '<property name="action" bind-source="l" bind-property="label">action()</property>'
                . '</object></interface>',
                'must not hold a shortcut action `action()` or `signal()` without a name',
            ],
            'a trigger of many alternatives as the initial value of a bound property' => [
                '<interface><object class="GtkLabel" id="l"/><object class="GtkShortcut" id="s">'
                . '<property name="trigger" bind-source="l" bind-property="label">'
                . implode('|', array_fill(0, 21, 'a')) . '</property></object></interface>',
                'more than 20 alternatives',
            ],
            'a signal action with arguments when GTK constructs the shortcut, replaced later' => [
                $shortcut('<property name="action">signal(move-cursor)</property>'
                    . '<property name="arguments">(0,1,false,false)</property><unknown/>'
                    . '<property name="action">action(win.close)</property>'),
                'with arguments when GTK constructs it, which GTK passes to the signal unchecked',
            ],
            'an unnamed action in a second columns block' => [
                '<interface><object class="GtkListStore" id="s"><columns><column type="gchararray"/></columns>'
                . '<columns><column type="GtkShortcutAction"/></columns>'
                . '<data><row><col id="0">signal()</col></row></data></object></interface>',
                'must not hold a shortcut action `action()` or `signal()` without a name',
            ],
            'a columns block after data' => [
                '<interface><object class="GtkListStore" id="s"><columns><column type="GtkShortcutAction"/>'
                . '</columns><data><row><col id="0">action(a.b)</col></row></data>'
                . '<columns><column type="gchararray"/></columns>'
                . '<data><row><col id="0">signal()</col></row></data></object></interface>',
                'must not hold a <columns> block after a <data> block, which GTK ignores',
            ],
            'a constructor=' => [
                '<interface><object class="GtkBox" id="c"/><object class="GtkLabel" id="s" constructor="c"/>'
                . '</interface>',
                'must not hold a constructor=, which no GTK 4 class supports',
            ],
            'an unnamed action in a list store cell' => [
                '<interface><object class="GtkListStore" id="s"><columns><column type="GtkShortcutAction"/>'
                . '</columns><data><row><col id="0">signal()</col></row></data></object></interface>',
                'must not hold a shortcut action `action()` or `signal()` without a name',
            ],
            'a trigger of many alternatives in a list store cell' => [
                '<interface><object class="GtkListStore" id="s"><columns><column type="gchararray"/>'
                . '<column type="GtkShortcutTrigger"/></columns><data><row><col id="1">'
                . implode('|', array_fill(0, 21, 'a')) . '</col></row></data></object></interface>',
                'more than 20 alternatives',
            ],
            'an abstract class' => [
                '<interface><object class="GtkWidget" id="s"/></interface>',
                'must not hold an <object> of class GtkWidget, which is no GObject class GTK can instantiate',
            ],
            'an interface' => [
                '<interface><object class="GtkOrientable" id="s"/></interface>',
                'an <object> of class GtkOrientable',
            ],
            'a boxed class whose guessed get-type function takes an argument' => [
                '<interface><object class="CairoSurface" id="s"/></interface>',
                'an <object> of class CairoSurface',
            ],
            "a type-func in a factory's document" => [
                $factory('<object class="GtkLabel" type-func="gtk_label_get_type"/>'),
                "must not hold a type-func, which GTK's own scope (the one a factory's document gets) looks up",
            ],
            "a signal in a factory's document" => [
                $factory('<object class="GtkLabel"><signal name="notify" handler="abort"/></object>'),
                'must not hold a <signal>, which',
            ],
            "a closure in a factory's document" => [
                $factory('<object class="GtkLabel"><binding name="label"><closure type="gchararray" '
                    . 'function="abort"/></binding></object>'),
                'must not hold a <closure>, whose function',
            ],
            "a column type no GIR file names, in a factory's document" => [
                $factory('<object class="GtkListStore"><columns><column type="PhpGtk4NoSuchType"/></columns>'
                    . '</object>'),
                "must not hold the type name 'PhpGtk4NoSuchType', which no GIR file names",
            ],
            'a widget bound to the parent of the object itself' => [
                '<object class="GtkBox"><child><object class="GtkButton"><binding name="child">'
                    . '<lookup name="parent"/></binding></object></child></object>',
                'must not hold a widget inside itself',
            ],
            'a widget bound to the parent of the object the binding names' => [
                '<object class="GtkBox"><child><object class="GtkButton" id="b"><binding name="child" object="b">'
                    . '<lookup name="parent"/></binding></object></child></object>',
                'must not hold a widget inside itself',
            ],
            'a widget bound to a parent that another binding gives' => [
                '<object class="GtkBox" id="x"><child><object class="GtkButton"><binding name="child">'
                    . '<lookup name="parent">x</lookup></binding></object></child></object>'
                    . '<object class="GtkButton"><binding name="child"><constant>x</constant></binding></object>',
                'must not hold a widget inside itself',
            ],
            'a widget bound to the one its controller is on' => [
                '<object class="GtkBox"><child><object class="GtkGestureClick" id="click"/></child><child>'
                    . '<object class="GtkButton"><binding name="child"><lookup name="widget" type="GtkEventController">'
                    . 'click</lookup></binding></object></child></object>',
                'must not hold a widget inside itself',
            ],
            'a widget inside itself that a paintable shows' => [
                '<object class="GtkWidgetPaintable"><property name="widget">x</property></object>'
                    . '<object class="GtkBox" id="x"><child><object class="GtkButton"><binding name="child">'
                    . '<constant>x</constant></binding></object></child></object>',
                'must not hold a widget inside itself',
            ],
            "a widget inside itself, in a factory's document" => [
                $factory('<object class="GtkButton" id="a"><property name="child">a</property></object>'),
                'must not hold a widget inside itself (line 1 of the document in the `bytes`',
            ],
            "a type name no GIR file names, in a factory's document" => [
                $factory('<object class="PhpGtk4NoSuchClass"/>'),
                "must not hold the type name 'PhpGtk4NoSuchClass', which no GIR file names",
            ],
        ];
    }

    /**
     * GTK parses a trigger one recursion level per '|' (a long one overflowed the stack) and hands a
     * signal action its arguments unchecked: a document doing either is refused before GTK reads
     * it, and the builder is left as it was.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('documentsGtkCannotSurvive')]
    public function testADocumentGtkCannotSurviveIsRefusedBeforeGtkReadsIt(string $ui, string $message): void
    {
        $builder = new GtkBuilder();
        try {
            $builder->add_from_string($ui);
            self::fail('the document was read');
        } catch (\ValueError $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $builder->get_objects());
    }

    /** The same check covers the other ways a document comes in. */
    public function testEveryWayADocumentComesInIsChecked(): void
    {
        [$ui] = self::documentsGtkCannotSurvive()['a signal action with arguments'];
        $file = (string) tempnam(sys_get_temp_dir(), 'ui');
        file_put_contents($file, $ui);
        $calls = [
            'add_objects_from_string' => fn(GtkBuilder $b) => $b->add_objects_from_string($ui, ['s']),
            'add_from_file' => fn(GtkBuilder $b) => $b->add_from_file($file),
            'add_objects_from_file' => fn(GtkBuilder $b) => $b->add_objects_from_file($file, ['s']),
        ];
        $precompiled = (string) tempnam(sys_get_temp_dir(), 'ui');
        file_put_contents($precompiled, "GBU\0\0\x09");
        $calls['add_from_file (precompiled)'] = fn(GtkBuilder $b) => $b->add_from_file($precompiled);
        try {
            foreach ($calls as $method => $call) {
                try {
                    $call(new GtkBuilder());
                    self::fail("$method read the document");
                } catch (\ValueError $e) {
                    self::assertStringContainsString(
                        'GtkBuilder::' . strtok($method, ' ') . '(): Argument #1',
                        $e->getMessage(),
                    );
                }
            }
        } finally {
            unlink($file);
            unlink($precompiled);
        }
    }

    /**
     * type-func names a C function GTK calls: only a `*_get_type` one is resolved - the C scope
     * called whatever the document named, and type-func="abort" ended the process.
     */
    public function testATypeFuncIsOnlyEverAGetTypeFunction(): void
    {
        foreach (['abort', 'g_variant_get_type'] as $function) {
            try {
                new GtkBuilder()->add_from_string(
                    "<interface><object class=\"GtkLabel\" type-func=\"$function\" id=\"x\"/></interface>",
                );
                self::fail("type-func=\"$function\" was resolved");
            } catch (GError $e) {
                self::assertStringContainsString("Invalid type function '$function'", $e->getMessage());
            }
        }

        $builder = new GtkBuilder();
        $builder->add_from_string(
            '<interface><object class="GtkLabel" type-func="gtk_button_get_type" id="b"/></interface>',
        );
        self::assertInstanceOf(\Gtk4\GtkButton::class, $builder->get_object('b'));
    }

    /** @return array<string, array{string}> GTK's singletons, whose second instance aborts in finalize */
    public static function singletonClasses(): array
    {
        return [
            'GtkNeverTrigger' => ['GtkNeverTrigger'],
            'GtkNothingAction' => ['GtkNothingAction'],
            'GtkActivateAction' => ['GtkActivateAction'],
            'GtkMnemonicAction' => ['GtkMnemonicAction'],
        ];
    }

    /**
     * GTK hands its singleton triggers and actions out through their getters; a document that
     * built one made a second, whose finalize aborts. The class is not one a document can name.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('singletonClasses')]
    public function testASingletonShortcutClassIsNoClassADocumentCanName(string $class): void
    {
        $this->expectException(GError::class);
        $this->expectExceptionMessage("Invalid object type '$class'");
        new GtkBuilder()->add_from_string("<interface><object class=\"$class\" id=\"x\"/></interface>");
    }

    /** A FIFO would hand the check one document and GTK the next: only a regular file is read. */
    public function testOnlyARegularFileIsRead(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('ext/posix is not loaded');
        }
        $fifo = sys_get_temp_dir() . '/php-gtk4-ui-' . getmypid();
        self::assertTrue(posix_mkfifo($fifo, 0o600));
        try {
            $this->expectException(\ValueError::class);
            $this->expectExceptionMessage('must name a regular file');
            new GtkBuilder()->add_from_file($fifo);
        } finally {
            unlink($fifo);
        }
    }

    /**
     * set_scope(null) used to hand GTK NULL, which installs GTK's C scope: a document could then
     * name any C symbol again. Null is a fresh scope of php-gtk4's, and another builder's is taken;
     * a scope that came another way is replaced before a document is read.
     */
    public function testAScopeIsAlwaysOneThatResolvesNoCSymbol(): void
    {
        $abort = '<interface><object class="GtkLabel" type-func="abort" id="x"/></interface>';
        $set = new GtkBuilder();
        $set->set_scope(null);
        $set->set_scope(new GtkBuilder()->get_scope());
        // GTK installs its C scope for a null `scope` property, and a builder a document built never
        // had php-gtk4's: every way a document comes in puts it back first
        $written = new GtkBuilder();
        $written->scope = null;
        $outer = new GtkBuilder();
        $outer->add_from_string('<interface><object class="GtkBuilder" id="inner"/></interface>');
        $built = $outer->get_object('inner');
        self::assertInstanceOf(GtkBuilder::class, $built);
        foreach (['set_scope()' => $set, 'a property write' => $written, 'a document' => $built] as $how => $builder) {
            try {
                $builder->add_from_string($abort);
                self::fail("a builder whose scope came from $how resolved type-func=\"abort\"");
            } catch (GError $e) {
                self::assertStringContainsString("Invalid type function 'abort'", $e->getMessage(), $how);
            }
        }
    }

    /** A factory document inside a factory document, `$depth` deep (each level escaped once more). */
    private static function nestedFactories(int $depth): string
    {
        $ui = '<interface><template class="GtkListItem"></template></interface>';
        for ($i = 0; $i < $depth; $i++) {
            $ui = '<interface><object class="GtkBuilderListItemFactory"><property name="bytes">'
                . htmlspecialchars($ui, ENT_XML1) . '</property></object></interface>';
        }
        return $ui;
    }

    /** GTK parses one level at a time; the check walks them all at once, so it stops at 8. */
    public function testFactoryDocumentsNestOnlySoDeep(): void
    {
        new GtkBuilder()->add_from_string(self::nestedFactories(8));
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('GtkBuilderListItemFactory documents nested more than 8 deep');
        new GtkBuilder()->add_from_string(self::nestedFactories(9));
    }

    /** Up to the limit, and a named action with arguments, GTK builds as before. */
    public function testWhatGtkHandlesStillBuilds(): void
    {
        $builder = new GtkBuilder();
        $builder->add_from_string('<interface>'
            . '<object class="GtkShortcut" id="many"><property name="trigger">'
            . implode('|', array_fill(0, 20, 'a')) . '</property></object>'
            . '<object class="GtkShortcut" id="named"><property name="action">action(win.close)</property>'
            . '<property name="arguments">(1,)</property></object>'
            . '<object class="GtkShortcut" id="signal"><property name="action">signal(activate)</property></object>'
            . '<object class="GtkLabel" id="pipes"><property name="label">' . str_repeat('|', 200)
            . '</property></object>'
            . '<object class="GtkBuilderListItemFactory" id="factory"><property name="bytes"><![CDATA[<interface>'
            . '<template class="GtkListItem"><property name="child"><object class="GtkLabel"/></property></template>'
            . '</interface>]]></property></object>'
            . '<object class="GObject" id="plain"/>'
            . '<object class="GtkNamedAction" id="action()"><property name="action-name">win.close</property></object>'
            . '<object class="GtkShortcut" id="by-id"><binding name="action"><constant>action()</constant></binding>'
            . '</object>'
            . '<object class="GtkButton" id="bound"><binding name="child"><constant>pipes</constant></binding></object>'
            . '<object class="GtkLabel" id="mnemonic"><binding name="mnemonic-widget"><lookup name="parent">mnemonic'
            . '</lookup></binding></object>'
            . '<object class="GListStore" id="store"><property name="item-type">GObject</property>'
            . '<child><object class="GObject"/></child></object>'
            . '<object class="GtkListStore" id="rows"><columns><column type="gchararray"/></columns>'
            . '<data><row><col id="0">a|b|c</col></row></data></object>'
            . '</interface>');
        self::assertNotNull($builder->get_object('plain'));
        $bound = $builder->get_object('bound');
        self::assertInstanceOf(GtkButton::class, $bound);
        self::assertSame($builder->get_object('pipes'), $bound->get_child());
        // an untyped <constant> is the id of an object, not an action string
        self::assertInstanceOf(GtkShortcut::class, $builder->get_object('by-id'));
        $store = $builder->get_object('store');
        self::assertInstanceOf(\Gtk4\GListStore::class, $store);
        self::assertSame(1, $store->get_n_items(), 'GTK appends a list store\'s children');
        $pipes = $builder->get_object('pipes');
        self::assertInstanceOf(GtkLabel::class, $pipes);
        self::assertSame(str_repeat('|', 200), $pipes->get_label());
        self::assertNotNull($builder->get_object('factory'));
        self::assertInstanceOf(GtkShortcut::class, $builder->get_object('many'));
        $named = $builder->get_object('named');
        self::assertInstanceOf(GtkShortcut::class, $named);
        self::assertNotNull($named->get_arguments());
        self::assertInstanceOf(GtkShortcut::class, $builder->get_object('signal'));
    }

    /** Two ids that differ in a space, followed 22 times: each step doubled what the check looked at. */
    public function testALongLookupIsCheckedAtOnce(): void
    {
        $label = '<object class="GtkLabel" id="%s"><property name="mnemonic-widget"> a</property></object>';
        $lookup = str_repeat('<lookup name="mnemonic-widget" type="GtkLabel">', 22) . ' a' . str_repeat('</lookup>', 22);
        $builder = new GtkBuilder();
        $began = microtime(true);
        $builder->add_from_string('<interface>' . sprintf($label, 'a') . sprintf($label, ' a')
            . "<object class=\"GtkButton\" id=\"b\"><binding name=\"child\">$lookup</binding></object></interface>");
        self::assertLessThan(1.5, microtime(true) - $began);
        self::assertInstanceOf(GtkButton::class, $builder->get_object('b'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function childrenBoundToANamedWidget(): iterable
    {
        $window = '<object class="GtkWindow" id="window">%s</object>';
        $bind = '<property name="child" bind-source="by" bind-property="%s"%s/>';
        $lookup = '<binding name="child"><lookup name="%s">by</lookup></binding>';
        $sync = ' bind-flags="sync-create"';
        $switcher = '<object class="GtkStack" id="placed"/><object class="GtkStackSwitcher" id="by">'
            . '<property name="stack">placed</property></object>';
        $mnemonic = '<object class="GtkEntry" id="placed"/><object class="GtkLabel" id="by">'
            . '<property name="mnemonic-widget">placed</property></object>';
        $parent = '<object class="GtkBox" id="placed"><child><object class="GtkLabel" id="by"/></child></object>';
        yield 'a stack' => [$switcher . sprintf($window, sprintf($bind, 'stack', $sync)), true];
        yield 'a stack looked up' => [$switcher . sprintf($window, sprintf($lookup, 'stack')), true];
        yield 'a mnemonic widget' => [$mnemonic . sprintf($window, sprintf($bind, 'mnemonic-widget', $sync)), true];
        yield 'a parent' => [$parent . sprintf($window, sprintf($bind, 'parent', $sync)), true];
        yield 'a parent looked up' => [$parent . sprintf($window, sprintf($lookup, 'parent')), true];
        // only a later change of the source would set it
        yield 'the widget around it, without sync-create' => ['<object class="GtkBox" id="placed"><child>'
            . '<object class="GtkButton" id="window"><property name="child" bind-source="by" '
            . 'bind-property="mnemonic-widget"/></object></child></object><object class="GtkLabel" id="by">'
            . '<property name="mnemonic-widget">placed</property></object>', false];
    }

    /** A property that names a widget may name one without a parent, which the binding then places. */
    #[\PHPUnit\Framework\Attributes\DataProvider('childrenBoundToANamedWidget')]
    public function testAChildBoundToANamedWidgetBuilds(string $objects, bool $placed): void
    {
        $builder = new GtkBuilder();
        $builder->add_from_string("<interface>$objects</interface>");
        $owner = $builder->get_object('window');
        self::assertTrue($owner instanceof GtkWindow || $owner instanceof GtkButton);
        $child = $owner->get_child();
        if ($owner instanceof GtkWindow) {
            $owner->destroy();
        }
        self::assertSame($placed ? $builder->get_object('placed') : null, $child);
    }

    /** The type a .ui document's class name stands for, named as PHP names one; null for none. */
    public function testATypeNameResolvesAsADocumentWould(): void
    {
        $builder = new GtkBuilder();
        self::assertSame('GtkLabel', $builder->get_type_from_name('GtkLabel'));
        self::assertNull($builder->get_type_from_name('NoSuchTypeAnywhere'));
    }

    /**
     * A builder whose scope is GTK's C scope (a null `scope`, a builder a document built) gets
     * php-gtk4's first, as before a document: GTK's would resolve a name GTK hands out only through a
     * getter (GtkNeverTrigger), or call whatever symbol the name spells (cairo_pattern_get_type()
     * without its argument).
     */
    public function testATypeNameIsResolvedByThePhpScopeOnly(): void
    {
        $written = new GtkBuilder();
        $written->scope = null;
        $outer = new GtkBuilder();
        $outer->add_from_string('<interface><object class="GtkBuilder" id="inner"/></interface>');
        $built = $outer->get_object('inner');
        self::assertInstanceOf(GtkBuilder::class, $built);
        foreach (['a property write' => $written, 'a document' => $built] as $how => $builder) {
            self::assertNull($builder->get_type_from_name('GtkNeverTrigger'), $how);
            self::assertSame('GtkLabel', $builder->get_type_from_name('GtkLabel'), $how);
        }
    }
}
