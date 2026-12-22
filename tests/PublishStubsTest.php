<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * .github/scripts/publish-stubs, the git side of release.yml's publish-stubs job, against a
 * throwaway bare repository standing in for the stubs repository (docs/RELEASING.md "The stubs
 * package"). A publish clones it the way actions/checkout does - one commit, no tags - so
 * a retry sees what a retry in Actions sees; only the failed-push case reuses its checkout.
 */
final class PublishStubsTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../.github/scripts/publish-stubs';

    private string $dir = '';
    private string $remote = '';
    /** @var list<string> the extension's pre-release tags, oldest release first, as its prune leaves them */
    private array $released = [];
    /** @var list<string> the extension's release tags, which its prune never touches */
    private array $releases = ['v0.5.0', 'v0.6.0'];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('publish-stubs is a bash script that runs on ubuntu; the Linux legs cover it');
        }
        $this->dir = (string) tempnam(sys_get_temp_dir(), 'phpgtk-stubs-');
        unlink($this->dir);
        mkdir($this->dir);
        $this->remote = $this->dir . '/stubs.git';
        self::git($this->dir, 'init -q --bare -b main stubs.git');

        // The stubs repository before the first dev build: an earlier package on main, release tags on it.
        $seed = $this->dir . '/seed';
        self::git($this->dir, 'clone -q ' . escapeshellarg($this->remote) . ' seed');
        file_put_contents("$seed/gtk4.php", "<?php // v0.6.0\n");
        self::git($seed, 'add -A');
        self::git($seed, '-c user.name=t -c user.email=t@example.com commit -q -m seed');
        self::git($seed, 'tag v0.5.0');
        self::git($seed, 'tag v0.6.0');
        self::git($seed, 'push -q origin main v0.5.0 v0.6.0');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testAChangedApiIsCommittedAndAnUnchangedOneTaggedAsItIs(): void
    {
        self::assertSame(0, $this->publish('v0.7.0-rc.1', "<?php // A\n")[0]);
        $first = $this->remoteRev('main');
        self::assertNotSame($this->remoteRev('v0.6.0'), $first, 'a changed stub got no commit');
        self::assertSame($first, $this->remoteRev('v0.7.0-rc.1'));
        self::assertSame("<?php // A\n", $this->remoteFile('v0.7.0-rc.1'));

        // The API did not change between the two builds: nothing to commit, which used to end
        // the job under `set -e` before the tag was written.
        [$code, $out] = $this->publish('v0.7.0-rc.2', "<?php // A\n");
        self::assertSame(0, $code, $out);
        self::assertSame($first, $this->remoteRev('v0.7.0-rc.2'), 'the unchanged build has no tag');
        self::assertSame($first, $this->remoteRev('main'));

        self::assertSame(0, $this->publish('v0.7.0-rc.3', "<?php // B\n")[0]);
        self::assertSame("<?php // B\n", $this->remoteFile('v0.7.0-rc.3'));
        self::assertSame("<?php // A\n", $this->remoteFile('v0.7.0-rc.2'), 'an older tag moved');
    }

    public function testAFailedPushLeavesNothingBehindAndTheRetryPublishes(): void
    {
        // Only the tag is refused, so main would land on its own without an atomic push.
        $hook = $this->remote . '/hooks/update';
        file_put_contents($hook, "#!/bin/sh\ncase \"\$1\" in refs/tags/*) exit 1;; esac\n");
        chmod($hook, 0o755);
        $checkout = $this->checkout();
        [$code] = $this->publish('v0.7.0-rc.1', "<?php // A\n", $checkout);
        self::assertNotSame(0, $code, 'a rejected push went unnoticed');
        self::assertNull($this->remoteRev('v0.7.0-rc.1'));
        self::assertSame($this->remoteRev('v0.6.0'), $this->remoteRev('main'), 'main moved without its tag');

        // Retried in the same checkout, where the failed run left its tag behind.
        unlink($hook);
        [$code, $out] = $this->publish('v0.7.0-rc.1', "<?php // A\n", $checkout);
        self::assertSame(0, $code, $out);
        self::assertSame("<?php // A\n", $this->remoteFile('v0.7.0-rc.1'));
        self::assertSame($this->remoteRev('main'), $this->remoteRev('v0.7.0-rc.1'));
    }

    public function testARunThatGotMainOutButNotTheTagIsCompletedOnRetry(): void
    {
        $partial = $this->checkout();
        file_put_contents("$partial/gtk4.php", "<?php // A\n");
        self::git($partial, '-c user.name=t -c user.email=t@example.com commit -qam partial');
        self::git($partial, 'push -q origin HEAD:main');

        [$code, $out] = $this->publish('v0.7.0-rc.1', "<?php // A\n");
        self::assertSame(0, $code, $out);
        self::assertSame($this->remoteRev('main'), $this->remoteRev('v0.7.0-rc.1'));
    }

    public function testAnExistingTagIsKeptAndNeverMoved(): void
    {
        self::assertSame(0, $this->publish('v0.7.0-rc.1', "<?php // A\n")[0]);
        $tagged = $this->remoteRev('v0.7.0-rc.1');

        [$code, $out] = $this->publish('v0.7.0-rc.1', "<?php // A\n");
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('already has v0.7.0-rc.1', $out);

        [$code, $out] = $this->publish('v0.7.0-rc.1', "<?php // B\n");
        self::assertNotSame(0, $code, 'a tag was silently kept over other files');
        self::assertStringContainsString('never moved', $out);
        self::assertSame($tagged, $this->remoteRev('v0.7.0-rc.1'));
        self::assertSame($tagged, $this->remoteRev('main'));
    }

    public function testOnlyTheNewestFiveDevBuildsStayAndReleasesAreKept(): void
    {
        // Six in a row, mostly with the same API, so most tags share a commit: the five the
        // extension keeps stay, the oldest goes, and the release tags are never touched.
        foreach ([8, 9, 10, 11, 12, 13] as $i => $run) {
            $api = $i === 3 ? "<?php // B\n" : "<?php // A\n";
            [$code, $out] = $this->publish("v0.7.0-rc.$run", $api);
            self::assertSame(0, $code, $out);
        }
        self::assertSame(
            ['v0.5.0', 'v0.6.0', 'v0.7.0-rc.10', 'v0.7.0-rc.11', 'v0.7.0-rc.12', 'v0.7.0-rc.13', 'v0.7.0-rc.9'],
            $this->remoteTags(),
        );
    }

    public function testARetriedOlderRunKeepsTheTagsTheExtensionKeeps(): void
    {
        // Run 100 failed before publishing and was re-run after 101-105 were out. GitHub keeps
        // its run number, so it is the lowest; the extension's prune goes by release date and
        // drops rc.101 instead. The stubs have to keep the same five, not the five highest runs.
        foreach ([101, 102, 103, 104, 105, 100] as $run) {
            [$code, $out] = $this->publish("v0.7.0-rc.$run", "<?php // A\n");
            self::assertSame(0, $code, $out);
        }
        self::assertSame(
            ['v0.5.0', 'v0.6.0', 'v0.7.0-rc.100', 'v0.7.0-rc.102', 'v0.7.0-rc.103', 'v0.7.0-rc.104', 'v0.7.0-rc.105'],
            $this->remoteTags(),
        );
    }

    public function testAFailingTagListingFailsThePrune(): void
    {
        self::assertSame(0, $this->publish('v0.7.0-rc.1', "<?php // A\n")[0]);
        // A git that runs everything but `git tag --list`, which fails the way a broken repository does.
        $bin = $this->dir . '/bin';
        mkdir($bin);
        file_put_contents("$bin/git", sprintf(
            "#!/bin/sh\n[ \"\$1 \$2\" = 'tag --list' ] && { echo 'fatal: broken' >&2; exit 128; }\nexec %s \"\$@\"\n",
            escapeshellarg(trim((string) shell_exec('command -v git'))),
        ));
        chmod("$bin/git", 0o755);

        [$code, $out] = $this->publish('v0.7.0-rc.2', "<?php // B\n", path: $bin);
        self::assertNotSame(0, $code, "a failed tag listing passed as nothing to prune:\n$out");
        self::assertStringNotContainsString('no dev-build stubs to prune', $out);
    }

    public function testATagTheExtensionDoesNotListFailsAndChangesNothing(): void
    {
        foreach ([1, 2] as $run) {
            self::assertSame(0, $this->publish("v0.7.0-rc.$run", "<?php // A\n")[0]);
        }
        $main = $this->remoteRev('main');
        // publish has just created the tag, a dev build's as a release's: a listing without it is
        // wrong (an empty one, a pattern that stopped matching), and taken at its word it would
        // delete every dev build. The same for this job re-run on its own after newer builds
        // pruned its pre-release: there is nothing left to publish a stub for.
        $cases = [['v0.7.0-rc.3', ''], ['v0.7.0-rc.3', "v0.6.0\nv0.7.0-rc.1\nv0.7.0-rc.2"], ['v0.7.0', '']];
        foreach ($cases as [$tag, $listed]) {
            [$code, $out] = $this->publish($tag, "<?php // B\n", extensionTags: $listed);
            self::assertNotSame(0, $code, "$tag missing from EXTENSION_TAGS='$listed' went ahead:\n$out");
            self::assertStringContainsString("the extension has no tag $tag", $out);
        }
        self::assertSame(['v0.5.0', 'v0.6.0', 'v0.7.0-rc.1', 'v0.7.0-rc.2'], $this->remoteTags());
        self::assertSame($main, $this->remoteRev('main'));
    }

    public function testARealReleaseKeepsTheDevBuildsTheExtensionKeeps(): void
    {
        foreach ([1, 2, 3, 4, 5, 6] as $run) {
            self::assertSame(0, $this->publish("v0.7.0-rc.$run", "<?php // A\n")[0]);
        }
        // A release does not wipe the pre-releases: the newest five stay on both sides.
        [$code, $out] = $this->publish('v0.7.0', "<?php // B\n");
        self::assertSame(0, $code, $out);
        self::assertSame("<?php // B\n", $this->remoteFile('v0.7.0'));
        self::assertSame(
            ['v0.5.0', 'v0.6.0', 'v0.7.0', 'v0.7.0-rc.2', 'v0.7.0-rc.3', 'v0.7.0-rc.4', 'v0.7.0-rc.5', 'v0.7.0-rc.6'],
            $this->remoteTags(),
        );
    }

    public function testTheNewestRunStaysWhenVersionWentDown(): void
    {
        // VERSION lowered on main (0.8.0-dev back to 0.7.1-dev): run 120 is the newest build,
        // and the releases page keeps it. A prune that sorted by version would drop it.
        foreach ([110, 111, 112, 113, 114] as $run) {
            self::assertSame(0, $this->publish("v0.8.0-rc.$run", "<?php // A\n")[0]);
        }
        [$code, $out] = $this->publish('v0.7.1-rc.120', "<?php // B\n");
        self::assertSame(0, $code, $out);
        self::assertSame("<?php // B\n", $this->remoteFile('v0.7.1-rc.120'), 'the build just published was pruned');
        self::assertNull($this->remoteRev('v0.8.0-rc.110'));
    }

    /** A clone like actions/checkout's: the tip of main, no tags. */
    private function checkout(): string
    {
        $path = (string) tempnam($this->dir, 'checkout-');
        unlink($path);
        self::git($this->dir, sprintf(
            'clone -q --depth 1 --no-tags %s %s',
            escapeshellarg('file://' . $this->remote),
            escapeshellarg($path),
        ));
        return $path;
    }

    /**
     * What the job does: the publish job releases $tag and prunes the extension's pre-releases to
     * the newest five by release date (a tag released before keeps its place), then the stubs
     * job replaces the package files in its checkout and runs the script with the extension's
     * tags. $extensionTags replaces that listing (and releases nothing).
     *
     * @return array{int, string} exit code and combined output
     */
    private function publish(
        string $tag,
        string $api,
        ?string $checkout = null,
        ?string $path = null,
        ?string $extensionTags = null,
    ): array {
        if ($extensionTags === null) {
            if (!str_contains($tag, '-rc.')) {
                $this->releases[] = $tag;
            } elseif (!in_array($tag, $this->released, true)) {
                $this->released[] = $tag;
            }
            $this->released = array_slice($this->released, -5);
            $extensionTags = implode("\n", [...$this->releases, ...$this->released]);
        }
        $checkout ??= $this->checkout();
        self::git($checkout, 'rm -rq --ignore-unmatch .');
        file_put_contents("$checkout/gtk4.php", $api);
        $cmd = sprintf(
            'cd %s && %sEXTENSION_TAGS=%s GITHUB_STEP_SUMMARY= %s %s %s %s 2>&1',
            escapeshellarg($checkout),
            $path === null ? '' : 'PATH=' . escapeshellarg($path . ':' . getenv('PATH')) . ' ',
            escapeshellarg($extensionTags),
            escapeshellarg(self::SCRIPT),
            escapeshellarg($tag),
            escapeshellarg("php-gtk4 $tag"),
            escapeshellarg('stubs/ of the test'),
        );
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    /** @return list<string> */
    private function remoteTags(): array
    {
        exec('git --git-dir=' . escapeshellarg($this->remote) . ' tag --list', $tags);
        sort($tags);
        return $tags;
    }

    private function remoteRev(string $ref): ?string
    {
        exec(sprintf(
            'git --git-dir=%s rev-parse -q --verify %s 2>/dev/null',
            escapeshellarg($this->remote),
            escapeshellarg("$ref^{commit}"),
        ), $out, $code);
        return $code === 0 ? $out[0] : null;
    }

    private function remoteFile(string $ref): string
    {
        return (string) shell_exec(sprintf(
            'git --git-dir=%s show %s',
            escapeshellarg($this->remote),
            escapeshellarg("$ref:gtk4.php"),
        ));
    }

    private static function git(string $cwd, string $args): void
    {
        exec(sprintf('cd %s && git %s 2>&1', escapeshellarg($cwd), $args), $out, $code);
        if ($code !== 0) {
            self::fail("git $args failed: " . implode("\n", $out));
        }
    }
}
