<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GListModel;
use Gtk4\GtkBox;
use Gtk4\GtkOrientation;
use Gtk4\GtkRoot;
use Gtk4\GtkSortListModel;
use Gtk4\GtkWidget;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * RobustnessTest, TypeDeclarationTest and EveryClassTest call one method on a fresh object, and
 * every process-ending bug the 2026-12 audit found came from what that cannot see: a call
 * sequence, a relation between objects, recursion in one of GTK's parsers. Three more sweeps over
 * the same surface ({@see RobustnessTest::methods()}, objects from {@see GtkInstances}):
 *
 * - `relation`: every parameter and writable property whose type the receiver is gets the receiver
 *   itself (`#self`), and one an object holding the receiver fits gets that object (`#ancestor`: a
 *   box holding a widget, a sort model wrapping a list model);
 * - `sequence`: every argument-less void method twice in a row (`#twice`), and every argument-less
 *   void or finishing method once after each finishing method of its class (`#after-<finisher>`,
 *   {@see FINISHERS});
 * - `nesting`: every string parameter of a method that hands it to a parser ({@see PARSERS}) gets
 *   {@see DEPTH} levels of nesting (`#nesting`, {@see NESTINGS}).
 *
 * A case may throw or return; it must not end the process or hang. The cases run in a child
 * process (tests/scripts/sequence-sweep.php), many per child: when one ends it, the next child
 * resumes after it. What a pending fix covers is pinned in {@see PINNED}, one group per fix.
 */
final class SequenceSweepTest extends TestCase
{
    /**
     * The cases that still end the process, grouped under the URL of the change that fixes them:
     * `<class>::<method>#<case>` per line, after a `# <url>` comment line.
     */
    private const string PINNED = __DIR__ . '/sequence-crashes.txt';

    /** Methods that end what they were called on: what is called after them meets that state. */
    private const string FINISHERS = '/^(to_(node|paintable|path)|free_to_\w+|finish|close|end|destroy|unrealize'
        . '|unmap)$/';

    /** Methods whose string argument a parser reads. */
    private const string PARSERS = '/^(parse(_string)?|deserialize|from_string|load_from_(string|data|bytes)'
        . '|(new|add|add_objects)_from_string)$/';

    /**
     * Deep enough for a recursive descent parser to run out of the stack: 100,000 levels did on
     * Linux's 8 MiB, not under a 64 MiB one (php.exe on Windows), where 1,000,000 still does.
     */
    private const int DEPTH = 1_000_000;

    /**
     * What every parser gets, as `[head, open, core, close, tail]` with open and close repeated
     * {@see DEPTH} times. Bare brackets first; a parser that only recurses inside a construct of
     * its grammar (a CSS value, a render node's child) gets that construct too.
     *
     * @var list<array{string, string, string, string, string}>
     */
    private const array NESTINGS = [
        ['', '(', '', ')', ''],
        ['', '[', '', ']', ''],
        ['', '{', '', '}', ''],
        ['a{margin:', 'calc(', '1px', ')', '}'],
        ['', 'opacity { child: ', 'color {}', '}', ''],
    ];

    /**
     * A case that runs this long hangs. Generous: what the factory captures once per process (a page
     * WebKit loads, a drag from faked input) is built inside the first case of the child that needs it.
     */
    private const float HANG_SECONDS = 60.0;

    /** The same for a pinned case, which is expected to: misjudging a slow one only keeps its line. */
    private const float PINNED_HANG_SECONDS = 1.0;

