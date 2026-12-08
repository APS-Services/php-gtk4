<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GtkWindow;
use ReflectionClass;
use ReflectionExtension;

/**
 * Keeps {@see GtkInstances::UNREACHABLE} honest. The list is what the two generic sweeps print
 * instead of a bare "not instantiable", so a stale line turns a skip into a lie: it claims the
 * class cannot be built when the real reason is that nobody wrote the branch.
 *
 * The other half of the guard is dynamic and lives in {@see TypeDeclarationTest}, which fails if
 * any getter ever hands out one of these classes.
 */
final class GtkInstancesTest extends GtkTestCase
{
    /**
     * How many excuses the sweeps have: the classes {@see GtkInstances::UNREACHABLE} names, the
     * signal argument types {@see RobustnessTest::SIGNAL_VALUE_UNREACHABLE} names and the signals
     * {@see RobustnessTest::SIGNALS_NOT_EMITTED} names. Every skip of a sweep row comes from one of
     * them, so a gap cannot open without this number going up in the same diff, with its reason
     * next to it; a gap closed brings it down.
     */
    private const SKIP_BUDGET = 41;

    public function testTheSweepsSkipNoMoreThanTheirBudget(): void
    {
        $excuses = count(GtkInstances::UNREACHABLE) + count(RobustnessTest::SIGNAL_VALUE_UNREACHABLE)
            + array_sum(array_map(count(...), RobustnessTest::SIGNALS_NOT_EMITTED));
        self::assertSame(self::SKIP_BUDGET, $excuses, 'set SKIP_BUDGET to the new count: lower once a gap is '
            . 'closed, raised only for a class or type nothing can build');
    }

