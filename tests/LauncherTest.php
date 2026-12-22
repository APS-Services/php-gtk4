<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * bin/php-gtk4 (and ci.sh through it) hands PHP a scan dir without php-gtk3 and gtk4. Its patterns let
 * `extension=gtk3.so ; legacy` and `extension=/usr/lib/php/gtk3.so` through, dropped a whole ini that
 * loaded gtk3 next to another extension, ignored a php.ini that loads gtk3 itself, and its `exec` skipped
 * the trap that removed the temporary scan dir, so every run left one behind. A bash script stands in
 * for PHP; launchRealPhp() runs this PHP, whose probe may try to load a test ini's gtk3 on its own.
 */
final class LauncherTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    private string $dir = '';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('bin/php-gtk4 is a bash script; bin/php-gtk4.cmd is the Windows one');
        }
        // in the checkout's gitignored .ci/: the double must be executable, the system temp dir may be noexec
        $this->dir = dirname(__DIR__) . '/.ci/launcher-' . bin2hex(random_bytes(4));
        foreach (['conf.d', 'etc', 'tmp'] as $sub) {
            mkdir("$this->dir/$sub", 0o777, true);
        }
        $inis = [
            'a.ini' => "extension=gtk3.so\n",
            'b.ini' => "extension=gtk4.so\n",
            'c.ini' => "extension=gtk3.so ; legacy\n",
            'd.ini' => "extension=/usr/lib/php/gtk3.so\n",
            'e.ini' => "extension=mbstring\nextension=/opt/gtk3-tools/mbstring.so\n",
            'h.ini' => "Extension=gtk3.so\n",
            'f.ini' => "extension = \"/opt/php 8/php_gtk3.so\"\n",
            'g.ini' => "; mixed\nextension=gtk3\nextension=curl\nmemory_limit=1G\n",
            'z.ini' => "zend_extension=/usr/lib/php/gtk3.so\nZend_Extension=opcache\n",
        ];
        foreach ($inis as $name => $text) {
            file_put_contents("$this->dir/conf.d/$name", $text);
        }
        // the probe (it asks php_ini_loaded_file()) logs the options it got, puts noise on stdout and answers in
        // the file its last argument names with the scan dir and the php.ini PHP's search finds: etc/php.ini if
        // there is one. The run prints what it got.
        $double = <<<'SH'
            #!/usr/bin/env bash
            if [[ $* == *php_ini_loaded_file* ]]; then
                [[ -n ${PROBE_FAILS:-} ]] && { echo 'probe broke' >&2; exit 3; }
                [[ -n ${NO_ANSWER:-} ]] && exit 0
                echo "probe FOO=${FOO-} scan=${PHP_INI_SCAN_DIR-unset}" >> "$DIR/log"
                printf '%s\n' "${@:1:$#-7}" > "$DIR/probe-args"   # without -d x= -d y= -r code answer
                loaded=; [[ -f $DIR/etc/php.ini ]] && loaded=$DIR/etc/php.ini
                echo 'Warning: PHP Startup: noise on stdout'
                printf '%s\n' "$DIR/conf.d" "$loaded" ok > "${!#}"; exit 0
            fi
            # the probe that evaluates the inis' extension values: this PHP's parser
            if [[ $* == *php_gtk4_ext* ]]; then
                echo "values FOO=${FOO-}" >> "$DIR/log"
                [[ -n ${VALUES_FAIL:-} ]] && { echo 'values broke' >&2; exit 3; }
                [[ -n ${VALUES_NO_ANSWER:-} ]] && exit 0
                exec "$REAL_PHP" "$@"
            fi
            echo "run FOO=${FOO-}" >> "$DIR/log"
            # a builtin's redirection, no fork: the children PHP inherited from the launcher
            if [[ -n ${CHILDREN:-} ]]; then
                read -r kids < "/proc/$$/task/$$/children" || true; echo "children=[${kids-}]"
            fi
            printf 'arg %s\n' "$@"
            cat "$PHP_INI_SCAN_DIR"/*.ini
            [[ -n ${SIGNAL:-} ]] && kill -s "$SIGNAL" $$
            [[ -n ${SLEEP:-} ]] && sleep "$SLEEP"
            [[ -n ${DAEMON:-} ]] && { sleep "$DAEMON" > /dev/null 2>&1 & }
            exit "${EXIT_STATUS:-0}"
            SH;
        file_put_contents("$this->dir/php", $double);
        touch("$this->dir/gtk4.so");
        chmod("$this->dir/php", 0o755);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array{int, string} exit status and output of bin/php-gtk4 run with the double, $prefix before it */
    private function launch(string $env = '', string $prefix = '', string $args = 'script.php "two words"'): array
    {
        $cmd = sprintf(
            'env -u PHPRC -u PHP_GTK4_ENV -u LD_PRELOAD DIR=%1$s PHP=%1$s/php TMPDIR=%1$s/tmp GTK4_SO=%1$s/gtk4.so'
                . ' REAL_PHP=%6$s %2$s %4$s %3$s %5$s 2>&1',
            escapeshellarg($this->dir),
            $env,
            escapeshellarg(self::ROOT . '/bin/php-gtk4'),
            $prefix,
            $args,
            escapeshellarg(PHP_BINARY),
        );
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    /** @return array{int, string} exit status and output of bin/php-gtk4 with this PHP and ./gtk4.so, fed $stdin */
    private function launchRealPhp(string $env, string $args, string $stdin = ''): array
    {
        $so = self::ROOT . '/gtk4.so';
        if (!is_file($so)) {
            self::markTestSkipped('no ./gtk4.so in this checkout');
        }
        $cmd = sprintf(
            // without the suite's GTK4_SO and PHP_GTK4_ENV (the asan stage's): the launcher picks ./gtk4.so
            'printf %%s %s | env -u PHPRC -u LD_PRELOAD -u GTK4_SO -u PHP_GTK4_ENV PHP=%s TMPDIR=%s %s %s %s 2>&1',
            escapeshellarg($stdin),
            escapeshellarg(PHP_BINARY),
            escapeshellarg("$this->dir/tmp"),
            $env,
            escapeshellarg(self::ROOT . '/bin/php-gtk4'),
            $args,
        );
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    private function phpRan(): bool
    {
        return is_file("$this->dir/log") && str_contains((string) file_get_contents("$this->dir/log"), 'run FOO');
    }

    /** @return list<string> what the launches left in TMPDIR, once the cleanup had up to 5 s to run */
    private function leftovers(): array
    {
        // the cleanup runs on its own, after PHP: it is not waited for
        $until = microtime(true) + 5;
        while (($left = glob("$this->dir/tmp/*") ?: []) !== [] && microtime(true) < $until) {
            usleep(20_000);
        }
        return $left;
    }

    public function testGtkLinesAreFilteredAndEverythingElseStays(): void
    {
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString('gtk3.so', $out);
        self::assertDoesNotMatchRegularExpression('/^extension=gtk3$/m', $out);
        // exactly one gtk4.so in what PHP got, and that is the -dextension argument
        self::assertSame(1, substr_count($out, 'gtk4.so'), $out);
        self::assertStringContainsString("arg -dextension=$this->dir/gtk4.so", $out);
        $kept = [
            'extension=mbstring', 'extension=/opt/gtk3-tools/mbstring.so', 'extension=curl', 'memory_limit=1G',
            'Zend_Extension=opcache',
            'arg script.php', 'arg two words',
        ];
        foreach ($kept as $line) {
            self::assertStringContainsString($line, $out);
        }
    }

    public function testNoRunLeavesItsScanDirBehind(): void
    {
        // the shell reports a death by SIGTERM as 128 + 15: PHP's status passes through unchanged
        $runs = [['EXIT_STATUS=0', 0], ['EXIT_STATUS=1', 1], ['EXIT_STATUS=0', 0], ['SIGNAL=TERM', 143]];
        foreach ($runs as [$env, $want]) {
            [$code, $out] = $this->launch($env);
            self::assertSame($want, $code, $out);
        }
        // timeout signals its whole process group, the cleanup included, as a terminal's Ctrl-C does
        [$code, $out] = $this->launch('SLEEP=10', 'timeout 1');
        self::assertSame(124, $code, $out);
        self::assertSame([], $this->leftovers());
    }

    /**
     * The cleanup waits for every holder of its pipe, a daemon PHP started too; it held the caller's
     * stdout meanwhile, so `$(bin/php-gtk4 app.php)` hung until the daemon ended.
     */
    public function testADaemonOfPhpDoesNotHoldTheCallersOutput(): void
    {
        $start = microtime(true);
        [$code, $out] = $this->launch('DAEMON=3');
        self::assertSame(0, $code, $out);
        self::assertLessThan(2.5, microtime(true) - $start, 'the launch waited for the daemon');
    }

    /**
     * The cleanup ran as the launcher's child, and after the exec as PHP's: an application that waits for
     * all its children (pcntl_wait()) waited forever for it, and it for PHP to end.
     */
    public function testPhpInheritsNoChildFromTheLauncher(): void
    {
        if (!is_file('/proc/self/task/' . getmypid() . '/children')) {
            self::markTestSkipped('no /proc/<pid>/task/<tid>/children here');
        }
        [$code, $out] = $this->launch('CHILDREN=1');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('children=[]', $out);
        self::assertSame([], $this->leftovers());
    }

    /**
     * PHP_GTK4_ENV is PHP's environment, the probe's too: it asked PHP without it, so a PHPRC there chose
     * another php.ini than the one checked, and its PHP_INI_SCAN_DIR replaced the filtered scan dir.
     */
    public function testPhpGtk4EnvIsTheEnvironmentOfEveryPhp(): void
    {
        $env = sprintf("PHP_GTK4_ENV='FOO=bar\nPHP_INI_SCAN_DIR=%s/conf.d'", $this->dir);
        [$code, $out] = $this->launch($env);
        self::assertSame(0, $code, $out);
        // the first probe without a scan dir, which may load gtk3 and gtk4 together; the values probe and the run
        // get FOO too
        self::assertSame("probe FOO=bar scan=\nvalues FOO=bar\nrun FOO=bar\n", file_get_contents("$this->dir/log"));
        self::assertStringNotContainsString('gtk3.so', $out);

        file_put_contents("$this->dir/etc/gtk.ini", "extension=gtk3.so\n");
        $gtk = escapeshellarg("$this->dir/etc/gtk.ini");
        $loaded = '-r ' . escapeshellarg('var_export(php_ini_loaded_file());');
        [$code, $out] = $this->launchRealPhp("PHPRC=/dev/null PHP_GTK4_ENV=PHPRC=$gtk", $loaded);
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('gtk.ini loads php-gtk3 or gtk4', $out);
        self::assertSame([0, "'/dev/null'"], $this->launchRealPhp("PHPRC=$gtk PHP_GTK4_ENV=PHPRC=/dev/null", $loaded));
    }

    /**
     * PHP evaluates an extension's value before it loads it: `${VAR}` from its environment (PHP_GTK4_ENV's too),
     * pieces joined (`"/opt/"gtk3.so`). The regex filter read the text: it dropped a plain extension=gtk3.so but
     * kept these, so gtk3 loaded; the released launcher skipped a whole ini with a GTK line instead.
     */
    public function testAnExtensionIsFilteredByTheValuePhpLoads(): void
    {
        $lines = "extension=\${PHP_GTK_MODULE}\nextension=\"/opt/\"gtk3.so\nextension=gtk4.so\n";
        file_put_contents("$this->dir/conf.d/m.ini", "memory_limit=5M\n{$lines}extension=\${PHP_OTHER}\n");
        // PHP's CLI ignores a [PATH=] section's settings and extensions, and after it the settings of every
        // section, but not their extensions
        file_put_contents("$this->dir/conf.d/n.ini", "[PATH=/srv]\nprecision=3\n[x]\nextension=gtk3.so\n");
        foreach (['PHP_GTK_MODULE=gtk3.so', 'PHP_GTK4_ENV=PHP_GTK_MODULE=gtk3.so'] as $env) {
            [$code, $out] = $this->launch("PHP_OTHER=mbstring $env");
            self::assertSame(0, $code, $out);
            self::assertStringNotContainsString('PHP_GTK_MODULE', $out, $env);
            self::assertStringNotContainsString('/opt/"', $out, $env);
            self::assertStringNotContainsString("[x]\nextension", $out, $env);
            // PHP gets the sections as they are
            self::assertStringContainsString("[PATH=/srv]\nprecision=3\n[x]", $out, $env);
            self::assertStringContainsString("memory_limit=5M\nextension=\${PHP_OTHER}", $out, $env);
        }

        file_put_contents("$this->dir/etc/php.ini", $lines);
        [$code, $out] = $this->launch('PHP_GTK_MODULE=gtk3.so');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("1:extension=\${PHP_GTK_MODULE}\n2:extension=\"/opt/\"gtk3.so\n3:", $out);
        self::assertStringContainsString("$this->dir/etc/php.ini loads php-gtk3 or gtk4", $out);
    }

    /**
     * A quoted value may span lines. The probe's copy emptied a line starting with `[` inside one as a section
     * header, took the closing quote with it, and PHP read no extension after that syntax error.
     */
    public function testAQuotedValueOverLinesIsReadAsPhpReadsIt(): void
    {
        $ini = "error_prepend_string=\"<b>\n[note]</b>\"\nextension=gtk3.so\n"
            . "extension=\"/opt/x\n/gtk3.so\"\nmemory_limit=7M\n";
        file_put_contents("$this->dir/conf.d/p.ini", $ini);
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        // the whole value of the second goes, and with it no line that follows
        self::assertStringContainsString("error_prepend_string=\"<b>\n[note]</b>\"\nmemory_limit=7M", $out);

        file_put_contents("$this->dir/etc/php.ini", $ini);
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("\n3:extension=gtk3.so\n4:extension=\"/opt/x\n5:/gtk3.so\"\nphp-gtk4: ", $out);
    }

    /**
     * PHP reads a key behind a section header on the same line, `[x] extension=gtk3.so`, which the probe's
     * copy does not rename: the probe then loads that GTK module itself, and the launch stops.
     */
    public function testAGtkModuleTheProbeLoadsStopsTheLaunch(): void
    {
        $so = realpath(self::ROOT . '/gtk4.so');
        if ($so === false) {
            self::markTestSkipped('no ./gtk4.so in this checkout');
        }
        file_put_contents("$this->dir/conf.d/q.ini", "[x] extension=$so\n");
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('php-gtk4: an ini loads gtk4 from a line it cannot filter', $out);
        self::assertFalse($this->phpRan(), 'PHP was started');
    }

    /**
     * The probes write their answer with file_put_contents(): an open_basedir or a disable_functions in an ini
     * refused it, and the launcher refused to run what had run before.
     */
    public function testAnIniThatLocksPhpInStillRuns(): void
    {
        $lock = "open_basedir=/nonexistent\ndisable_functions=file_put_contents\n";
        file_put_contents("$this->dir/conf.d/o.ini", $lock);
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('open_basedir=/nonexistent', $out);

        $ini = escapeshellarg("$this->dir/conf.d/o.ini");
        self::assertSame([0, '/nonexistent'], $this->launchRealPhp('', "-c $ini -r 'echo ini_get(\"open_basedir\");'"));
    }

    /** readlink -f fails on a path in a directory that does not exist: the launcher ended silently with 1. */
    public function testAMissingGtk4SoIsLeftToPhpToReport(): void
    {
        [$code, $out] = $this->launch('GTK4_SO=/no/such/dir/gtk4.so');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('arg -dextension=/no/such/dir/gtk4.so', $out);
    }

    public function testAPhpIniThatLoadsGtkStopsTheLaunch(): void
    {
        file_put_contents("$this->dir/etc/php.ini", "memory_limit=1G\nextension=gtk3.so ; system-wide\n");
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("$this->dir/etc/php.ini loads php-gtk3 or gtk4", $out);
        self::assertStringContainsString('2:extension=gtk3.so', $out);
        self::assertFalse($this->phpRan(), 'PHP was started');
        self::assertSame([], $this->leftovers());
    }

    /** PHP skips a UTF-8 byte order mark before the first line; the filter read it as part of the line. */
    public function testAByteOrderMarkDoesNotHideTheFirstLine(): void
    {
        file_put_contents("$this->dir/conf.d/j.ini", "\u{FEFF}extension=gtk3.so\nmemory_limit=2G\n");
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString('gtk3.so', $out);
        self::assertStringContainsString('memory_limit=2G', $out);

        file_put_contents("$this->dir/etc/php.ini", "\u{FEFF}extension=gtk3.so\n");
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("$this->dir/etc/php.ini loads php-gtk3 or gtk4", $out);
    }

    /** A quoted path may hold the other quote and `;`: the filter kept `extension="/home/O'Neil;x/gtk3.so"`. */
    public function testAQuotedPathMayHoldTheOtherQuoteAndASemicolon(): void
    {
        $lines = "extension=\"/home/O'Neil;x/gtk3.so\"\nextension='/opt/a;\"b/gtk3.so' ; old\n";
        // a bare value ends at `;`: PHP loads /opt/a from the last line
        $kept = "extension=\"/opt/gtk3;'x/mbstring.so\"\nextension=/opt/a;b/gtk3.so\n";
        file_put_contents("$this->dir/conf.d/k.ini", "$lines$kept");
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString("O'Neil", $out);
        self::assertStringNotContainsString('a;"b', $out);
        self::assertStringContainsString(rtrim($kept), $out);

        file_put_contents("$this->dir/etc/php.ini", $lines);
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("1:extension=\"/home/O'Neil;x/gtk3.so\"", $out);
        self::assertStringContainsString("2:extension='/opt/a;\"b/gtk3.so' ; old", $out);
    }

    /**
     * Under a UTF-8 locale grep takes a byte that is not UTF-8 for a binary file: it printed "binary file
     * matches" instead of the line, and dropped `memory_limit=64M ; caf\xe9` from the copy of its ini.
     */
    public function testBytesThatAreNotUtf8AreFilteredLikeAnyOther(): void
    {
        file_put_contents("$this->dir/conf.d/i.ini", "memory_limit=64M ; caf\xe9\nextension=gtk3.so ; caf\xe9\n");
        [$code, $out] = $this->launch('LC_ALL=C.UTF-8');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString("memory_limit=64M ; caf\xe9", $out);
        self::assertStringNotContainsString('gtk3.so', $out);

        file_put_contents("$this->dir/etc/php.ini", "; caf\xe9\nextension=gtk3.so ; caf\xe9\n");
        [$code, $out] = $this->launch('LC_ALL=C.UTF-8');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("2:extension=gtk3.so ; caf\xe9", $out);
    }

    /** PHP ends an ini line at a lone CR too, grep only at LF: the filter kept `extension=gtk3.so` behind one. */
    public function testALoneCarriageReturnEndsALineAsForPhp(): void
    {
        $ini = "memory_limit=64M\rextension=gtk3.so\rmemory_limit=73M\r\nextension=gtk4.so\n";
        file_put_contents("$this->dir/conf.d/l.ini", $ini);
        [$code, $out] = $this->launch();
        self::assertSame(0, $code, $out);
        self::assertStringNotContainsString('extension=gtk3.so', $out);
        self::assertStringContainsString("memory_limit=64M\n", $out);
        self::assertStringContainsString('memory_limit=73M', $out);

        // CR CR is an empty line between two: the line number is PHP's
        file_put_contents("$this->dir/etc/php.ini", "memory_limit=64M\r\rextension=gtk3.so\n");
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("\n3:extension=gtk3.so\nphp-gtk4: $this->dir/etc/php.ini loads", $out);
        // a CR before LF ends no extra line: the line number stays the editor's
        file_put_contents("$this->dir/etc/php.ini", "memory_limit=64M\r\nextension=gtk3.so\r\n");
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('2:extension=gtk3.so', $out);
    }

    /**
     * Both callers run the filter left of `||`, where bash ignores `set -e`: a failed probe or an ini it
     * cannot read went unnoticed, and PHP started without that ini's settings.
     */
    public function testAFailedProbeOrAnUnreadableIniStopsTheLaunch(): void
    {
        [$code, $out] = $this->launch('PROBE_FAILS=1');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('probe broke', $out);
        self::assertFalse($this->phpRan(), 'PHP was started');
        // a probe that succeeds without an answer (a wrapper that exits 0 without running PHP) ran PHP without
        // any conf.d ini
        [$code, $out] = $this->launch('NO_ANSWER=1');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('cannot tell which php.ini', $out);
        self::assertFalse($this->phpRan(), 'PHP was started');
        // the same for the probe that evaluates the extension values: PHP would start with every GTK line
        foreach (['VALUES_FAIL=1' => 'values broke', 'VALUES_NO_ANSWER=1' => ''] as $env => $said) {
            [$code, $out] = $this->launch($env);
            self::assertSame(2, $code, $out);
            self::assertStringContainsString("$said\nphp-gtk4: '$this->dir/php -r' failed", $out);
            self::assertStringContainsString('cannot tell which extensions the inis load', $out);
            self::assertFalse($this->phpRan(), 'PHP was started');
        }

        chmod("$this->dir/conf.d/e.ini", 0);
        if (is_readable("$this->dir/conf.d/e.ini")) {
            self::markTestSkipped('root reads any file');
        }
        [$code, $out] = $this->launch();
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('e.ini', $out);
        self::assertFalse($this->phpRan(), 'PHP was started');
        self::assertSame([], $this->leftovers());
    }

    public function testTheBuiltExtensionLoadsAlone(): void
    {
        $code = 'echo implode(",", preg_grep("/gtk/", get_loaded_extensions()) ?: []);';
        self::assertSame([0, 'gtk4'], $this->launchRealPhp('', '-r ' . escapeshellarg($code)));
        self::assertSame([], $this->leftovers());
    }

    /**
     * The launcher checked PHPRC or the built-in directory, not the php.ini PHP loads: `-c` and `-n`
     * change that file (PHP still loads a `-c` file under `-n`), and a PHPRC that names nothing makes PHP
     * fall back to its built-in php.ini. It now asks PHP, with the same options.
     */
    public function testTheCheckedPhpIniIsTheOnePhpLoads(): void
    {
        file_put_contents("$this->dir/etc/gtk.ini", "extension=gtk3.so\n");
        $phprc = 'PHPRC=' . escapeshellarg("$this->dir/etc/gtk.ini");
        $loaded = '-r ' . escapeshellarg('var_export(php_ini_loaded_file());');
        self::assertSame([0, "'/dev/null'"], $this->launchRealPhp($phprc, "-c /dev/null $loaded"));
        self::assertSame([0, 'false'], $this->launchRealPhp($phprc, "-n $loaded"));
        [$code, $out] = $this->launchRealPhp($phprc, "-n -c$this->dir/etc/gtk.ini $loaded");
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('gtk.ini loads php-gtk3 or gtk4', $out);
    }

    /**
     * PHP reads a php.ini from a pipe (`-c <(...)`, `-c /dev/stdin`, a PHPRC) once: the probe read it, grep
     * failed on the `/proc/<pid>/fd/pipe:[...]` PHP named, and PHP would have started without it. PHP opens
     * only the last `-c`: a pipe given twice was read twice, and PHP got the empty second copy.
     */
    public function testAPipedPhpIniReachesTheProbeAndPhp(): void
    {
        $script = '-r ' . escapeshellarg('echo get_cfg_var("php_gtk4_test"), "|", php_ini_scanned_files() ?: "";');
        $runs = [
            ['', '-c /dev/stdin'], ['', '-c/dev/stdin'], ['', '-c=/dev/stdin'], ['', '-nc/dev/stdin'],
            ['', '--php-ini /dev/stdin'], ['', '--php-ini=/dev/stdin'], ['', '-c /dev/null -c /dev/stdin'],
            ['', '-c /dev/stdin -c /dev/stdin'], ['PHPRC=/dev/stdin', ''], ['PHP_GTK4_ENV=PHPRC=/dev/stdin', ''],
        ];
        foreach ($runs as [$env, $options]) {
            [$code, $out] = $this->launchRealPhp($env, "$options $script", "php_gtk4_test=73\n");
            self::assertSame(0, $code, "$env $options: $out");
            self::assertStringStartsWith('73|', $out, "$env $options");
            self::assertStringNotContainsString('php-ini', $out, 'the copy is not a scanned ini');
        }
        foreach ([['', '-c /dev/stdin'], ['PHPRC=/dev/stdin', '']] as [$env, $options]) {
            [$code, $out] = $this->launchRealPhp($env, "$options $script", "extension=gtk3.so\n");
            self::assertSame(2, $code, $out);
            self::assertStringContainsString("1:extension=gtk3.so\nphp-gtk4: the php.ini read from a pipe loads", $out);
        }
        self::assertSame([], $this->leftovers());
    }

    /** With -n or -c PHP ignores PHPRC: the launcher still copied a PHPRC pipe and took the application's stdin. */
    public function testAPhprcPipeThatPhpIgnoresStaysTheApplicationsStdin(): void
    {
        $script = '-r ' . escapeshellarg('echo stream_get_contents(STDIN);');
        foreach (['PHPRC=/dev/stdin', 'PHP_GTK4_ENV=PHPRC=/dev/stdin'] as $env) {
            foreach (['-n', '-c /dev/null'] as $options) {
                $run = $this->launchRealPhp($env, "$options $script", 'input');
                self::assertSame([0, 'input'], $run, "$env $options");
            }
        }
    }

    /**
     * The probe answered on fd 3: with `-c /dev/fd/3` PHP opened that answer pipe as its php.ini and waited
     * for an end of file it held back itself.
     */
    public function testAPhpIniOnADescriptorIsTheCallersFile(): void
    {
        $loaded = '-r ' . escapeshellarg('var_export(php_ini_loaded_file());') . ' 3</dev/null';
        // PHP names the file the descriptor stands for
        self::assertSame([0, "'/dev/null'"], $this->launchRealPhp('timeout 20', "-c /dev/fd/3 $loaded"));
    }

    /** PHP's ini options reach the probe as PHP's getopt reads them, up to the script; the script's own do not. */
    public function testPhpsOwnIniOptionsReachTheProbe(): void
    {
        $args = '-nd x=1 -r "-c no" --php-ini=/a -c/b -c=/c --php-ini /d --define -c --rf -c --no-php-ini=1'
            . ' s.php -c /s';
        [$code, $out] = $this->launch('', '', $args);
        self::assertSame(0, $code, $out);
        self::assertSame("-n\n-c\n/a\n-c\n/b\n-c\n/c\n-c\n/d\n-n\n", file_get_contents("$this->dir/probe-args"));
        [$code, $out] = $this->launch('', '', '-r code -- -c /s');
        self::assertSame(0, $code, $out);
        self::assertSame("\n", file_get_contents("$this->dir/probe-args"), 'no options (printf prints one empty line)');

        // PHPRC names nothing: PHP takes its built-in php.ini, which the launcher must check too
        file_put_contents("$this->dir/etc/php.ini", "extension=gtk3.so\n");
        [$code, $out] = $this->launch('PHPRC=/nonexistent');
        self::assertSame(2, $code, $out);
        self::assertStringContainsString("$this->dir/etc/php.ini loads php-gtk3 or gtk4", $out);
    }
}