    /**
     * What WebKit hands out only while a page runs ({@see GtkInstances::captured()}): a child that
     * needs one loads the page again, and in CI every such case hung for a minute that way
     * (https://github.com/APS-Services/php-gtk4/pull/31, the first two runs). Not swept until a
     * child can get them as cheaply as RobustnessTest's one process does.
     *
     * @var list<class-string>
     */
    private const array PAGE_CAPTURED = [
        \Gtk4\WebKitClipboardPermissionRequest::class, \Gtk4\WebKitColorChooserRequest::class,
        \Gtk4\WebKitDownload::class, \Gtk4\WebKitFileChooserRequest::class,
        \Gtk4\WebKitFormSubmissionRequest::class, \Gtk4\WebKitGeolocationPermissionRequest::class,
        \Gtk4\WebKitNavigationPolicyDecision::class, \Gtk4\WebKitNotification::class,
        \Gtk4\WebKitNotificationPermissionRequest::class, \Gtk4\WebKitOptionMenu::class,
        \Gtk4\WebKitPointerLockPermissionRequest::class, \Gtk4\WebKitPolicyDecision::class,
        \Gtk4\WebKitResponsePolicyDecision::class, \Gtk4\WebKitScriptDialog::class,
        \Gtk4\WebKitURISchemeRequest::class, \Gtk4\WebKitUserMediaPermissionRequest::class,
    ];

    /**
     * Argument-less methods the sequence sweep does not call, and why.
     *
     * @var array<string, string>
     */
    private const array NOT_CALLED = [
        \Gtk4\GMainLoop::class . '::run' => 'runs the loop until quit() - the point of the method',
        \Gtk4\GdkDisplay::class . '::close' => 'the sweep has the default display only: every later case would '
            . 'run without one, and GDK ends the process on the lost connection',
    ];

    /**
     * Only the first case of each group in {@see PINNED} runs, the rest are skipped: the widget
     * cycles alone are a hundred hangs, a minute each. When that first case survives, the fix
     * has landed and the whole group goes; one the fix missed fails as unlisted.
     */
    #[TestWith(['relation', '/#(self|ancestor)$/'], 'relation')]
    #[TestWith(['sequence', '/#(twice|after-\w+)$/'], 'sequence')]
    #[TestWith(['nesting', '/#nesting$/'], 'nesting')]
    public function testNoCaseEndsOrHangsTheProcess(string $sweep, string $keys): void
    {
        $groups = self::pinnedGroups($keys);
        $first = array_map(static fn(array $group): string => $group[0], $groups);
        $pinned = array_merge([], ...array_values($groups));

        [$ran, $ended] = self::runSweep($sweep, array_values(array_diff($pinned, $first)), $first);
        self::assertNotEmpty($ran, "the $sweep sweep ran no case");
        self::assertSame([], array_diff_key($ended, array_flip($pinned)), 'these cases ended or hung the process '
            . '(with the end of their output): guard them (gen/gir/config.php), or pin them in '
            . basename(self::PINNED) . ' under the change that does');
        // a pin the sweep has no case for would go unseen, and a first one would hide its whole group
        $cases = array_column(iterator_to_array(self::cases($sweep), false), 0);
        self::assertSame([], array_values(array_diff($pinned, $cases)), basename(self::PINNED)
            . ' pins these, but the sweep has no such case: a typo, or a method that is gone');
        $fixed = array_keys(array_diff($first, array_keys($ended)));
        self::assertSame([], $fixed, 'these changes have landed - the first case of their group in '
            . basename(self::PINNED) . ' no longer ends the process: drop the whole group');
    }

    /**
     * The groups of the pin file whose keys match $keys, as URL => keys. A line's second column,
     * `gtk>=<major>.<minor>`, drops it where the running GTK is older.
     *
     * @return array<string, non-empty-list<string>>
     */
    private static function pinnedGroups(string $keys): array
    {
        $groups = [];
        $url = null;
        foreach (file(self::PINNED, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('~^#\s*(https://\S+)~', $line, $m) === 1) {
                $url = $m[1];
            } elseif (!str_starts_with($line, '#')) {
                self::assertNotNull($url, "$line: a pinned case belongs under the URL of the change that fixes it");
                $columns = preg_split('/\s+/', trim($line)) ?: [];
                self::assertMatchesRegularExpression(
                    '/^Gtk4\\\\\w+::\$?\w+#(self|ancestor|twice|after-\w+|nesting)$/',
                    $columns[0],
                    basename(self::PINNED) . ': a key is <class>::<member>#<case>',
                );
                $condition = $columns[1] ?? null;
                $holds = $condition === null || RobustnessTest::conditionHolds($condition);
                if ($holds && preg_match($keys, $columns[0]) === 1) {
                    $groups[$url][] = $columns[0];
                }
            }
        }
        return $groups;
    }

