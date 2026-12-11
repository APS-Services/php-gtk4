<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use ReflectionClass;
use ReflectionEnum;
use ReflectionExtension;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The declared types are a promise PHP does not keep for us: the engine never verifies the
 * return type of an internal function, so a wrong declaration is invisible at runtime and
 * PHPStan reasons on it anyway. `StubsTest` compares the *names* the stub and the extension
 * agree on; this compares the types against what the methods really return.
 *
 * The interface case is the one that bit (type review, 2026-08-30): `GtkEntry::get_delegate()`
 * declares `?GtkEditable` and returned a plain `Gtk4\GtkWidget`, because the concrete GtkText
 * was not bound and `wrap()` stops at the nearest registered *class*. Calling the interface's
 * own methods on the result was an `Error`.
 */
final class TypeDeclarationTest extends GtkTestCase
{
    /**
     * What GTK refuses with a CRITICAL in testGettersWithSuppliableArgumentsReturnWhatTheyDeclare():
     * an argument of the right type that does not belong - a widget that is no child of the
     * container, an iterator of another buffer, GtkUnit::None, a text window without a gutter.
     * Each is a guard the binding lacks (docs/TODO.md; CHILD_PARAMS and ARG_PRECONDITIONS in
     * gen/gir/config.php are where they go), pinned here per class so that a new one fails the
     * sweep and a fixed one has to be taken out (expectsGtkCritical() asserts both ways).
     */
    private const array UNGUARDED = [
        \Gtk4\GtkFixed::class => ['gtk_fixed_get_child_position', 'gtk_fixed_get_child_transform'],
        \Gtk4\GtkNotebook::class => [
            'gtk_notebook_get_menu_label',
            'gtk_notebook_get_tab_detachable',
            'gtk_notebook_get_tab_reorderable',
        ],
        \Gtk4\GtkOverlay::class => [
            'gtk_layout_manager_get_layout_child',
            'gtk_overlay_layout_child_get_clip_overlay',
            'gtk_overlay_layout_child_get_measure',
        ],
        \Gtk4\GtkPageSetup::class => ['Unsupported unit'],
        \Gtk4\GtkPaperSize::class => ['Unsupported unit'],
        \Gtk4\GtkPrintSettings::class => ['Unsupported unit'],
        \Gtk4\GtkTextBuffer::class => ['gtk_text_buffer_get_slice', 'gtk_text_buffer_get_text'],
        \Gtk4\GtkTextIter::class => ['_gtk_text_btree_get_text'],
        \Gtk4\GtkTextView::class => [
            'gtk_text_view_get_gutter',
            'gtk_text_view_get_iter_location',
            'gtk_text_view_get_line_yrange',
        ],
    ];

    /** Releases the owners {@see GtkInstances} pinned for the handles it handed out. */
    protected function tearDown(): void
    {
        GtkInstances::release();
        parent::tearDown();
    }

