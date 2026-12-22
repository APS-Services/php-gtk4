<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The commit hash in Gtk4\BUILD_INFO has two sources: the checkout's git, and - for a source
 * archive, which has no .git (the release tarball, the GitHub zipball PIE builds from) -
 * ./.git-commit, where git archive's export-subst replaces the placeholder with the hash.
 * Every piece of that has to stay in place for a `pie install` to identify its commit.
 */
final class BuildMetadataTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** whether ROOT is a git checkout of its own, not a tree extracted somewhere inside another one */
    private static function ownCheckout(): bool
    {
        // cmd.exe cannot open /dev/null and then runs nothing
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        exec(sprintf('git -C %s rev-parse --show-toplevel 2>%s', escapeshellarg(self::ROOT), $null), $top, $rc);
        return $rc === 0 && realpath($top[0] ?? '') === realpath(self::ROOT);
    }

    public function testTheCheckoutCarriesThePlaceholderAndAnArchiveTheHash(): void
    {
        // the marker tells the two apart; git only confirms a checkout (it may be missing or refuse one)
        $marker = (string) file_get_contents(self::ROOT . '/.git-commit');
        self::assertMatchesRegularExpression('/^(\$Format:%h\$|[0-9a-f]{7,40})\n$/', $marker);
        if (self::ownCheckout()) {
            // A committed hash would be stale the moment it lands; only git archive fills it in.
            self::assertSame("\$Format:%h\$\n", $marker);
        }
    }

    public function testGitAttributesMarkTheFileForSubstitution(): void
    {
        $attrs = (string) file_get_contents(self::ROOT . '/.gitattributes');
        self::assertMatchesRegularExpression('/^\.git-commit\s+export-subst$/m', $attrs);
    }

    public function testBothBuildsReadTheFile(): void
    {
        // Linux on every make (Makefile.frag), Windows at configure time
        foreach (['Makefile.frag', 'config.w32'] as $script) {
            $text = (string) file_get_contents(self::ROOT . "/$script");
            self::assertStringContainsString('.git-commit', $text, $script);
        }
    }

    public function testAnArchiveOfHeadCarriesTheHash(): void
    {
        $root = escapeshellarg(self::ROOT);
        exec("git -C $root rev-parse --short HEAD 2>/dev/null", $head, $rc);
        if ($rc !== 0 || !self::ownCheckout()) {
            self::markTestSkipped('not a git checkout');
        }
        exec("git -C $root archive --format=tar HEAD -- .git-commit 2>/dev/null | tar -xO", $out, $rc);
        self::assertSame(0, $rc, 'git archive | tar failed');
        self::assertSame(trim($head[0]), trim(implode("\n", $out)), 'export-subst did not fill in HEAD');
    }

    /**
     * configure ran once per configuration and ci.sh reconfigures only for a new VERSION, configure
     * arguments, .cpp file list or config.m4 (a plain make never does): a later commit kept reporting the
     * old one. Makefile.frag looks again on every make and rewrites build_revision.h only when it changed,
     * so src/build_info.cpp alone is compiled again, and an unchanged tree compiles nothing.
     */
    public function testMakeRefreshesTheRevisionAndRecompilesOnlyOnAChange(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('config.w32 reads the commit at configure time');
        }
        // outside any checkout: the revision comes from .git-commit alone, as in a source archive
        $dir = sys_get_temp_dir() . '/gtk4-revision-' . bin2hex(random_bytes(4));
        try {
            $make = self::revisionMake($dir, $dir);
            self::assertSame(['"2306775"', 1], $make("2306775\n"));
            self::assertSame(['"2306775"', 1], $make("2306775\n"), 'recompiled');
            self::assertSame(['"6fffe08"', 2], $make("6fffe08\n"), 'stale');
            // a checkout git cannot read (not installed, another user's: `su -c 'make install'`) keeps
            // what the build had, with a warning, instead of turning it into "unknown"
            mkdir("$dir/.git");
            self::assertSame(['"6fffe08"', 2], $make("\$Format:%h\$\n"), 'lost the commit');
            rmdir("$dir/.git");
            self::assertSame(['"unknown"', 3], $make("\$Format:%h\$\n"));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** In a checkout the commit is its own git's HEAD, also through a symlink, and never a parent's. */
    public function testMakeTakesTheCommitFromTheCheckoutsOwnGit(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !self::ownCheckout()) {
            self::markTestSkipped('not a git checkout');
        }
        exec(sprintf('git -C %s rev-parse --short HEAD', escapeshellarg(self::ROOT)), $head);
        $dir = sys_get_temp_dir() . '/gtk4-revision-' . bin2hex(random_bytes(4));
        try {
            mkdir($dir);
            symlink((string) realpath(self::ROOT), "$dir/link");
            $want = '"' . ($head[0] ?? '') . '"';
            foreach ([(string) realpath(self::ROOT), "$dir/link"] as $i => $src) {
                self::assertSame([$want, 1], self::revisionMake("$dir/b$i", $src)(null), $src);
            }
            // tests/ lies inside the checkout but is not its root: no marker there, and not its own git
            self::assertSame(['"unknown"', 1], self::revisionMake("$dir/sub", self::ROOT . '/tests')(null));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * A build directory at $dir whose Makefile includes Makefile.frag with top_srcdir=$srcdir and a
     * stand-in object rule that counts its runs; the function writes $srcdir/.git-commit (unless null),
     * runs make, and answers [the revision in build_revision.h, how often the object was compiled].
     *
     * @return \Closure(?string): array{string, int}
     */
    private static function revisionMake(string $dir, string $srcdir): \Closure
    {
        mkdir("$dir/src", 0o777, true);
        file_put_contents("$dir/Makefile", 'include ' . realpath(self::ROOT . '/Makefile.frag') . "\n"
            . "src/build_info.lo:\n\t@echo compiled >> runs; touch \$@\n");
        return static function (?string $marker) use ($dir, $srcdir): array {
            if ($marker !== null) {
                file_put_contents("$srcdir/.git-commit", $marker);
            }
            // not under the asan stage's preload: ASan reports make's own strndup() (StubsTest)
            $cmd = sprintf(
                'env -u LD_PRELOAD make -s -C %s top_srcdir=%s src/build_info.lo 2>&1',
                escapeshellarg($dir),
                escapeshellarg($srcdir),
            );
            exec($cmd, $out, $rc);
            self::assertSame(0, $rc, implode("\n", $out));
            // older than now, the object newer than the header: a rewrite on the next run is newer than
            // both even on a filesystem with whole-second times
            touch("$dir/build_revision.h", time() - 4);
            touch("$dir/src/build_info.lo", time() - 2);
            $header = (string) file_get_contents("$dir/build_revision.h");
            self::assertSame(1, preg_match('/^#define PHPGTK_GIT_REVISION ("[^"]*")\n$/', $header, $m), $header);
            return [$m[1] ?? '', count(file("$dir/runs") ?: [])];
        };
    }
}
