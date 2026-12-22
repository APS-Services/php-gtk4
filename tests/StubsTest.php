<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionExtension;
use ReflectionMethod;

/**
 * The API is declared once in src/gtk4.stub.php; gen_stub.php derives the
 * arginfo the extension registers and gen/ide-stub.php derives stubs/gtk4.php.
 * These tests guard that chain: the IDE stub is current, and it agrees with
 * what the loaded extension actually registers.
 */
final class StubsTest extends TestCase
{
    private const STUB = __DIR__ . '/../stubs/gtk4.php';

    private static function source(): string
    {
        $src = file_get_contents(self::STUB);
        self::assertIsString($src);
        return $src;
    }

    /** @return array{classes: array<string, list<string>>, constants: list<string>} */
    private static function fromExtension(): array
    {
        $ext = new ReflectionExtension('gtk4');
        $classes = [];
        foreach ($ext->getClasses() as $class) {
            $own = array_filter(
                $class->getMethods(),
                fn(ReflectionMethod $m) => $m->getDeclaringClass()->getName() === $class->getName()
                    && !in_array($m->getName(), ['cases', 'from', 'tryFrom'], true),  // enum built-ins
            );
            $methods = array_map(fn(ReflectionMethod $m) => $m->getName(), $own);
            sort($methods);
            $classes[$class->getName()] = $methods;
        }
        ksort($classes);
        $constants = array_keys($ext->getConstants());
        sort($constants);
        return ['classes' => $classes, 'constants' => $constants];
    }

    /** @return array{classes: array<string, list<string>>, constants: list<string>} */
    private static function fromStub(): array
    {
        $src = self::source();
        preg_match('/^namespace\s+([\w\\\\]+);/m', $src, $m);
        $ns = isset($m[1]) ? $m[1] . '\\' : '';

        $classes = [];
        $classPattern = '/^(?:(?:final|abstract)\s+)?(?:class|enum|interface)\s+(\w+)[^{]*\{(.*?)^\}/ms';
        preg_match_all($classPattern, $src, $found, PREG_SET_ORDER);
        foreach ($found as [, $name, $body]) {
            preg_match_all('/function\s+(\w+)\s*\(/', $body, $mm);
            // __get/__set/__isset in the IDE stub model the engine-level property handlers
            // (gen/ide-stub.php); the extension registers no such methods.
            $methods = array_values(array_diff($mm[1], ['__get', '__set', '__isset']));
            sort($methods);
            $classes[$ns . $name] = $methods;
        }
        ksort($classes);

        preg_match_all('/^const\s+(\w+)\s*=/m', $src, $mm);
        $constants = array_map(fn($c) => $ns . $c, $mm[1]);
        sort($constants);
        return ['classes' => $classes, 'constants' => $constants];
    }

    public function testStubDeclaresNamespace(): void
    {
        self::assertMatchesRegularExpression('/^namespace Gtk4;/m', self::source());
    }

    /**
     * phpize's Makefile regenerates a stale *_arginfo.h with the installed PHP's build/gen_stub.php,
     * whose output differs from the vendored one's under the same stub hash, so the `stubs` gate
     * passed a file it never wrote. Makefile.frag replaces that rule with the vendored generator.
     */
    public function testTheBuildRegeneratesArginfoWithTheVendoredGenerator(): void
    {
        $root = __DIR__ . '/..';
        if (PHP_OS_FAMILY === 'Windows' || !is_file("$root/Makefile")) {
            self::markTestSkipped('no phpize Makefile in this checkout');
        }
        // not under the sanitizer runtime the asan stage preloads into this process: make is not
        // built for it, and ASan reported make's own strndup() reading its makefiles
        $cmd = sprintf(
            'env -u LD_PRELOAD make -C %s -n -W src/Gio/Gio.stub.php src/Gio/Gio_arginfo.h 2>&1',
            escapeshellarg($root),
        );
        exec($cmd, $out, $code);
        $plan = implode("\n", $out);
        self::assertSame(0, $code, $plan);
        self::assertStringContainsString('/gen/gen_stub.php', $plan);
        self::assertStringNotContainsString('/build/gen_stub.php', $plan);
    }