    /**
     * Run the cases of $sweep but $skip in as many child processes as it takes.
     *
     * @param list<string> $skip
     * @param array<string, string> $pinned the cases expected to end the process
     * @return array{list<string>, array<string, string>} every case run, and what ended or hung the process
     */
    private static function runSweep(string $sweep, array $skip, array $pinned): array
    {
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        if (strpbrk($so, '/\\') !== false) {
            $so = realpath($so) ?: $so;   // the child runs in the scratch directory; a bare name is no path
        }
        $scratch = sys_get_temp_dir() . '/php-gtk4-sequence-' . getmypid();
        if (!is_dir($scratch) && !mkdir($scratch, 0o700) && !is_dir($scratch)) {
            self::fail("cannot create $scratch");
        }
        file_put_contents("$scratch/skip", implode("\n", $skip));
        $ran = [];
        $ended = [];
        $from = 0;
        try {
            while (true) {
                [$status, $lines, $output] = self::runChild($so, [$sweep, $scratch, (string) $from], $pinned);
                // only for the first child: a later one failing to start is a finding
                if ($status === 77 && $from === 0 && $lines === []) {
                    self::markTestSkipped('no display');
                }
                $open = null;
                foreach ($lines as $line) {
                    if ($line === 'DONE') {
                        self::assertSame(0, $status, "the $sweep child that ran from case $from on ended badly "
                            . "after its last case:\n$output");
                        return [$ran, $ended];
                    }
                    if (preg_match('/^BEGIN (\d+) (.+)$/', $line, $m) === 1) {
                        $open = $m;
                        $ran[] = $m[2];
                    } elseif ($line === 'END') {
                        $open = null;
                    }
                }
                if ($open === null) {
                    self::fail("the $sweep child ended outside a case, from case $from on (status "
                        . var_export($status, true) . "):\n$output");
                }
                // GTK's or ASan's last words, which the next child's output replaces
                $last = implode("\n", array_slice(explode("\n", trim($output)), -20));
                $ended[$open[2]] = ($status === null ? 'hang' : "exit $status") . ($last === '' ? '' : ":\n$last");
                $from = (int) $open[1] + 1;
            }
        } finally {
            array_map(unlink(...), glob("$scratch/*") ?: []);
            @rmdir($scratch);
        }
    }

    /**
     * One child: its status (the exit code, a signal as 128 + its number, null when it hung and was
     * killed), its log lines and its output.
     *
     * @param list<string> $arguments the script's
     * @param array<string, string> $pinned
     * @return array{?int, list<string>, string}
     */
    private static function runChild(string $so, array $arguments, array $pinned): array
    {
        [$log, $output] = ["$arguments[1]/log", "$arguments[1]/output"];
        file_put_contents($log, '');
        file_put_contents($output, '');
        // to files, not pipes: a read from a pipe blocks on Windows whatever the stream is told
        $child = proc_open(
            [
                PHP_BINARY, '-dextension=' . $so, '-dgtk4.diagnostics=warning',
                __DIR__ . '/scripts/sequence-sweep.php', ...$arguments,
            ],
            [1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],   // appending, neither overwrites
            $pipes,
            $arguments[1],
        );
        self::assertIsResource($child);
        $lines = [];
        $since = microtime(true);
        $budget = self::HANG_SECONDS;
        do {
            usleep(20_000);
            $status = proc_get_status($child);
            $now = file($log, FILE_IGNORE_NEW_LINES) ?: [];
            if ($now !== $lines) {
                $lines = $now;
                $since = microtime(true);
                $current = preg_match('/^BEGIN \d+ (.+)$/', (string) end($lines), $m) === 1 ? $m[1] : '';
                $budget = in_array($current, $pinned, true) ? self::PINNED_HANG_SECONDS : self::HANG_SECONDS;
            }
        } while ($status['running'] && microtime(true) - $since < $budget);
        if ($status['running']) {
            proc_terminate($child, 9);
            $code = null;
        } else {
            $code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        }
        proc_close($child);
        return [$code, file($log, FILE_IGNORE_NEW_LINES) ?: [], (string) file_get_contents($output)];
    }