    /**
     * Every class the extension registers, abstract bases included: {@see GtkInstances} builds
     * those through their plainest concrete subclass, and the getters they *declare* are
     * exactly the ones no subclass test re-checks.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function instantiableClasses(): iterable
    {
        foreach (new ReflectionExtension('gtk4')->getClasses() as $class) {
            // a fallback's getters are its interface's, checked on a class that implements it
            if ($class->isInterface() || $class->isEnum() || GtkInstances::isInterfaceFallback($class->getName())) {
                continue;
            }
            yield $class->getName() => [$class->getName()];
        }
    }

    /** @param class-string $class */
    #[DataProvider('instantiableClasses')]
    public function testArglessGettersReturnWhatTheyDeclare(string $class): void
    {
        $reflection = new ReflectionClass($class);
        $object = $this->construct($reflection);
        if ($object === null) {
            $reason = GtkInstances::UNREACHABLE[$class] ?? GtkInstances::ENVIRONMENTAL[$class] ?? null;
            self::markTestSkipped(
                $reason === null
                    ? "$class has no instance this test can build"
                    : "$class cannot be built: $reason",
            );
        }

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($this->isSafeGetter($method, $class) && $method->getNumberOfParameters() === 0) {
                $this->assertAnswersAsDeclared($object, $method, []);
            }
        }
        // The finding is the assertion inside the loop. There is nothing true left to assert
        // here - a class whose getters all refuse to answer checks nothing and is not wrong to -
        // so count the pass rather than dress a tautology up as an assertion (the hostile sweep
        // in RobustnessTest ends the same way).
        $this->addToAssertionCount(1);
    }

    /**
     * The `get_*`/`is_*`/`has_*` methods the sweep above leaves out because they take arguments,
     * wherever every argument is one this test can supply without inventing a meaning: null where
     * null is allowed, false, an enum's first case, or an instance {@see GtkInstances} builds. GIR
     * is wrong about nullability often enough that gen/gir/config.php keeps NULLABLE_RETURNS by
     * hand, and a getter with an argument was a promise nothing checked.
     *
     * @param class-string $class
     */
    #[DataProvider('instantiableClasses')]
    public function testGettersWithSuppliableArgumentsReturnWhatTheyDeclare(string $class): void
    {
        $reflection = new ReflectionClass($class);
        $object = $this->construct($reflection);
        if ($object === null) {
            self::markTestSkipped("$class has no instance this test can build");
        }
        foreach (self::UNGUARDED[$class] ?? [] as $critical) {
            $this->expectsGtkCritical($critical);
        }
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                !$this->isSafeGetter($method, $class) || $method->getNumberOfParameters() === 0
                || preg_match('/^(get|is|has)_/', $method->getName()) !== 1
            ) {
                continue;
            }
            $arguments = $this->suppliableArguments($method);
            if ($arguments !== null) {
                $this->assertAnswersAsDeclared($object, $method, $arguments);
            }
        }
        $this->addToAssertionCount(1);   // as above: the findings are the assertions in the loop
    }

    /** @param list<mixed> $arguments */
    private function assertAnswersAsDeclared(object $object, ReflectionMethod $method, array $arguments): void
    {
        $declared = $method->getReturnType();
        if (!$declared instanceof ReflectionNamedType || $declared->getName() === 'void') {
            return;
        }
        try {
            $value = $method->invokeArgs($object, $arguments);
        } catch (\Throwable) {
            return;   // refusing to answer is fine; answering with the wrong type is not
        }
        $class = $method->getDeclaringClass()->getName();
        // Reachability check for GtkInstances::UNREACHABLE: that list says which classes no
        // test can produce an instance of, and a getter handing one out is the proof that a
        // reason has gone stale (a later wave binding GtkWidget::get_settings() would make
        // GtkStyleProviderObject reachable, say). The claims are prose; this is the check.
        if (is_object($value)) {
            self::assertArrayNotHasKey(
                $value::class,
                GtkInstances::UNREACHABLE,
                sprintf('%s::%s() hands out a class GtkInstances calls unreachable', $class, $method->getName()),
            );
        }
        self::assertTrue(
            $this->satisfies($value, $declared),
            sprintf(
                '%s::%s() declares %s%s but returned %s',
                $class,
                $method->getName(),
                $declared->allowsNull() && $declared->getName() !== 'mixed' ? '?' : '',
                $declared->getName(),
                get_debug_type($value),
            ),
        );
    }

    /**
     * The required arguments of $method, where each is one that means nothing in particular:
     * null where allowed, false, an enum's first case, an instance {@see GtkInstances} builds.
     * Null when one is not (a number or a string would be an index or a name the object lacks).
     *
     * @return list<mixed>|null
     */
    private function suppliableArguments(ReflectionMethod $method): ?array
    {
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isOptional()) {
                break;
            }
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType) {
                return null;
            }
            if ($type->allowsNull()) {
                $arguments[] = null;
                continue;
            }
            $name = $type->getName();
            $argument = match (true) {
                $name === 'bool' => false,
                enum_exists($name) => (new ReflectionEnum($name)->getCases()[0] ?? null)?->getValue(),
                class_exists($name) => GtkInstances::make($name),
                default => null,
            };
            if ($argument === null) {
                return null;
            }
            $arguments[] = $argument;
        }
        return $arguments;
    }

    /**
     * Every `@property` the stub declares reads as the type it declares - the same promise a
     * getter makes, and as unverified by the engine: the tag is what PHPStan believes.
     *
     * @param class-string $class
     */
    #[DataProviderExternal(RobustnessTest::class, 'properties')]
    public function testPropertiesReadWhatTheyDeclare(string $class, string $name, string $type, string $access): void
    {
        $object = $this->construct(new ReflectionClass($class));
        if ($object === null) {
            self::markTestSkipped("$class has no instance this test can build");
        }
        if ($access === 'write') {   // declared write-only: a read is the Error, not a value
            self::assertFalse(isset($object->$name));
            $this->expectException(\Error::class);
            $this->expectExceptionMessage('write-only');
            self::assertNull($object->$name);   // never reached: the read throws
        }
        try {
            $value = $object->$name;
        } catch (\Throwable) {
            $this->addToAssertionCount(1);   // refusing to answer is fine; the wrong type is not
            return;
        }
        $nullable = str_starts_with($type, '?');
        $declared = ltrim($type, '?');
        // a list<X> (a boxed record's array field): every element an X
        $element = preg_match('/^list<(\w+)>$/', $declared, $m) === 1 ? 'Gtk4\\' . $m[1] : null;
        $ok = match (true) {
            $value === null => $nullable || $declared === 'mixed',
            $declared === 'mixed' => true,
            $declared === get_debug_type($value) => true,
            $declared === 'float' && is_int($value) => true,
            $element !== null => is_array($value) && array_is_list($value)
                && array_all($value, fn($item) => $item instanceof $element),
            default => (class_exists('Gtk4\\' . $declared) || interface_exists('Gtk4\\' . $declared))
                && $value instanceof ('Gtk4\\' . $declared),
        };
        self::assertTrue(
            $ok,
            sprintf('%s::$%s declares %s but reads as %s', $class, $name, $type, get_debug_type($value)),
        );
    }

    /**
     * A method that promises an interface must return something implementing it. wrap() answers
     * with the nearest registered class, or with the interface's generated `*Object` fallback, so
     * an interface no registered class implements is a promise no value can keep - which is why
     * the concrete class has to be in gen/allowlist.txt. Checked per declaring method.
     */
    public function testEveryInterfaceReturnTypeIsSatisfiable(): void
    {
        $classes = new ReflectionExtension('gtk4')->getClasses();
        $implemented = [];
        foreach ($classes as $class) {
            if (!$class->isInterface()) {
                $implemented += array_fill_keys($class->getInterfaceNames(), true);
            }
        }
        $declaring = [];
        $unsatisfiable = [];
        foreach ($classes as $class) {
            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if (!$type instanceof ReflectionNamedType || !interface_exists($type->getName())) {
                    continue;
                }
                $declaring[] = $where = "{$class->getName()}::{$method->getName()}(): {$type->getName()}";
                if (!isset($implemented[$type->getName()])) {
                    $unsatisfiable[] = $where;
                }
            }
        }
        self::assertNotSame([], $declaring, 'no method declares an interface return type');
        self::assertSame([], $unsatisfiable, 'interface return types no registered class implements');
    }

    private function satisfies(mixed $value, ReflectionNamedType $declared): bool
    {
        $name = $declared->getName();
        if ($value === null) {
            return $declared->allowsNull();
        }
        if ($name === 'mixed') {
            return true;
        }
        $actual = get_debug_type($value);
        if ($name === $actual) {
            return true;
        }
        if ($name === 'float' && $actual === 'int') {   // widening, as everywhere in PHP
            return true;
        }
        return (class_exists($name) || interface_exists($name)) && $value instanceof $name;
    }

    /**
     * The getter target. {@see GtkInstances} is asked first - it is the same table the hostile
     * sweep uses, so the two agree on which classes have a live instance - and only what it
     * does not name falls back to inventing scalar constructor arguments here.
     *
     * @param ReflectionClass<object> $class
     */
    private function construct(ReflectionClass $class): ?object
    {
        $name = $class->getName();
        if ($name === \Gtk4\GtkWindow::class) {
            return $this->window();
        }
        $named = GtkInstances::make($name);
        if ($named !== null) {
            return $named;
        }
        $constructor = $class->getConstructor();
        if ($constructor === null || $constructor->isPrivate()) {
            return null;
        }
        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isOptional()) {
                break;
            }
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->allowsNull()) {
                $arguments[] = null;
                continue;
            }
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
            $arguments[] = match (true) {
                $typeName === 'string' => 'x',
                $typeName === 'int' => 0,
                $typeName === 'float' => 0.0,
                $typeName === 'bool' => false,
                $typeName === 'array' => [],
                $typeName === 'callable' => static fn() => null,
                // A GTK enum parameter (GtkOrientation, GtkSizeGroupMode, ...) is inventable:
                // any case will do for calling arg-less getters afterwards, and this covers
                // every class whose only obstacle was one, without a per-class list.
                enum_exists($typeName) => (new ReflectionEnum($typeName)->getCases()[0] ?? null)?->getValue(),
                default => null,
            };
            if (end($arguments) === null && !($type?->allowsNull() ?? false)) {
                return null;   // an object argument we cannot invent
            }
        }
        try {
            return $class->newInstanceArgs($arguments);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param class-string $class */
    private function isSafeGetter(ReflectionMethod $method, string $class): bool
    {
        if ($method->getDeclaringClass()->getName() !== $class) {
            return false;   // inherited: checked on the class that declares it
        }
        if ($method->isConstructor() || $method->isStatic()) {
            return false;
        }
        // vfunc_*() refuse a direct call, and the loop drivers would block the suite.
        return !str_starts_with($method->getName(), 'vfunc_')
            && !in_array($method->getName(), ['run', 'main', 'main_context_iteration', 'popup'], true);
    }
}