    /**
     * gen_stub.php skips a header whose embedded stub hash matches the stub, so `./ci.sh
     * --only=stubs` passed an arginfo header with one parameter type changed by hand. The stage now
     * forces regeneration; this runs it on a copy of the tree with exactly that mutation.
     */
    public function testTheStubsStageCatchesAHandEditedHeaderUnderAnUnchangedHash(): void
    {
        $root = dirname(__DIR__);
        if (PHP_OS_FAMILY === 'Windows' || !is_file("$root/vendor/autoload.php")) {
            self::markTestSkipped('ci.sh is a bash script and needs vendor/');
        }
        // in the checkout's gitignored .ci/, not the system temp dir, which may be mounted noexec
        $copy = "$root/.ci/stubs-stage-" . bin2hex(random_bytes(4));
        $stage = static function (string $args = '') use ($copy): array {
            $cmd = sprintf(
                'cd %s && env -u LD_PRELOAD PHP=%s ./ci.sh --only=stubs %s 2>&1',
                escapeshellarg($copy),
                escapeshellarg(PHP_BINARY),
                $args,
            );
            exec($cmd, $out, $code);
            return [$code, implode("\n", $out)];
        };
        $header = "$copy/src/GLib/GLib_arginfo.h";
        $mutate = static function () use ($header): void {
            $src = (string) file_get_contents($header);
            self::assertStringContainsString('0, year, IS_LONG', $src);
            file_put_contents($header, preg_replace('/0, year, IS_LONG/', '0, year, IS_STRING', $src, 1));
        };
        mkdir($copy, 0o777, true);
        try {
            // src/ also holds the build's objects; the stage reads only sources
            exec(sprintf(
                'cd %s && find ci.sh bin/php-gtk4 gen stubs src -type f \\( ! -path "src/*" -o -name "*.php" -o -name "*.h"'
                    . ' -o -name "*.cpp" -o -name "*.inc" \\) -print0 | tar --null -T - -cf - | tar -xf - -C %s 2>&1',
                escapeshellarg($root),
                escapeshellarg($copy),
            ), $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
            symlink("$root/vendor", "$copy/vendor");
            $clean = (string) file_get_contents($header);
            touch($header, 1_000_000_000);
            [$code, $out] = $stage();
            self::assertSame(0, $code, "a clean tree must pass:\n$out");
            // -f rewrites every header: one that came out the same keeps its time, or the next make
            // recompiles the whole module
            clearstatcache();
            self::assertSame(1_000_000_000, filemtime($header), 'an unchanged header got a new mtime');

            $mutate();
            [$code, $out] = $stage();
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('src/GLib/GLib_arginfo.h', $out);

            $mutate();
            [$code, $out] = $stage('--fix');
            self::assertSame(0, $code, $out);
            self::assertSame($clean, file_get_contents($header), '--fix must restore the header');

            // a missing header fails too, named; md5sum's exit for a missing fixed name ended ci.sh silently
            unlink("$copy/src/gtk4_arginfo.h");
            [$code, $out] = $stage();
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('src/gtk4_arginfo.h', $out);
            // and a namespace stub's, as a new stub's header that was never committed is
            unlink($header);
            [$code, $out] = $stage();
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('src/GLib/GLib_arginfo.h', $out);

            // outputs the run cannot write: the generators only warned and exited 0. A read-only header kept
            // its hand edit and the stage said "up to date"; so did a missing stubs/, which neither listing had
            if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
                $mutate();
                chmod($header, 0o444);
                [$code, $out] = $stage();
                chmod($header, 0o644);
                self::assertSame(1, $code, $out);
                self::assertStringContainsString('cannot write src/GLib/GLib_arginfo.h', $out);
                [$code, $out] = $stage('--fix');
                self::assertSame(0, $code, $out);
            }
            exec('rm -rf ' . escapeshellarg("$copy/stubs"));
            [$code, $out] = $stage();
            self::assertSame(1, $code, $out);
            self::assertStringContainsString("cannot write $copy/stubs/gtk4.php", $out);
        } finally {
            exec('rm -rf ' . escapeshellarg($copy));
        }
    }

    public function testIdeStubIsGeneratedFromTheStubSource(): void
    {
        // stubs/gtk4.php is derived from src/gtk4.stub.php by gen/ide-stub.php.
        $out = [];
        $cmd = sprintf(
            '%s %s --check 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../gen/ide-stub.php'),
        );
        exec($cmd, $out, $rc);
        self::assertSame(0, $rc, implode("\n", $out));
    }

    public function testClassesMatch(): void
    {
        // The stub declares every build's classes; the ones of a feature this build lacks
        // (tests/Features.php) are not registered and are not expected to be.
        $declared = array_values(array_filter(array_keys(self::fromStub()['classes']), Features::available(...)));
        self::assertSame(array_keys(self::fromExtension()['classes']), $declared);
    }

    public function testMethodsMatchPerClass(): void
    {
        $stub = self::fromStub()['classes'];
        foreach (self::fromExtension()['classes'] as $class => $methods) {
            self::assertSame($methods, $stub[$class] ?? [], "declared methods of $class");
        }
    }

    public function testConstantsMatch(): void
    {
        self::assertSame(self::fromExtension()['constants'], self::fromStub()['constants']);
    }

    public function testStubNamesAreSnakeCase(): void
    {
        // docs/DESIGN.md: one spelling, snake_case, no camelCase - parameter names are API (named arguments).
        $src = self::source();
        preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)/', $src, $m, PREG_SET_ORDER);
        self::assertNotEmpty($m);
        $allowed = ['getDomain'];   // GError: aligned with Exception::getCode()/getMessage()
        foreach ($m as [, $name, $params]) {
            if (!in_array($name, $allowed, true)) {
                self::assertMatchesRegularExpression(
                    '/^(__)?[a-z][a-z0-9_]*$/',
                    $name,
                    "method $name() is not snake_case",
                );
            }
            preg_match_all('/\$(\w+)/', $params, $pm);
            foreach ($pm[1] as $p) {
                self::assertMatchesRegularExpression(
                    '/^[a-z][a-z0-9_]*$/',
                    $p,
                    "$name(): parameter \$$p is not snake_case",
                );
            }
        }
    }

    public function testStubMethodsHaveDummyBodies(): void
    {
        // IDE rule (CLAUDE.md): never `{}` - unset() params, placeholder return for non-void.
        $src = self::source();
        preg_match_all('/function\s+(\w+)\s*\(([^)]*)\)\s*(?::\s*([^\s{]+))?\s*\{([^}]*)\}/', $src, $m, PREG_SET_ORDER);
        self::assertNotEmpty($m);
        foreach ($m as [, $name, $params, $ret, $body]) {
            preg_match_all('/\$(\w+)/', $params, $pm);
            foreach ($pm[1] as $p) {
                self::assertStringContainsString("unset(\$$p)", $body, "$name(): parameter \$$p not unset()");
            }
            if ($ret !== '' && $ret !== 'void') {
                self::assertStringContainsString('return ', $body, "$name(): non-void without placeholder return");
            }
        }
    }
}
