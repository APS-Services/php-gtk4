<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * bin/clean-build replaces phpize's `make clean` in ci.sh and buildall.sh, whose
 * `find . -name '*.so' | xargs rm` also deleted the builds of the agent worktrees
 * nested under .claude/worktrees/ whenever the main checkout reconfigured.
 */
final class CleanBuildTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    private string $dir = '';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('bin/clean-build is a bash script; the Linux legs cover it');
        }
        $this->dir = sys_get_temp_dir() . '/gtk4-clean-build-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{int, string} exit code and combined output of bin/clean-build run in $this->dir */
    private function cleanBuild(): array
    {
        $cmd = sprintf('cd %s && %s 2>&1', escapeshellarg($this->dir), escapeshellarg(self::ROOT . '/bin/clean-build'));
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testRemovesOnlyThisCheckoutsBuildProducts(): void
    {
        $kept = [
            'config.m4', 'src/Gtk/GtkLabel.cpp', 'tests/LabelTest.php', '.ci/configure.args',
            'gtk4.so', 'gtk4-asan.so', 'gtk4-cov.so',
            '.claude/worktrees/x/gtk4.so', '.claude/worktrees/x/gtk4.la',
            '.claude/worktrees/x/modules/gtk4.so', '.claude/worktrees/x/.libs/gtk4.so',
            '.claude/worktrees/x/src/Gtk/GtkLabel.lo', '.claude/worktrees/x/src/Gtk/.libs/GtkLabel.o',
        ];
        $removed = [
            'gtk4.la', 'modules/gtk4.so', '.libs/gtk4.so', 'src/gtk4.lo', 'src/gtk4.dep',
            'src/Gtk/GtkLabel.lo', 'src/Gtk/.libs/GtkLabel.o', 'src/Gtk/.libs/GtkLabel.gcno',
            'src/Gtk/.libs/GtkLabel.gcda',
        ];
        foreach ([...$kept, ...$removed] as $file) {
            @mkdir(dirname("$this->dir/$file"), 0o777, true);
            touch("$this->dir/$file");
        }

        [$code, $out] = $this->cleanBuild();
        self::assertSame(0, $code, $out);

        foreach ($kept as $file) {
            self::assertFileExists("$this->dir/$file");
        }
        foreach ($removed as $file) {
            self::assertFileDoesNotExist("$this->dir/$file");
        }
        self::assertDirectoryDoesNotExist("$this->dir/src/Gtk/.libs");
    }

    public function testRefusesToRunOutsideARepositoryRoot(): void
    {
        mkdir("$this->dir/src", 0o777, true);
        touch("$this->dir/src/x.o");

        [$code] = $this->cleanBuild();

        self::assertNotSame(0, $code);
        self::assertFileExists("$this->dir/src/x.o");
    }

    public function testNoBuildScriptRunsPhpizesMakeClean(): void
    {
        foreach (['ci.sh', 'buildall.sh'] as $script) {
            $code = (string) file_get_contents(self::ROOT . "/$script");
            self::assertStringContainsString('bin/clean-build', $code, $script);
            self::assertDoesNotMatchRegularExpression('/^[^#\n]*\bmake\s+clean\b/m', $code, $script);
        }
    }
}