    /**
     * Every case of a sweep, in a fixed order: the child resumes by position.
     *
     * @return \Generator<int, array{string, \Closure(): void}>
     */
    public static function cases(string $sweep): \Generator
    {
        foreach (RobustnessTest::methods() as [$class, $method]) {
            if (in_array($class, self::PAGE_CAPTURED, true)) {
                continue;
            }
            $rm = new ReflectionMethod($class, $method);
            $cases = match ($sweep) {
                'relation' => self::relationCases($rm),
                'sequence' => self::sequenceCases($rm),
                'nesting' => self::nestingCases($rm),
                default => throw new \ValueError("no sweep $sweep"),
            };
            foreach ($cases as $case) {
                yield $case;
            }
        }
        if ($sweep !== 'relation') {
            return;
        }
        foreach (RobustnessTest::properties() as [$class, $name, $type, $access]) {
            $type = 'Gtk4\\' . ltrim($type, '?');
            $typed = class_exists($type) || interface_exists($type);
            if ($access === 'read' || !$typed || in_array($class, self::PAGE_CAPTURED, true)) {
                continue;
            }
            $key = "$class::\$$name";
            if (is_a($class, $type, true)) {
                yield ["$key#self", static fn() => self::writeWith($class, $name, static fn(object $o): object => $o)];
            }
            if (self::hasContainer($class) && is_a(self::containerClass($class), $type, true)) {
                yield ["$key#ancestor", static fn() => self::writeWith($class, $name, self::containerOf(...))];
            }
        }
    }

    /** @return list<array{string, \Closure(): void}> */
    private static function relationCases(ReflectionMethod $rm): array
    {
        if ($rm->isStatic()) {
            return [];
        }
        $self = [];
        $ancestor = [];
        foreach ($rm->getParameters() as $i => $p) {
            $type = $p->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            if (is_a($rm->class, $type->getName(), true)) {
                $self[] = $i;
            }
            if (self::hasContainer($rm->class) && is_a(self::containerClass($rm->class), $type->getName(), true)) {
                $ancestor[] = $i;
            }
        }
        $key = "$rm->class::$rm->name";
        $cases = [];
        if ($self !== []) {
            $cases[] = ["$key#self", static fn() => self::callWith($rm, $self, static fn(?object $o): ?object => $o)];
        }
        if ($ancestor !== []) {
            $cases[] = ["$key#ancestor", static fn() => self::callWith($rm, $ancestor, self::containerOf(...))];
        }
        return $cases;
    }

    /**
     * Whether an instance of $class can sit inside another object: a widget in a container, a list
     * model under one that wraps it. A toplevel cannot - GTK puts one into a box anyway and aborts
     * as the box goes.
     */
    private static function hasContainer(string $class): bool
    {
        return is_a($class, GtkWidget::class, true) && !is_a($class, GtkRoot::class, true)
            || is_a($class, GListModel::class, true);
    }

    /** @return class-string what {@see containerOf()} makes for an instance of $class */
    private static function containerClass(string $class): string
    {
        return is_a($class, GtkWidget::class, true) ? GtkBox::class : GtkSortListModel::class;
    }

    /** An object holding $object: a widget's parent or a box it is put into, a model wrapping a model. */
    private static function containerOf(?object $object): object
    {
        if ($object instanceof GListModel) {
            return new GtkSortListModel($object, null);
        }
        if (!$object instanceof GtkWidget) {
            throw new \LogicException('hasContainer() said yes to ' . get_debug_type($object));
        }
        $parent = $object->get_parent();
        if ($parent === null) {
            $parent = new GtkBox(GtkOrientation::Vertical, 0);
            $parent->append($object);
        }
        return $parent;
    }

