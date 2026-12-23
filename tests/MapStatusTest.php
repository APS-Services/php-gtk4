<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * gen/map-status.php on a copy of docs/GTK3-MAP.md: a 🚫 row (a deprecated GTK 4 class excluded by
 * design, docs/DESIGN.md) keeps its mark through a run, is counted from the rows, starts with the
 * excluded class, names no class a stub declares and only classes GTK 4's GIR deprecates; a ⛔ row
 * names no class GTK 4 still has.
 */
final class MapStatusTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    private string $map = '';

    protected function setUp(): void
    {
        require_once self::ROOT . '/gen/gir/config.php';
        require_once self::ROOT . '/gen/gir/loader.php';
        if (\PhpGtk4\Gen\Gir::locate('Gtk-4.0') === null) {
            self::markTestSkipped('Gtk-4.0.gir not installed (gir1.2-gtk-4.0)');
        }
        $map = tempnam(sys_get_temp_dir(), 'map');
        self::assertIsString($map);
        $this->map = $map;
        copy(self::ROOT . '/docs/GTK3-MAP.md', $this->map);
    }

    protected function tearDown(): void
    {
        if ($this->map !== '') { // a skipped setUp made none
            unlink($this->map);
        }
    }

    public function testAnExcludedRowKeepsItsMarkAndTheCommittedMapIsStable(): void
    {
        [$status, $output] = $this->mapStatus();

        self::assertSame(0, $status);
        self::assertSame("$this->map up to date", $output);
        self::assertStringEqualsFile(self::ROOT . '/docs/GTK3-MAP.md', $this->read());
        self::assertStringContainsString('| `GtkDialog` (dep. 4.10) | 🚫 |', $this->read());
    }

    public function testTheGlanceCountsComeFromTheRows(): void
    {
        $excluded = preg_match_all('/^\| .+ \| 🚫 \|/m', $this->read());
        $toPort = preg_match_all('/^\| .+ \| ❌ \|/m', $this->read());
        $this->edit('| `GtkInfoBar` (dep. 4.10) | 🚫 |', '| `GtkInfoBar` (dep. 4.10) | ❌ |');

        [$status] = $this->mapStatus();

        self::assertSame(0, $status);
        $map = $this->read();
        self::assertStringContainsString('| `GtkInfoBar` (dep. 4.10) | ❌ |', $map, 'undeclared, so it stays ❌');
        self::assertStringContainsString('| ❌ to port (GTK 4 equivalent exists) | ' . ($toPort + 1) . ' |', $map);
        self::assertStringContainsString(
            '| 🚫 excluded by design (deprecated in GTK 4) | ' . ($excluded - 1) . ' |',
            $map,
        );
    }

    /** @return array<string, array{string, string, string}> row before, row after, message */
    public static function refusedRows(): array
    {
        return [
            'a declared class' => [
                '| `GtkWindow` | ✅ |',
                '| `GtkWindow` | 🚫 |',
                'GtkWindow is marked 🚫 excluded but declared',
            ],
            'a declared second class' => [
                '| `GtkInfoBar` (dep. 4.10) | 🚫 |',
                '| `GtkInfoBar` + `GtkWindow` (dep. 4.10) | 🚫 |',
                'GtkWindow is marked 🚫 excluded but declared',
            ],
            'no class in backticks' => [
                '| `GtkInfoBar` (dep. 4.10) | 🚫 |',
                '| GtkWindow (dep. 4.10) | 🚫 |',
                'a 🚫 row names the excluded class in backticks first',
            ],
            'another class first' => [
                '| `GtkInfoBar` (dep. 4.10) | 🚫 |',
                '| `GtkDialog` (dep. 4.10) | 🚫 |',
                'a 🚫 row names GtkDialog first, not the excluded GtkInfoBar',
            ],
            'a current class' => [
                '| `GtkInfoBar` | 14 | `GtkInfoBar` (dep. 4.10) | 🚫 |',
                '| `GtkBuilderListItemFactory` | 14 | `GtkBuilderListItemFactory` | 🚫 |',
                'GtkBuilderListItemFactory is marked 🚫 excluded but GTK 4 does not deprecate it',
            ],
            'a removed class as excluded' => [
                '| `GtkTable` | 15 | `GtkGrid` | ⛔ |',
                '| `GtkTable` | 15 | `GtkTable` | 🚫 |',
                'GtkTable is marked 🚫 excluded but GTK 4 has no such class',
            ],
            'a class GTK 4 has as removed' => [
                '| `GtkRequisition` | 1 | `GtkRequisition` | ✅ |',
                '| `GtkRequisition` | 1 | `GtkRequisition` | ⛔ |',
                "GtkRequisition is marked ⛔ removed but GTK 4's GIR has it",
            ],
        ];
    }

    #[DataProvider('refusedRows')]
    public function testARowAgainstTheLegendIsRefused(string $from, string $to, string $message): void
    {
        $this->edit($from, $to);

        [$status, $output] = $this->mapStatus();

        self::assertNotSame(0, $status);
        self::assertStringContainsString($message, $output);
        self::assertStringContainsString($this->map, $output, 'the message names the file it read');
    }

    public function testAnUnknownArgumentIsRefused(): void
    {
        exec(sprintf(
            '%s %s --map %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::ROOT . '/gen/map-status.php'),
            escapeshellarg($this->map),
        ), $output, $status);

        self::assertSame(2, $status);
        self::assertStringContainsString('unknown argument --map', implode("\n", $output));
    }

    /** @return array{int, string} exit status, output */
    private function mapStatus(): array
    {
        exec(sprintf(
            '%s %s --map=%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::ROOT . '/gen/map-status.php'),
            escapeshellarg($this->map),
        ), $output, $status);
        return [$status, implode("\n", $output)];
    }

    private function read(): string
    {
        $text = file_get_contents($this->map);
        self::assertIsString($text);
        return $text;
    }

    private function edit(string $from, string $to): void
    {
        $text = $this->read();
        self::assertSame(1, substr_count($text, $from), "the map has one $from");
        file_put_contents($this->map, str_replace($from, $to, $text));
    }
}
