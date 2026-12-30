<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * C calls a PHP function only through call_php() (src/core/error.h), which catches an engine fatal before its
 * longjmp skips the GLib frames above: the hand-written runtime, the overrides, and the vfunc thunks the generator
 * writes. A call of the engine's own that bypasses it brings back what issue 190 was: a fatal callback, handler or
 * vfunc that left the main loop running (ShutdownTest::testAFatalInsidePhpThatGlibCalled).
 */
final class CallPhpTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /** The engine's ways to call a PHP function. */
    private const string CALLS = '/\b(zend_call_function|zend_call_known_[a-z_]+|zend_call_method[a-z_]*|'
        . 'call_user_function|zend_fcall_info_call)\s*\(/';

    public function testEveryCallFromCIntoPhpGoesThroughCallPhp(): void
    {
        $bypasses = [];
        $files = 0;
        foreach (self::sources() as $path) {
            $files++;
            foreach (file($path) ?: [] as $no => $line) {
                $code = preg_replace('~^\s*//.*|\s//.*$~', '', $line) ?? $line;
                if (preg_match(self::CALLS, $code) === 1 && !str_contains($code, 'call_php(')) {
                    $bypasses[] = substr($path, strlen(self::ROOT) + 1) . ':' . ($no + 1) . ': ' . trim($line);
                }
            }
        }
        self::assertGreaterThan(50, $files, 'no sources found');
        self::assertSame([], $bypasses, "a call into PHP outside call_php():\n" . implode("\n", $bypasses));
    }

    /** @return iterable<string> the C++ under src/ and gen/overrides/, and the generator's emitters */
    private static function sources(): iterable
    {
        foreach (['src', 'gen/overrides'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $dir));
            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && preg_match('/\.(cpp|h)$/', $file->getFilename()) === 1) {
                    yield $file->getPathname();
                }
            }
        }
        yield from glob(self::ROOT . '/gen/gir/emit-*.php') ?: [];
    }
}
