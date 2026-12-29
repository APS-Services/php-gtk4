<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A gate that cannot run on a machine must not pass there in CI. ci.sh's `gen` stage reported
 * "skipped" and passed wherever GTK or clang-format differed from the reference toolchain, so a
 * runner image with a newer clang turned the only pull-request run of the generator gate off;
 * clang-tidy left the WebKit namespaces out without their headers; the warning gate grepped an
 * English "warning:" out of whatever language gcc spoke; and the generator wrote unformatted C++
 * when it found no clang-format. Locally a skip stays a visible skip.
 */
final class CiGatesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('ci.sh is a bash script; the Linux legs cover it');
        }
    }

    /** @return array{int, string} exit code and combined output of ./ci.sh with $env prepended */
    private function ciSh(string $env, string $args): array
    {
        // GTK4_GEN_STRICT would run the gen stage instead of skipping it
        $cmd = sprintf('cd %s && env -u GTK4_GEN_STRICT %s ./ci.sh %s 2>&1', escapeshellarg(self::ROOT), $env, $args);
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testTheGenStageFailsInCiOnAnotherClangFormat(): void
    {
        // what a runner image with a newer clang would have picked; it formats nothing, should the
        // stage ever run with it
        $found = preg_match('/^GEN_REF_CLANG=(\d+)$/m', (string) file_get_contents(self::ROOT . '/ci.sh'), $m);
        self::assertSame(1, $found, 'ci.sh names no reference clang-format');
        $newer = (int) $m[1] + 1;
        // in the checkout's own (gitignored) .ci/, not the system temp dir, which may be mounted noexec
        $dir = self::ROOT . '/.ci';
        is_dir($dir) || mkdir($dir, 0o777, true);
        $fake = tempnam($dir, 'fake-clang-format-');
        self::assertIsString($fake);
        $script = "#!/bin/sh\n[ \"\$1\" = --version ] || exit 1\necho 'Ubuntu clang-format version $newer.1.8'\n";
        file_put_contents($fake, $script);
        chmod($fake, 0o755);
        try {
            [$code, $out] = $this->ciSh('CI=true CLANG_FORMAT=' . escapeshellarg($fake), '--only=gen');
        } finally {
            unlink($fake);
        }
        self::assertSame(1, $code, $out);
        self::assertStringContainsString("clang-format $newer here", $out);
        self::assertStringContainsString('CI must not skip this check', $out);
    }

    public function testTheGenStageStaysAVisibleSkipLocallyEvenWithoutAClangFormat(): void
    {
        // `false --version` fails and prints nothing: the probe used to end ci.sh without a word
        [$code, $out] = $this->ciSh('-u CI CLANG_FORMAT=false', '--only=gen');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('skipped: GTK', $out);
    }

    public function testClangTidyFailsInCiWithoutTheWebKitHeaders(): void
    {
        // an empty pkg-config search path: no webkitgtk-6.0 (the check comes before configure); the
        // tools are `false`, so a check that slipped behind the lint fails at once instead of linting
        $env = 'CI=true PKG_CONFIG_LIBDIR=/nonexistent PKG_CONFIG_PATH= CLANG_TIDY=false CLANG_FORMAT=false';
        [$code, $out] = $this->ciSh($env, '--only=cpp-lint');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('src/WebKit', $out);
        self::assertStringContainsString('CI must not skip this check', $out);
    }

    /**
     * Structural: the gate greps gcc's "warning:", which only the C locale guarantees, and a build
     * on a localized machine is not something the suite can stage.
     */
    public function testTheBuildWhoseLogIsGreppedRunsInTheCLocale(): void
    {
        $ci = (string) file_get_contents(self::ROOT . '/ci.sh');
        self::assertMatchesRegularExpression('/^\s*LC_ALL=C make -j"\$JOBS" > \.ci\/make\.log/m', $ci);
        self::assertStringContainsString("warning:' .ci/make.log", $ci, 'the gate this pins is gone');
    }

    public function testTheGeneratorRefusesToWriteUnformattedCpp(): void
    {
        // env -i unsets CLANG_FORMAT; the empty PATH leaves the lookup's shell (ls over /usr/bin, then
        // command -v) without a hit. A lookup that globs /usr/bin from PHP needs this test reworked.
        $empty = sys_get_temp_dir() . '/gtk4-no-clang-format-' . bin2hex(random_bytes(4));
        mkdir($empty);
        $code = 'require ' . var_export(self::ROOT . '/gen/gir/writer.php', true) . ';'
            . ' echo \PhpGtk4\Gen\Writer::clangFormatted("int  x;\n", "x.cpp");';
        exec(sprintf(
            'env -i PATH=%s %s -n -r %s 2>&1',
            escapeshellarg($empty),
            escapeshellarg(PHP_BINARY),
            escapeshellarg($code),
        ), $out, $status);
        rmdir($empty);
        $out = implode("\n", $out);
        self::assertNotSame(0, $status, "unformatted output came back: $out");
        self::assertStringContainsString('no clang-format found', $out);
    }

    /**
     * A config.h older than config.m4 comes from an earlier configure: the cpp-lint stage configures
     * again instead of linting against it. It reused any config.h, so once config.m4 started defining
     * PHP_GTK4_VERSION a checkout configured before linted against a header without it and clang-tidy
     * stopped ./ci.sh at an undeclared identifier. A current one is kept (configure is not free).
     */
    public function testTheLintStageReconfiguresAConfigHOlderThanConfigM4(): void
    {
        $ci = (string) file_get_contents(self::ROOT . '/ci.sh');
        $found = preg_match('/^ensure_config_h\(\) \{\n.*?^\}\n/ms', $ci, $m);
        self::assertSame(1, $found, 'ci.sh has no ensure_config_h()');
        // the function alone, in a directory of its own with a configure that only leaves a mark
        $dir = self::ROOT . '/.ci/ensure-config-h-' . bin2hex(random_bytes(4));
        $run = static function () use ($dir, $m): bool {
            file_put_contents("$dir/.ci/configure.args", 'the build\'s');
            $script = 'step() { :; }; fail() { echo "fail: $*"; exit 1; }; PHPIZE=true; PHP_CONFIG=php-config'
                . "\n{$m[0]}ensure_config_h";
            exec(sprintf('cd %s && bash -c %s 2>&1', escapeshellarg($dir), escapeshellarg($script)), $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
            $configured = is_file("$dir/configured");
            $configured && unlink("$dir/configured");
            return $configured;
        };
        try {
            mkdir("$dir/.ci", 0o777, true);
            file_put_contents("$dir/configure", "#!/bin/sh\ntouch configured\n");
            chmod("$dir/configure", 0o755);
            touch("$dir/config.m4", time());
            touch("$dir/config.h", time() - 60);
            self::assertTrue($run(), 'a config.h older than config.m4 was linted against');
            // that configure's Makefile is not the build's: the next build must not go incremental
            self::assertFileDoesNotExist("$dir/.ci/configure.args");
            touch("$dir/config.h", time() + 60);
            self::assertFalse($run(), 'a current config.h was configured again');
            self::assertFileExists("$dir/.ci/configure.args");
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * gtk_free_ini_dir() runs inside `$(...)`, where bash drops `set -e`: a failed mktemp left it an empty
     * directory name, it filtered the conf.d inis into `/` and (as root) php-qa ran with no scan dir at all.
     */
    public function testPhpQaStopsWithoutATemporaryDirectory(): void
    {
        $env = 'TMPDIR=/nonexistent/php-gtk4 PHP=' . escapeshellarg(PHP_BINARY);
        [$code, $out] = $this->ciSh($env, '--only=php-qa --skip=style,stan');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('FAILED: no temporary directory for the GTK-free ini scan dir', $out);
        self::assertStringNotContainsString('Permission denied', $out, 'it filtered into /');
    }

    /**
     * PHP reads a PHPRC pipe once: the GTK check of php-qa copied it into a `$(...)` that kept the copy to
     * itself, and the QA tools read the drained pipe instead (precision=9 came back as 14).
     */
    public function testAPhprcPipeReachesTheQaTools(): void
    {
        // in the checkout's gitignored .ci/: the double must be executable, the system temp dir may be noexec
        $php = self::ROOT . '/.ci/qa-php-' . bin2hex(random_bytes(4));
        // this PHP, which answers for php-cs-fixer with the precision it was given
        $double = <<<'SH'
            #!/usr/bin/env bash
            [[ $* == *vendor/bin/php-cs-fixer* ]] && set -- -r 'echo "precision=", ini_get("precision");'
            exec "$REAL_PHP" "$@"
            SH;
        file_put_contents($php, $double);
        chmod($php, 0o755);
        try {
            $env = sprintf('PHP=%s REAL_PHP=%s PHPRC=/dev/stdin', escapeshellarg($php), escapeshellarg(PHP_BINARY));
            // ciSh() runs `env ... sh -c ... ./ci.sh <args>`: the pipe becomes ci.sh's stdin
            $feed = "sh -c 'printf precision=9 | \"\$0\" \"\$@\"'";
            [$code, $out] = $this->ciSh("$env $feed", '--only=php-qa --skip=stan');
        } finally {
            unlink($php);
        }
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('precision=9', $out);
    }

    /**
     * The leaks stage's verdict (bin/leak-report): a direct leak through src/ fails it, one of GTK's
     * own named in the known list does not, and naming the GTK function alone must not hide the
     * binding's result that passes the same function (the page setup's variant and the paper size's
     * inside it). A stack that never reaches src/, and an indirect leak, are not this module's.
     */
    public function testTheLeakReportFailsOnALeakThroughSrcOnly(): void
    {
        $root = (string) realpath(self::ROOT);
        $leak = static function (string $kind, string ...$frames): string {
            $stack = "$kind leak of 64 byte(s) in 1 object(s) allocated from:";
            foreach (array_values($frames) as $i => $frame) {
                $stack .= "\n    #$i 0x1 in $frame";
            }
            return $stack;
        };
        $glib = 'g_variant_builder_end (libglib-2.0.so.0+0x1)';
        $pageSetup = 'gtk_page_setup_to_gvariant (libgtk-4.so.1+0x1)';
        $paperSize = 'gtk_paper_size_to_gvariant (libgtk-4.so.1+0x1)';
        $ours = "zim_Gtk4_GtkPageSetup_to_gvariant(_zend_execute_data*) $root/src/Gtk/GtkPageSetup.cpp:539";
        $result = $leak('Direct', 'malloc', $glib, $pageSetup, $ours);
        $inside = $leak('Direct', 'malloc', $paperSize, $pageSetup, $ours);
        $foreign = $leak('Direct', 'malloc', 'xmlHashCreate (libxml2.so.2+0x1)');
        $indirect = $leak('Indirect', 'malloc', 'g_malloc (libglib-2.0.so.0+0x1)', $ours);
        $unnamed = $leak('Direct', 'malloc', '(/somewhere/gtk4-asan.so+0x1)');
        $verdict = static function (string ...$leaks) use ($root): array {
            $out = [];
            // in the checkout's own (gitignored) .ci/, as the stage's reports are
            $report = "$root/.ci/leak-report-" . bin2hex(random_bytes(4));
            is_dir(dirname($report)) || mkdir(dirname($report), 0o777, true);
            $head = "==1==ERROR: LeakSanitizer: detected memory leaks\n\n";
            file_put_contents($report, $head . implode("\n\n", $leaks) . "\n\nSUMMARY: x\n");
            $cmd = sprintf(
                '%s/bin/leak-report %s %s %s 2>&1',
                escapeshellarg($root),
                escapeshellarg($report),
                escapeshellarg($root),
                escapeshellarg("$root/tests/leaks-known.txt"),
            );
            try {
                exec($cmd, $out, $code);
            } finally {
                unlink($report);
            }
            return [$code, implode("\n", $out)];
        };

        self::assertSame([0, ''], $verdict($inside, $foreign, $indirect));
        self::assertSame(3, $verdict($foreign, $indirect)[0], 'no stack reaches src/: nothing was checked');
        [$code, $out] = $verdict($inside, $result, $foreign);
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('g_variant_builder_end', $out);
        self::assertStringNotContainsString('gtk_paper_size_to_gvariant', $out);
        self::assertStringNotContainsString('xmlHashCreate', $out);
        self::assertSame(1, $verdict($unnamed)[0]);

        // `^frame`: JavaScriptCore's own allocation in the loop is known, a method's inside a handler is not
        $jsc = 'JSC::JSGlobalObject::init(JSC::VM&) (libjavascriptcoregtk-6.0.so.1+0x1)';
        $loop = "zim_Gtk4_GLib_main_context_iteration(_zend_execute_data*) $root/src/GLib/GLib.cpp:202";
        $method = "zim_Gtk4_JSCValue_to_json(_zend_execute_data*) $root/src/JavaScriptCore/JSCValue.cpp:1";
        self::assertSame(0, $verdict($leak('Direct', 'malloc', $jsc, 'g_main_context_iteration', $loop))[0]);
        [$code, $out] = $verdict($leak('Direct', 'malloc', $jsc, $method, 'g_main_context_iteration', $loop));
        self::assertSame(1, $code, $out);
    }
}