    /**
     * Write what $value makes of a fresh instance of $class into its property $name.
     *
     * @param class-string $class
     * @param callable(object): object $value
     */
    private static function writeWith(string $class, string $name, callable $value): void
    {
        $target = GtkInstances::make($class);
        if ($target === null) {
            return;
        }
        try {
            $target->$name = $value($target);
        } catch (\Throwable) {
            // refused, which is fine; ending the process is not
        }
    }

    /**
     * Call $rm on a fresh instance (none for a static method) once per position in $positions,
     * with what $value makes of the instance there and valid values in the other required positions.
     *
     * @param list<int> $positions
     * @param callable(?object): mixed $value
     */
    private static function callWith(ReflectionMethod $rm, array $positions, callable $value): void
    {
        $target = $rm->isStatic() ? null : GtkInstances::make($rm->class);
        if ($target === null && !$rm->isStatic()) {
            return;
        }
        foreach ($positions as $at) {
            $used = array_slice($rm->getParameters(), 0, max($rm->getNumberOfRequiredParameters(), $at + 1));
            try {
                $args = [];
                foreach ($used as $i => $p) {
                    $args[] = $i === $at ? $value($target) : RobustnessTest::validValueFor($p);
                }
                $rm->invokeArgs($target, $args);
            } catch (\Throwable) {
                // refused, which is fine; ending the process is not
            }
        }
    }

    /** @return list<array{string, \Closure(): void}> */
    private static function sequenceCases(ReflectionMethod $rm): array
    {
        $key = "$rm->class::$rm->name";
        if ($rm->isStatic() || $rm->getNumberOfRequiredParameters() > 0 || isset(self::NOT_CALLED[$key])) {
            return [];
        }
        $finishers = array_filter(
            new \ReflectionClass($rm->class)->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn(ReflectionMethod $f): bool => !$f->isStatic() && $f->getNumberOfRequiredParameters() === 0
                && preg_match(self::FINISHERS, $f->name) === 1 && !isset(self::NOT_CALLED["$f->class::$f->name"]),
        );
        $cases = [];
        if ((string) $rm->getReturnType() === 'void') {
            $cases[] = ["$key#twice", static fn() => self::callInSequence($rm, $rm, $rm)];
        }
        // after a finisher, everything that does something: an answer like lower()'s is no getter's
        if (preg_match('/^(get|is|has)_/', $rm->name) !== 1) {
            foreach ($finishers as $f) {
                $cases[] = ["$key#after-$f->name", static fn() => self::callInSequence($rm, $f, $rm)];
            }
        }
        return $cases;
    }

    /** Call each of $calls in turn on one fresh instance of $rm's class. */
    private static function callInSequence(ReflectionMethod $rm, ReflectionMethod ...$calls): void
    {
        $target = GtkInstances::make($rm->class);
        if ($target === null) {
            return;
        }
        foreach ($calls as $call) {
            try {
                $call->invoke($target);
            } catch (\Throwable) {
                // refused, which is fine; ending the process is not
            }
        }
    }

    /** @return list<array{string, \Closure(): void}> */
    private static function nestingCases(ReflectionMethod $rm): array
    {
        $strings = [];
        foreach ($rm->getParameters() as $i => $p) {
            $type = $p->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                $strings[] = $i;
            }
        }
        if ($strings === [] || preg_match(self::PARSERS, $rm->name) !== 1) {
            return [];
        }
        $run = static function () use ($rm, $strings): void {
            foreach (self::NESTINGS as [$head, $open, $core, $close, $tail]) {
                $nested = $head . str_repeat($open, self::DEPTH) . $core . str_repeat($close, self::DEPTH) . $tail;
                self::callWith($rm, $strings, static fn(): string => $nested);
            }
        };
        return [["$rm->class::$rm->name#nesting", $run]];
    }
}