    /** Releases the owners {@see GtkInstances} pinned for the handles it handed out. */
    protected function tearDown(): void
    {
        GtkInstances::release();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function signalExcuses(): iterable
    {
        foreach (RobustnessTest::SIGNAL_VALUE_UNREACHABLE as $gtype => $reason) {
            yield $gtype => [$gtype, $reason];
        }
    }

    /**
     * An excuse outlives its gap silently: signalValueFor() reads the list before it asks the
     * factory, so a type that became buildable would stay skipped. Each entry names a type nothing
     * builds - not bound, or bound and still unreachable - and says why.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('signalExcuses')]
    public function testEverySignalExcuseIsStillNeeded(string $gtype, string $reason): void
    {
        self::assertNotSame('', trim($reason));
        $class = 'Gtk4\\' . $gtype;
        if (class_exists($class) || interface_exists($class)) {
            self::assertNull(GtkInstances::make($class), "$class is built now: drop its excuse");
        } else {
            $this->addToAssertionCount(1);   // not bound: nothing could build it
        }
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unreachableClasses(): iterable
    {
        foreach (GtkInstances::UNREACHABLE as $class => $reason) {
            if (!Features::available($class)) {
                continue;   // a class of a feature this build lacks (tests/Features.php)
            }
            yield $class => [$class, $reason];
        }
    }

    /**
     * A renamed or dropped class must not leave its excuse behind.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableClasses')]
    public function testEveryEntryNamesARegisteredClassWithAReason(string $class, string $reason): void
    {
        $registered = array_map(
            static fn(ReflectionClass $c): string => $c->getName(),
            new ReflectionExtension('gtk4')->getClasses(),
        );
        self::assertContains(
            $class,
            $registered,
            "$class is listed as unreachable but the extension no longer registers it",
        );
        self::assertNotSame('', trim($reason), "$class needs a reason, not an empty string");
    }

    /**
     * Writing a factory branch without deleting the line would leave both claims standing.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableClasses')]
    public function testNothingBuildsAnUnreachableClass(string $class, string $reason): void
    {
        self::assertNull(
            GtkInstances::make($class),
            "GtkInstances builds $class, so it is not unreachable: $reason",
        );
    }

    /**
     * The gap the dynamic half cannot see, and the one that actually bit.
     *
     * {@see TypeDeclarationTest} only catches a stale excuse when some *getter* hands the class
     * out, which needs the factory to build the object holding that getter. A class nothing
     * returns keeps its excuse forever - GskColorMatrixNode kept "needs a graphene matrix and
     * vec4 (not bound)" for waves after both were bound and its constructor was public.
     *
     * A public constructor is the giveaway: the generator emits one only when every parameter is
     * a type this binding speaks, so `new` works and the class is reachable by definition. If a
     * class here grows one, either write the factory branch and delete the line, or refuse the
     * constructor in gen/skip.txt with the reason.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableClasses')]
    public function testAnUnreachableClassHasNoPublicConstructor(string $class, string $reason): void
    {
        // null: no constructor at all. false: private, so `new` is refused. Either is honest.
        self::assertNotSame(
            true,
            new ReflectionClass($class)->getConstructor()?->isPublic(),
            "$class has a public constructor, so PHP can build one - the excuse \"$reason\" is"
            . ' stale. Add a GtkInstances branch and drop the line.',
        );
    }

    /**
     * The third state, and the one nothing used to count. A class the factory cannot build and
     * the list does not excuse is skipped by both sweeps with "no instance this test can build"
     * - silently, since a skip is not a failure - and PangoFontMap sat there for three waves:
     * no branch, no excuse, no sweep. Every registered class is either built here or named
     * in UNREACHABLE; a class the machine cannot build (ENVIRONMENTAL) is skipped with what it
     * lacks, so the report says so instead of the guard failing on a runner without it.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('registeredClasses')]
    public function testEveryClassIsBuiltOrExcused(string $class): void
    {
        if (isset(GtkInstances::UNREACHABLE[$class])) {
            self::assertNull(GtkInstances::make($class), "$class is excused, yet the factory builds one");
            return;
        }
        $instance = $class === GtkWindow::class ? $this->window() : GtkInstances::make($class);
        if ($instance === null && isset(GtkInstances::ENVIRONMENTAL[$class])) {
            $reason = GtkInstances::ENVIRONMENTAL[$class];
            if (!GtkInstances::provides($reason)) {
                self::markTestSkipped("$class: $reason");
            }
            self::fail(
                "this machine has what $class needs ($reason), yet the factory handed out none: the sweeps lose it "
                    . 'under a reason that is not true here' . (GtkInstances::captureProblems() === []
                    ? ''
                    : '; ' . implode('; ', GtkInstances::captureProblems())),
            );
        }
        self::assertInstanceOf(
            $class,
            $instance,
            "$class is neither built by GtkInstances nor excused in UNREACHABLE, so no sweep sees it"
                . (GtkInstances::captureProblems() === []
                    ? ''
                    : '; capturing WebKit objects went wrong: ' . implode('; ', GtkInstances::captureProblems())),
        );
    }

    /**
     * The capture of WebKit's page-time objects ran clean: a wait that ran out or an exception is
     * a capture that only half worked, even where every class still came back (a wait on a value
     * an arrow function had captured by value once ran its full 20 s three times over).
     */
    public function testReleaseClosesTheConnectionsItPinned(): void
    {
        $connection = GtkInstances::make(\Gtk4\GDBusConnection::class);
        if (!$connection instanceof \Gtk4\GDBusConnection) {
            self::markTestSkipped('no session bus (tests/run.sh starts one)');
        }
        $wasOpen = !$connection->is_closed();
        GtkInstances::release();
        // close_sync() returns when the stream is closed; GDBus's worker sets the flag just after
        $deadline = microtime(true) + 2;
        while (!$connection->is_closed() && microtime(true) < $deadline) {
            usleep(1000);
        }
        self::assertTrue($wasOpen, 'the factory hands out an open connection');
        self::assertTrue($connection->is_closed(), 'every sweep would leave a bus connection open behind it');
    }

    public function testReleaseAnswersAnInvocationNoSweepAnswered(): void
    {
        $invocation = GtkInstances::make(\Gtk4\GDBusMethodInvocation::class);
        if (!$invocation instanceof \Gtk4\GDBusMethodInvocation) {
            self::markTestSkipped('no session bus (tests/run.sh starts one)');
        }
        GtkInstances::release();
        $this->expectException(\LogicException::class);   // GLib's reference went with that answer
        $invocation->return_value([]);
    }

    public function testTheWebKitCaptureRanWithoutProblems(): void
    {
        Features::requires('webkit');
        self::assertInstanceOf(\Gtk4\WebKitScriptDialog::class, GtkInstances::make(\Gtk4\WebKitScriptDialog::class));
        self::assertSame([], GtkInstances::captureProblems());
    }

    /** @return iterable<string, array{class-string}> */
    public static function registeredClasses(): iterable
    {
        foreach (new ReflectionExtension('gtk4')->getClasses() as $rc) {
            if ($rc->isInterface() || $rc->isEnum()) {
                continue;
            }
            /** @var class-string $name */
            $name = $rc->getName();
            yield $name => [$name];
        }
    }

    /**
     * The sweeps leave the interface fallbacks out ({@see GtkInstances::isInterfaceFallback()}),
     * and this is what makes that lose nothing: every method a fallback declares is an alias of
     * an interface's one C implementation, and the factory builds a class whose method is the same
     * alias, so the sweeps already run that code through it. A fallback that does not qualify
     * stays a skip with its reason.
     *
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableClasses')]
    public function testAFallbackClassOnlyAliasesItsInterface(string $class, string $reason): void
    {
        if (!GtkInstances::isInterfaceFallback($class)) {
            $this->expectNotToPerformAssertions();
            return;
        }
        $aliases = GtkInstances::aliasesOf($class);
        $declared = array_filter(
            new ReflectionClass($class)->getMethods(),
            static fn(\ReflectionMethod $m): bool
                => $m->getDeclaringClass()->getName() === $class && !$m->isConstructor(),
        );
        self::assertCount(count($declared), $aliases, "$class: the stub and the class disagree on its methods");
        foreach ($aliases as $method => $alias) {
            self::assertTrue(
                in_array(strstr($alias, '::', true), class_implements($class), true),
                "$class::$method() aliases $alias, no interface it implements",
            );
            $implementor = GtkInstances::implementorOf($alias);
            self::assertNotNull($implementor, "no class the sweeps reach shares $alias");
            $built = GtkInstances::make($implementor);
            self::assertNotNull($built, "the sweeps build no $implementor, which shares $alias");
            GtkInstances::release();
        }
    }

    /**
     * GTask, GAsyncResult's only implementor, declares its own get_source_object()
     * (g_task_get_source_object()) instead of aliasing the interface's, so the C code of
     * GAsyncResultObject::get_source_object() runs through no class the sweeps build: a gap,
     * which keeps its skip.
     */
    public function testAFallbackWhoseCodeNoBuiltClassSharesKeepsItsSkip(): void
    {
        self::assertFalse(GtkInstances::isInterfaceFallback(\Gtk4\GAsyncResultObject::class));
        self::assertTrue(GtkInstances::isInterfaceFallback(\Gtk4\GtkEditableObject::class));
    }

    /**
     * aliasesOf() reads the stubs on its first call: that call must answer for the class it was
     * asked about too (a variable once shadowed the argument, so the first lookup came back empty
     * and the first fallback a run checked passed with nothing compared).
     */
    public function testTheFirstAliasLookupAnswersForItsClass(): void
    {
        new \ReflectionProperty(GtkInstances::class, 'aliases')->setValue(null, null);
        self::assertSame(
            'Gtk4\\GtkEditable::delete_text',
            GtkInstances::aliasesOf(\Gtk4\GtkEditableObject::class)['delete_text'] ?? null,
        );
    }

    /** The list is the exception, not the rule: the table has to carry its weight. */
    public function testTheListIsSmallerThanWhatTheFactoryCovers(): void
    {
        $built = 0;
        foreach (new ReflectionExtension('gtk4')->getClasses() as $class) {
            if ($class->isEnum() || $class->isInterface()) {
                continue;
            }
            $built += GtkInstances::make($class->getName()) === null ? 0 : 1;
            GtkInstances::release();
        }
        self::assertGreaterThan(count(GtkInstances::UNREACHABLE), $built);
    }
}
