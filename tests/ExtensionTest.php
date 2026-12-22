<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\Gtk;
use ReflectionExtension;

final class ExtensionTest extends GtkTestCase
{
    public function testConstantsAreNamespaced(): void
    {
        self::assertSame(phpversion('gtk4'), \Gtk4\VERSION, 'stub constant and module version must agree');
        // ./VERSION reaches the binary at configure time (docs/RELEASING.md), so a module
        // built before the last bump reports the old one.
        $file = trim((string) file_get_contents(__DIR__ . '/../VERSION'));
        self::assertSame($file, \Gtk4\VERSION, './VERSION and the built module must agree (reconfigure)');
        $build = \Gtk4\BUILD_INFO;
        $features = \Gtk4\FEATURES;
        self::assertMatchesRegularExpression(
            '/^built \d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ, git [0-9a-f]{7,40}$/',
            $build,
            'a build must know its commit (BuildMetadataTest: .git-commit or the checkout\'s git)',
        );
        self::assertMatchesRegularExpression('/^webkit=(yes|no)$/', $features);
        self::assertFalse(defined('PHPGTK_VERSION'), 'no global (gtk3-style) constants');
    }

    /**
     * The format alone let an incremental build report the commit it was configured at, any number of
     * commits back: the commit must be this tree's, from .git-commit in an archive, else from its git.
     */
    public function testBuildInfoNamesThisTreesCommit(): void
    {
        self::assertSame(1, preg_match('/, git ([0-9a-f]+)$/', \Gtk4\BUILD_INFO, $m), \Gtk4\BUILD_INFO);
        $built = $m[1] ?? 'none';
        $root = dirname(__DIR__);
        $marker = trim((string) file_get_contents("$root/.git-commit"));
        if (preg_match('/^[0-9a-f]+$/', $marker) === 1) {
            self::assertSame($marker, $built, 'the archive\'s .git-commit');
            return;
        }
        $git = sprintf('git -C %s rev-parse', escapeshellarg($root));
        // cmd.exe cannot open /dev/null and then runs nothing: the test would always skip there
        exec("$git --show-toplevel 2>" . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $top, $rc);
        if ($rc !== 0 || realpath($top[0] ?? '') !== realpath($root)) {
            self::markTestSkipped('neither an archive nor a checkout of its own');
        }
        exec("$git HEAD", $head, $rc);
        self::assertSame(0, $rc, 'git rev-parse HEAD failed');
        self::assertStringStartsWith($built, $head[0] ?? '', 'built from another commit than HEAD: rebuild');
    }

    public function testIniDirectivesExposeBuildInfo(): void
    {
        self::assertSame(\Gtk4\BUILD_INFO, ini_get('gtk4.build_info'));
        self::assertSame(\Gtk4\FEATURES, ini_get('gtk4.features'));
    }

    /**
     * The version of the GTK *library in use*, which is not the one the extension was compiled
     * against: a distribution can ship either, and 4.22 enforces preconditions 4.14 did not.
     */
    public function testTheRuntimeGtkVersionIsReadable(): void
    {
        self::assertSame(4, Gtk::get_major_version(), 'php-gtk4 binds GTK 4');
        // config.m4 refuses anything below 4.14, so the running library cannot be older either.
        self::assertGreaterThanOrEqual(14, Gtk::get_minor_version());
        self::assertGreaterThanOrEqual(0, Gtk::get_micro_version());
    }

    /** gtk_check_version() answers null for "new enough", a sentence for anything else. */
    public function testCheckVersionAnswersNullOnlyForACompatibleGtk(): void
    {
        $minor = Gtk::get_minor_version();
        self::assertNull(Gtk::check_version(4, 14, 0), 'the supported floor is always satisfied');
        self::assertNull(Gtk::check_version(4, $minor, Gtk::get_micro_version()));
        self::assertIsString(Gtk::check_version(4, $minor + 1, 0), 'a later minor is not satisfied');
        self::assertIsString(Gtk::check_version(5, 0, 0), 'another major is never compatible');
    }

    /** The components cross as an unsigned int, so a negative one is refused, not wrapped. */
    public function testCheckVersionRefusesANegativeComponent(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #1 ($required_major)');
        Gtk::check_version(-1, 0, 0);
    }

    public function testEveryClassIsInTheGtk4Namespace(): void
    {
        foreach (new ReflectionExtension('gtk4')->getClasses() as $class) {
            self::assertStringStartsWith('Gtk4\\', $class->getName());
        }
    }

    public function testClassHierarchyMirrorsGType(): void
    {
        $w = $this->window();
        self::assertInstanceOf(\Gtk4\GObject::class, $w);
        self::assertSame(\Gtk4\GtkWidget::class, get_parent_class($w));
        self::assertSame(\Gtk4\GObject::class, get_parent_class(\Gtk4\GtkWidget::class));
    }

    /**
     * CLI only (docs/DESIGN.md). Under another SAPI - the built-in web server, which every PHP
     * binary has - the module stays inactive and says so, and the server still starts: a module
     * that fails MINIT ends the whole process.
     */
    public function testAnotherSapiLeavesTheModuleInactive(): void
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        $root = sys_get_temp_dir() . '/php-gtk4-sapi-' . getmypid();
        @mkdir($root);
        file_put_contents("$root/index.php", '<?php echo class_exists(Gtk4\Gtk::class) ? "active" : "inactive";');
        // A file, not a pipe: a read from a pipe blocks on Windows whatever the stream is told. The
        // warning is logged (to stderr): displayed, it would go to a client there is none of yet.
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-sapi');
        $server = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-dlog_errors=1', '-S', '127.0.0.1:0', '-t', $root],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($server);
        $context = stream_context_create(['http' => ['timeout' => 5.0]]);
        $bodies = [];
        $deadline = microtime(true) + 20.0;
        try {
            // php -S binds a free port itself and names it once it listens
            do {
                usleep(50_000);
                preg_match('~http://127\.0\.0\.1:(\d+)\) started~', (string) file_get_contents($log), $port);
            } while ($port === [] && proc_get_status($server)['running'] && microtime(true) < $deadline);
            // twice: the first request's RSHUTDOWN and the second's RINIT run on the inactive module too
            for ($i = 0; $port !== [] && $i < 2; $i++) {
                $bodies[] = @file_get_contents("http://127.0.0.1:$port[1]/", false, $context);
            }
        } finally {
            // SIGINT ends php -S through MSHUTDOWN, SIGTERM does not; Windows has no signals
            proc_terminate($server, PHP_OS_FAMILY === 'Windows' ? 15 : 2);
            $code = proc_close($server);
            $out = (string) file_get_contents($log);
            unlink($log);
            unlink("$root/index.php");
            rmdir($root);
        }

        self::assertSame(['inactive', 'inactive'], $bodies, "the server did not answer:\n$out");
        self::assertStringContainsString(
            'php-gtk4 runs only under the CLI (php script.php), not the cli-server SAPI',
            $out,
        );
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0, $code, "the server did not shut down cleanly:\n$out");
        }
    }
}
