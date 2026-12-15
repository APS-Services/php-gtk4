<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GdkDisplay;
use Gtk4\GError;
use Gtk4\Gtk;
use Gtk4\GtkButton;
use Gtk4\GtkCssProvider;
use Gtk4\GtkCssSection;
use Gtk4\GtkLabel;
use Gtk4\GtkStyleProvider;
use Gtk4\GtkStyleProviderPriority;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The CSS stack: GtkCssProvider (the stylesheet), GtkStyleProvider (what a display
 * accepts), Gtk::add/remove_provider_for_display() (attaching it), GtkCssSection +
 * the parsing-error signal (what went wrong), GdkDisplay (what it is attached to).
 *
 * Whether a rule actually paints is GTK's business and needs a frame; what is
 * testable from here is that the stylesheet round-trips, that attaching and
 * detaching work on a real display, and that a broken stylesheet reports itself.
 */
final class CssTest extends GtkTestCase
{
    private const CSS = '.phpgtk-test { color: rgb(255,0,0); font-size: 21px; }';

    private function display(): GdkDisplay
    {
        $display = GdkDisplay::get_default();
        self::assertInstanceOf(GdkDisplay::class, $display, 'the test suite runs with a display');
        return $display;
    }

    public function testProviderIsAStyleProvider(): void
    {
        $provider = new GtkCssProvider();
        self::assertInstanceOf(GtkStyleProvider::class, $provider);
    }

    public function testLoadFromStringRoundTripsThroughToString(): void
    {
        $provider = new GtkCssProvider();
        self::assertSame('', trim($provider->to_string()), 'a fresh provider is empty');

        $provider->load_from_string(self::CSS);
        $css = $provider->to_string();
        self::assertStringContainsString('.phpgtk-test', $css);
        self::assertStringContainsString('color: rgb(255,0,0)', $css);
        self::assertStringContainsString('font-size: 21px', $css);
    }

    public function testLoadFromStringReplacesWhatWasLoadedBefore(): void
    {
        $provider = new GtkCssProvider();
        $provider->load_from_string(self::CSS);
        $provider->load_from_string('.other { color: rgb(0,0,255); }');
        self::assertStringNotContainsString('.phpgtk-test', $provider->to_string());
        self::assertStringContainsString('.other', $provider->to_string());
    }

    public function testLoadFromBytesTakesTheSameCss(): void
    {
        $provider = new GtkCssProvider();
        $provider->load_from_bytes(self::CSS);
        self::assertStringContainsString('.phpgtk-test', $provider->to_string());
    }

    public function testLoadFromPathReadsAFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'phpgtk-css-');
        self::assertIsString($file);
        file_put_contents($file, self::CSS);
        try {
            $provider = new GtkCssProvider();
            $provider->load_from_path($file);
            self::assertStringContainsString('.phpgtk-test', $provider->to_string());
        } finally {
            unlink($file);
        }
    }

    /** A missing file is a parsing error like any other, not an exception. */
    public function testLoadFromPathOfAMissingFileReportsAParsingError(): void
    {
        $provider = new GtkCssProvider();
        $seen = 0;
        $provider->connect('parsing-error', function () use (&$seen): void {
            $seen++;
        });
        $provider->load_from_path(sys_get_temp_dir() . '/phpgtk-does-not-exist.css');
        self::assertGreaterThan(0, $seen);
        self::assertSame('', trim($provider->to_string()));
    }

    public function testLoadNamedLoadsAnInstalledTheme(): void
    {
        $provider = new GtkCssProvider();
        $provider->load_named('Adwaita', null);
        self::assertNotSame('', trim($provider->to_string()), 'Adwaita ships with GTK');
    }

    public function testParsingErrorHandsOverTheSectionAndTheError(): void
    {
        $provider = new GtkCssProvider();
        /** @var list<array{GtkCssSection, GError}> $reports */
        $reports = [];
        $provider->connect(
            'parsing-error',
            function (GtkCssProvider $self, GtkCssSection $section, GError $error) use (&$reports): void {
                $reports[] = [$section, $error];
            },
        );
        $provider->load_from_string(".ok { color: green; }\n.bad { color: nonsense-value; }");

        self::assertCount(1, $reports, 'one broken declaration, one report');
        [$section, $error] = $reports[0];
        self::assertInstanceOf(GtkCssSection::class, $section);
        self::assertInstanceOf(GError::class, $error);
        self::assertStringContainsString('nonsense-value', $error->getMessage());
        // Good rules survive a bad one: GTK's CSS parser is lenient by design.
        self::assertStringContainsString('.ok', $provider->to_string());
    }

    public function testCssSectionLocatesTheError(): void
    {
        $provider = new GtkCssProvider();
        $section = null;
        $provider->connect(
            'parsing-error',
            function (GtkCssProvider $self, GtkCssSection $s) use (&$section): void {
                $section ??= $s;
            },
        );
        $provider->load_from_string(".a { color: green; }\n.b { color: nonsense-value; }");

        self::assertInstanceOf(GtkCssSection::class, $section);
        // "<data>:2:13-27": file, 1-based start line:column, end column (end line if it differs).
        self::assertMatchesRegularExpression('/:2:\d+-(?:2:)?\d+$/', $section->to_string());

        $start = $section->get_start_location();
        $end = $section->get_end_location();
        self::assertSame(1, $start['lines'], 'GtkCssLocation counts lines from 0');
        self::assertSame(1, $end['lines']);
        self::assertGreaterThan($start['chars'], $end['chars']);
        self::assertGreaterThanOrEqual(0, $start['bytes']);
        self::assertGreaterThanOrEqual(0, $start['line_bytes']);
        self::assertGreaterThan(0, $start['line_chars']);
        // GTK 4.14 reports parse errors as flat sections - even inside an @import - so
        // get_parent() is null here. The accessor exists because the C API has it.
        self::assertNull($section->get_parent());
    }

    /** Sections come from the parser: a fundamental handle refuses `new` in its constructor slot. */
    public function testSectionsAreNotConstructibleFromPhp(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('created by the extension, not with new');
        self::fail('unreachable: ' . new GtkCssSection()::class);
    }

    /** Displays come from GDK: a generated class says so with a private constructor. */
    public function testDisplaysAreNotConstructibleFromPhp(): void
    {
        $ctor = new \ReflectionClass(GdkDisplay::class)->getConstructor();
        self::assertNotNull($ctor);
        self::assertTrue($ctor->isPrivate(), 'GdkDisplay instances come from GDK, never from new');
    }

    public function testAddAndRemoveProviderForDisplay(): void
    {
        $display = $this->display();
        $provider = new GtkCssProvider();
        $provider->load_from_string(self::CSS);

        // GTK has no "which providers are attached" query, so what is asserted is that
        // both calls accept a real display and provider and leave the process standing.
        Gtk::add_provider_for_display($display, $provider, GtkStyleProviderPriority::APPLICATION);
        Gtk::add_provider_for_display($display, $provider);   // default priority = APPLICATION
        Gtk::remove_provider_for_display($display, $provider);
        Gtk::remove_provider_for_display($display, $provider);  // removing twice is not an error

        $label = new GtkLabel('styled');
        $label->add_css_class('phpgtk-test');
        self::assertTrue($label->has_css_class('phpgtk-test'));
    }

    public function testAddProviderRejectsANegativePriority(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be greater than or equal to 0');
        Gtk::add_provider_for_display($this->display(), new GtkCssProvider(), -1);
    }

    public function testAddProviderRejectsSomethingThatIsNotAProvider(): void
    {
        $this->expectException(\TypeError::class);
        $add = self::opaque(Gtk::add_provider_for_display(...));
        $add($this->display(), new GtkButton());
    }

    public function testEveryPriorityConstantIsTheGtkValue(): void
    {
        self::assertSame(1, GtkStyleProviderPriority::FALLBACK);
        self::assertSame(200, GtkStyleProviderPriority::THEME);
        self::assertSame(400, GtkStyleProviderPriority::SETTINGS);
        self::assertSame(600, GtkStyleProviderPriority::APPLICATION);
        self::assertSame(800, GtkStyleProviderPriority::USER);
    }

    public function testWidgetsAndWindowsReportTheDisplayTheyAreOn(): void
    {
        $display = $this->display();
        $window = $this->window();
        self::assertSame($display, $window->get_display(), 'handles are identities');

        $label = new GtkLabel('on a display');
        $window->set_child($label);
        self::assertSame($display, $label->get_display());
    }

    public function testDisplayFacts(): void
    {
        $display = $this->display();
        self::assertNotSame('', $display->get_name());
        self::assertFalse($display->is_closed());
        self::assertGreaterThan(0, $display->get_monitors()->get_n_items());
        // The values depend on the compositor behind Xvfb, so only the calls are the point.
        $display->is_composited();
        $display->is_rgba();
        $display->supports_input_shapes();
        $display->supports_shadow_width();
        $display->flush();
        $display->sync();
        $display->beep();
    }

    /**
     * The one GError path on GdkDisplay: under Xvfb with GL disabled (tests/run.sh) it fails,
     * on a real GPU session it succeeds. Both are correct - what is asserted is that a
     * failure arrives as a Gtk4\GError and never as a false return.
     */
    public function testPrepareGlEitherSucceedsOrThrowsAGError(): void
    {
        $display = $this->display();
        try {
            self::assertTrue($display->prepare_gl());
        } catch (GError $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testOpeningAnUnknownDisplayReturnsNull(): void
    {
        self::assertNull(GdkDisplay::open('phpgtk-no-such-display:99'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function textGtkDidNotSurvive(): iterable
    {
        $deep = 'must not nest blocks more than 256 deep';
        $cut = 'must not end in an incomplete UTF-8 character';
        yield 'load_from_string(), nested' => ['load_from_string', $deep];
        yield 'load_from_bytes(), nested' => ['load_from_bytes', $deep];
        yield 'GskRenderNode::deserialize(), whose text is CSS syntax, nested' => ['deserialize', $deep];
        yield 'load_from_bytes(), cut off' => ['load_from_bytes-truncated', $cut];
        yield 'GskRenderNode::deserialize(), cut off' => ['deserialize-truncated', $cut];
    }

    /**
     * GTK's CSS parser recurses once per nested block, with no limit of its own: `calc(` 100 000
     * deep (a stylesheet) or 100 000 nested `opacity { child: ... }` (a render node file) ran it
     * off the C stack, a SIGSEGV. A multi-byte lead byte as the last byte made its tokenizer step
     * past the end of the buffer, after which it never found the end: the call never returned.
     * tests/scripts/css-parser.php runs each in a child process against a deadline, so a build
     * without the checks fails this test rather than ending or stalling the suite.
     */
    #[DataProvider('textGtkDidNotSurvive')]
    public function testTextGtkDidNotSurviveIsAValueError(string $entry, string $message): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // into a file, not a pipe: a read from a pipe blocks on Windows whatever it is told (ExitTest)
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-css');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, __DIR__ . '/scripts/css-parser.php', $entry],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 30.0;
        do {
            usleep(20_000);
            $status = proc_get_status($child);
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($child, 9);
        }
        proc_close($child);
        $out = (string) file_get_contents($log);
        unlink($log);

        self::assertFalse($status['running'], "the call never returned:\n$out");
        self::assertSame(0, $status['exitcode'], "exit code {$status['exitcode']}:\n$out");
        self::assertStringContainsString($message, $out);
    }

    /** A provider whose parsing errors go to a handler, which stops GTK's warning about them. */
    private function quietProvider(): GtkCssProvider
    {
        $provider = new GtkCssProvider();
        $errors = 0;
        $provider->connect('parsing-error', function () use (&$errors): void {
            $errors++;
        });
        return $provider;
    }

    public function testNestingUpToTheLimitIsAccepted(): void
    {
        $margin = fn(int $calcs): string => 'label { margin: ' . str_repeat('calc(', $calcs) . '1px'
            . str_repeat(')', $calcs) . '; }';
        $provider = $this->quietProvider();
        $provider->load_from_string($margin(255));  // the rule's `{` and 255 calc() in it: 256 levels
        self::assertStringContainsString('label', $provider->to_string());

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not nest blocks more than 256 deep');
        $provider->load_from_string($margin(256));
    }

    /** The theme GTK ships, as GTK serializes it, passes. */
    public function testAdwaitaIsAccepted(): void
    {
        $theme = new GtkCssProvider();
        $theme->load_named('Adwaita', null);
        $css = $theme->to_string();
        self::assertGreaterThan(10_000, strlen($css));

        $provider = $this->quietProvider();
        $provider->load_from_string($css);
        self::assertNotSame('', trim($provider->to_string()));
    }

    /**
     * Brackets GTK does not read as blocks are not counted: inside a string, a comment, an
     * unquoted url() or an escape, all of which may hold any number of them.
     *
     * @return iterable<string, array{string}>
     */
    public static function bracketsThatOpenNothing(): iterable
    {
        yield 'a string' => ['label { font-family: "' . str_repeat('(', 1000) . '"; }'];
        yield 'a comment' => ['/* ' . str_repeat('{', 1000) . ' */ label { color: red; }'];
        yield 'an unquoted url' => ['label { background-image: url(' . str_repeat('{', 1000) . '); }'];
        yield 'an escape' => ['label { font-family: ' . str_repeat('\\(', 1000) . '; }'];
    }

    #[DataProvider('bracketsThatOpenNothing')]
    public function testBracketsGtkDoesNotNestAreNotCounted(string $css): void
    {
        $provider = $this->quietProvider();
        $provider->load_from_string($css);
        self::assertStringContainsString('label', $provider->to_string());
    }

    /**
     * And the other way round: a closer GTK does not read as one does not hide a level - one in a
     * string (also one a line break ended, or an escaped line break continued), a comment or an
     * escape, one of the wrong kind, one in the strings after a quote a bad url() swallowed (a
     * scanner that took that quote for a string would read every string after it inside out), and
     * a `}` that GTK steps over as part of a multi-byte character.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function closersThatCloseNothing(): iterable
    {
        yield 'in a string' => [str_repeat('a { b: "}"; ', 300), false];
        yield 'in a comment' => [str_repeat('a { /* } */ ', 300), false];
        yield 'escaped' => [str_repeat('a { b: \\} ', 300), false];
        yield 'of the wrong kind' => [str_repeat('a { ) ] ', 300), false];
        yield 'after a bad url' => ['a { b: url(x") ' . str_repeat('c { d: "}" ', 300), false];
        yield 'after a bad url with an escaped name' => ['a { b: u\\72 l(x") ' . str_repeat('c { d: "}" ', 300), false];
        yield 'after a bad url with a line break in its name' => [
            "a { b: u\\\nrl(x\") " . str_repeat('c { d: "}" ', 300),
            false,
        ];
        yield 'in a string a line break ended' => [str_repeat("a { b: \"}\n", 300), false];
        yield 'in a string an escaped line break continued' => [str_repeat("a { b: \"\\\n}\" ", 300), false];
        yield 'inside a character' => [str_repeat("a { \xF0}}} ", 300), true];
    }

    /**
     * Every opener GTK nests counts: a bare one, a function (also one named by an escape), and
     * url( followed by a quote, which GTK reads as a function, not as an unquoted url.
     *
     * @return iterable<string, array{string}>
     */
    public static function openersThatCount(): iterable
    {
        yield '(' => ['a { b: ' . str_repeat('(', 300)];
        yield '[' => ['a { b: ' . str_repeat('[', 300)];
        yield '{' => [str_repeat('a { ', 300)];
        yield 'a function' => ['a { b: ' . str_repeat('-gtk-foo(', 300)];
        yield 'a function named by an escape' => ['a { b: ' . str_repeat('\\61(', 300)];
        yield 'url( and a quote' => ['a { b: ' . str_repeat('url("x" ', 300)];
        yield 'url( and a space and a quote' => ['a { b: ' . str_repeat("url( 'x' ", 300)];
    }

    #[DataProvider('openersThatCount')]
    public function testEveryOpenerGtkNestsCounts(string $css): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not nest blocks more than 256 deep');
        new GtkCssProvider()->load_from_string($css);
    }

    #[DataProvider('closersThatCloseNothing')]
    public function testClosersGtkDoesNotReadAsOnesHideNoLevel(string $css, bool $binary): void
    {
        $provider = new GtkCssProvider();
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not nest blocks more than 256 deep');
        if ($binary) {
            $provider->load_from_bytes($css);  // not UTF-8, which load_from_string() refuses
        } else {
            $provider->load_from_string($css);
        }
    }
}
