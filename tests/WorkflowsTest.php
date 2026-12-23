<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * What the workflows must keep agreeing on with the rest of the repository.
 *
 * The Windows CI and the Windows release job build with one recipe, windows-build.yml
 * (workflow_call), which is where the gvsbuild GTK pin GVSBUILD_VERSION lives. Renovate bumps
 * it there (docs/BUILD.md "The pinned GTK version"); this guarantees the pin
 * exists exactly once and both callers really use the shared recipe, so CI tests the GTK the
 * release ships.
 */
final class WorkflowsTest extends TestCase
{
    private const string WORKFLOWS = __DIR__ . '/../.github/workflows';

    public function testGvsbuildPinLivesInTheSharedWindowsRecipeOnly(): void
    {
        $shared = (string) file_get_contents(self::WORKFLOWS . '/windows-build.yml');
        $hit = preg_match("/^\s*GVSBUILD_VERSION:\s*'(\d{4}\.\d+\.\d+)'\s*$/m", $shared, $m);
        self::assertSame(1, $hit, "windows-build.yml: no GVSBUILD_VERSION: 'YYYY.M.N' pin");
        self::assertStringContainsString('workflow_call', $shared);

        // Every published php_gtk4.dll is linked against that archive, and a GitHub release
        // asset can be replaced by its owner - so the pin is by content, not by version, and
        // the workflow has to check it on the download *and* on a restored cache.
        self::assertSame(
            1,
            preg_match("/^\s*GVSBUILD_SHA256: '([0-9a-f]{64})'\s*$/m", $shared),
            'windows-build.yml: no GVSBUILD_SHA256 pin (64 hex characters)',
        );
        self::assertStringContainsString('Get-FileHash $zip -Algorithm SHA256', $shared);
        self::assertStringContainsString('hash mismatch', $shared, 'the download is not verified');
        self::assertStringContainsString('.gvsbuild-sha256', $shared, 'the cached tree is not stamped');
        self::assertStringContainsString(
            'refusing it',
            $shared,
            'a restored cache without the stamp must be refused',
        );

        foreach (['windows.yml', 'release.yml'] as $file) {
            $yml = (string) file_get_contents(self::WORKFLOWS . '/' . $file);
            self::assertDoesNotMatchRegularExpression(
                '/^\\s*GVSBUILD_(VERSION|SHA256):/m',
                $yml,
                "$file: the pin is defined in windows-build.yml only",
            );
            self::assertStringContainsString(
                'uses: ./.github/workflows/windows-build.yml',
                $yml,
                "$file: must call the shared Windows recipe",
            );
        }
    }

    /**
     * A required status check is matched by name: rename a job and the check it stands
     * for is never reported again, which leaves every PR waiting for something that can
     * no longer arrive. So every context the ruleset requires has to be a name some job
     * really reports - a literal `name:`, or one of the names the tests matrix expands to.
     */
    public function testEveryRequiredStatusCheckMatchesARealJobName(): void
    {
        $reported = $this->literalJobNames();
        foreach ($this->matrixJobNames() as $name) {
            $reported[] = $name;
        }

        foreach ($this->requiredContexts() as $context) {
            self::assertContains(
                $context,
                $reported,
                "ruleset-main.json requires '$context', which no workflow job reports"
                . ' (a renamed job blocks every PR on a check that never runs)',
            );
        }
    }

    /**
     * The suite and the coverage job run on every push to main, published or not.
     *
     * They used to hang off `plan`'s `publish` output, so a main parked on an already-released
     * VERSION - which is where every real release leaves it until the follow-up bump - ran
     * nothing at all: no tests, no coverage, no badge, and a green tick over it. Whether there is
     * an artifact to upload is a question about the artifact; the gate is about the code.
     */
    public function testTheGateOnMainDoesNotDependOnHavingSomethingToPublish(): void
    {
        $release = (string) file_get_contents(self::WORKFLOWS . '/release.yml');
        foreach (['verify', 'coverage'] as $job) {
            self::assertSame(
                1,
                preg_match("/^  $job:\n(.*?)(?=\n  [a-z])/ms", $release, $m),
                "release.yml has no $job job any more",
            );
            self::assertStringNotContainsString(
                'outputs.publish',
                $m[1] ?? '',
                "release.yml's $job job must not depend on whether anything is published -"
                . ' a main with nothing to release still has to be tested',
            );
        }
    }

    /**
     * A `badge.svg?branch=main` badge shows the newest run of that workflow **on main**, so a
     * workflow that no longer runs on main freezes its badge at whatever it last said there -
     * green, forever. That is what `php-qa.yml` and `tests.yml` did after they became
     * pull-request-only: both README badges kept claiming "passing" from 2026-08-27 while the
     * Release run on main was failing. Only a workflow that pushes to main may carry one.
     */
    public function testEveryMainBranchBadgeComesFromAWorkflowThatRunsOnMain(): void
    {
        $readme = (string) file_get_contents(self::WORKFLOWS . '/../../README.md');
        preg_match_all('#/actions/workflows/([\w.-]+)/badge\.svg\?branch=main#', $readme, $m);
        self::assertNotEmpty($m[1], 'the README used to carry workflow badges');

        foreach (array_unique($m[1]) as $workflow) {
            $yml = (string) file_get_contents(self::WORKFLOWS . '/' . $workflow);
            self::assertMatchesRegularExpression(
                '/push:\s*\n\s*branches:\s*\[main\]/',
                $yml,
                "README shows a ?branch=main badge for $workflow, which does not run on main -"
                . ' the badge can only ever repeat its last run from before that changed',
            );
        }
    }

    /**
     * setup-php installs the *production* php.ini, which has `register_argc_argv = Off`. PHPStan
     * then reports "Variable $argv might not be defined" in every CLI entry script (gen/gir.php,
     * gen/ide-stub.php, gen/map-status.php, gen/method-comments.php, examples/demo.php) and
     * php-qa fails on the runner while passing locally - which is exactly what kept the first
     * release of the public repository from being published. Every workflow that runs the PHP
     * tooling says so explicitly.
     */
    public function testTheWorkflowsThatRunPhpToolingKeepArgvDefined(): void
    {
        foreach (['php-qa.yml', 'cpp-lint.yml', 'release.yml'] as $file) {
            $yml = (string) file_get_contents(self::WORKFLOWS . '/' . $file);
            self::assertStringContainsString(
                'ini-values: register_argc_argv=On',
                $yml,
                "$file runs PHPStan or the generator over PHP that uses \$argv; without"
                . ' register_argc_argv the analysis fails on the runner only',
            );
        }
    }

    /**
     * A required status check has to come from a workflow that always starts. A `paths:` filter
     * on one means it does not run at all for a change outside those paths - and a check that
     * never runs never reports, so the pull request waits for it forever.
     */
    public function testNoRequiredCheckComesFromAPathFilteredWorkflow(): void
    {
        $required = $this->requiredContexts();
        foreach (glob(self::WORKFLOWS . '/*.yml') ?: [] as $file) {
            $yml = (string) file_get_contents($file);
            // The `on:` block only - a `paths:` under a job step is something else entirely.
            $on = (string) preg_replace('/^(jobs|permissions|concurrency|env):.*/ms', '', $yml);
            if (!str_contains($on, 'paths:')) {
                continue;
            }
            foreach ($required as $context) {
                self::assertStringNotContainsString(
                    "name: $context",
                    $yml,
                    basename($file) . " filters on paths but reports the required check '$context'",
                );
            }
        }
    }

    /**
     * `PHP 8.5` / `PHP 8.6` are required status checks and they are the NTS cells, so whatever
     * the `changes` job decides, NTS has to be in it - a matrix that leaves a required cell out
     * is the same dead end as a workflow that never starts, just harder to see.
     */
    public function testTheRequiredThreadModelIsNeverConditional(): void
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/tests.yml');
        self::assertSame(
            1,
            preg_match_all('/thread-models=(\[[^\]]*\])/', $yml, $m, PREG_PATTERN_ORDER) > 0 ? 1 : 0,
            'tests.yml no longer decides its thread models where this test can read them',
        );
        foreach ($m[1] as $value) {
            $models = json_decode($value, true);
            self::assertIsArray($models, "not a JSON list: $value");
            self::assertContains('nts', $models, "the required NTS cells would not run: $value");
        }
    }

    /**
     * A dev build is validated like a pull request; a real release is also run against ZTS, the
     * sanitizers and valgrind, and its Windows binaries run the suite. docs/RELEASING.md
     * "Cutting a release" asks for the first two by hand - this is what makes forgetting harmless.
     */
    public function testARealReleaseIsGatedOnMoreThanADevBuild(): void
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/release.yml');

        self::assertMatchesRegularExpression(
            "/ts: \\\$\{\{ needs\.plan\.outputs\.kind == 'release'/",
            $yml,
            'the verify matrix no longer adds ZTS for a real release',
        );
        self::assertMatchesRegularExpression(
            "/release-gate:.*?if: needs\.plan\.outputs\.kind == 'release'/s",
            $yml,
            'nothing runs the sanitizers and valgrind before a release',
        );
        self::assertStringContainsString('run-tests: true', $yml, 'the shipped dll never runs the suite');
        self::assertMatchesRegularExpression(
            '/needs\.coverage\.result == .success./',
            $yml,
            'publish no longer waits for the coverage floor',
        );
    }

    /**
     * The stub is the only description of the API a dev build has, and it changes between
     * builds - so a project on `pie install php-gtk4/php-gtk4:X.Y.Z-rc.<run>` needs
     * `php-gtk4/stubs:X.Y.Z-rc.<run>` to exist. publish needs jobs a dev build skips, and an `if`
     * without a status function inherits that skip: the job never ran for a dev build until its
     * `if` got `!cancelled()` and checked publish's result itself. What the job does in git is
     * tests/PublishStubsTest.php's.
     */
    public function testTheStubsArePublishedForDevBuildsToo(): void
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/release.yml');
        $job = substr($yml, (int) strpos($yml, "\n  publish-stubs:"));
        preg_match('/^    if: \|\n((?:      .*\n)+)/m', $job, $m);
        $if = $m[1] ?? '';

        // All four, and all four required: without !cancelled() a skipped build-windows skips the
        // stubs again, and without the repository a fork pushes its own tags to the one stubs repository.
        self::assertSame(
            "      !cancelled()\n"
            . "      && github.repository == 'apss-pohl/php-gtk4'\n"
            . "      && needs.plan.outputs.publish == 'true'\n"
            . "      && needs.publish.result == 'success'\n",
            $if,
        );
        self::assertStringNotContainsString("kind == 'release'", $job, 'publish-stubs must not depend on the kind');
        self::assertStringContainsString(
            '../.github/scripts/publish-stubs "$TAG" "php-gtk4 $RELVER"',
            $job,
            'the stubs commit names the build, not X.Y.Z-dev',
        );
        // The stubs keep the dev builds publish's prune kept (by date, not run number): the
        // extension's tags, bare names, read in its checkout before the script runs in the stubs
        // one. A plain assignment under pipefail, so a failed listing fails the step.
        self::assertMatchesRegularExpression(
            '/^          set -euo pipefail\n(?:          #.*\n)*'
            . preg_quote("          extension_tags=$(git ls-remote --tags --refs origin 'refs/tags/v*'", '/')
            . preg_quote(" | sed 's|^.*refs/tags/||')\n          cd stubs-repo\n", '/')
            . '(?:.*\n)*?          EXTENSION_TAGS=\$extension_tags \.\.\/\.github\/scripts\/publish-stubs /m',
            $job,
            'publish-stubs prunes to the extension\'s remaining pre-releases',
        );
        // A release whose stubs were not published must not look green.
        self::assertStringContainsString(
            "        if: env.HAS_DEPLOY_KEY != 'true'\n        run: |\n"
            . '          echo "::error::STUBS_DEPLOY_KEY is not set',
            $job,
        );
        self::assertMatchesRegularExpression('/STUBS_DEPLOY_KEY is not set.*\n.*\n          exit 1\n/', $job);
    }

    /**
     * A scheduled run belongs to no pull request: the weekly Windows run failed twice in a row and
     * nobody saw it. So every workflow with a `schedule:` reports what did not succeed, through the
     * one shared recipe, and only that job may write issues.
     */
    public function testEveryScheduledWorkflowReportsAFailedRun(): void
    {
        $scheduled = 0;
        foreach (glob(self::WORKFLOWS . '/*.yml') ?: [] as $path) {
            $yml = (string) file_get_contents($path);
            if (preg_match('/^  schedule:/m', $yml) !== 1) {
                continue;
            }
            $file = basename($path);
            $jobs = $this->jobs($yml);
            self::assertArrayHasKey('report', $jobs, "$file runs on a schedule and tells nobody when it fails");
            $report = $jobs['report'];
            unset($jobs['report']);
            // one other job today; a workflow that grows a second has to report that one as well
            self::assertCount(1, $jobs, "$file: the report job covers one job only");
            $job = array_key_first($jobs);
            foreach ([
                "needs: $job",
                "if: always() && github.event_name == 'schedule' && needs.$job.result != 'success'",
                "permissions:\n      issues: write",
                'uses: ./.github/workflows/scheduled-failure.yml',
            ] as $line) {
                self::assertStringContainsString("    $line\n", $report, "$file: the report job lost a line");
            }
            self::assertSame(1, substr_count($yml, 'issues: write'), "$file: only the report job writes issues");
            $scheduled++;
        }
        self::assertGreaterThan(0, $scheduled, 'no workflow runs on a schedule any more');
    }

    /**
     * The recipe's script against a gh that records its calls and answers as GitHub would.
     *
     * @param list<non-empty-string> $calls the calls that write
     */
    #[TestWith(['true', false, ['issue create --title Scheduled run failed: Windows build']], 'no open issue')]
    #[TestWith(['true', true, ['issue comment 7']], 'one still open')]
    #[TestWith(['false', false, []], 'a repository without issues')]
    public function testAFailedScheduledRunOpensOneIssue(string $enabled, bool $open, array $calls): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('the job runs on Linux; the Linux legs cover it');
        }
        if (shell_exec('command -v jq') === null) {
            self::markTestSkipped('needs jq');
        }
        $yml = (string) file_get_contents(self::WORKFLOWS . '/scheduled-failure.yml');
        if (preg_match('/^        run: \|\n((?: {10}.*\n|\n)+)/m', $yml, $m) !== 1) {
            self::fail('scheduled-failure.yml has no script any more');
        }
        $log = tempnam(sys_get_temp_dir(), 'php-gtk4-gh-');
        self::assertIsString($log);
        $gh = <<<'BASH'
            gh() {
                case "$1 $2" in
                    "repo view") echo "$ENABLED" ;;
                    "issue list")
                        [[ $ENABLED == true ]] || return 1
                        # anyone may open an issue of that title: only the job's own counts
                        [[ "$*" == *"--author github-actions[bot] "* ]] || return 1
                        echo "$ISSUES" | jq -r "${@: -1}" ;;
                    *) printf '%s ' "$@" >> "$LOG"; echo >> "$LOG" ;;
                esac
            }

            BASH;
        $issues = [['number' => 3, 'title' => 'Scheduled run failed: Newest GTK']];
        if ($open) {
            $issues[] = ['number' => 7, 'title' => 'Scheduled run failed: Windows build'];
        }
        $env = [
            'ENABLED' => $enabled, 'ISSUES' => json_encode($issues, JSON_THROW_ON_ERROR), 'LOG' => $log,
            'GH_REPO' => 'o/r', 'GITHUB_REPOSITORY' => 'o/r',
            'GITHUB_WORKFLOW' => 'Windows build', 'GITHUB_SERVER_URL' => 'https://github.com',
            'GITHUB_RUN_ID' => '42', 'GITHUB_SHA' => 'abc',
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= "$name=" . escapeshellarg($value) . ' ';
        }
        try {
            // -e: what GitHub runs a step with
            exec("$assignments bash -e -c " . escapeshellarg($gh . $m[1]) . ' 2>&1', $out, $code);
            $written = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        } finally {
            unlink($log);
        }
        self::assertSame(0, $code, implode("\n", $out));
        self::assertCount(count($calls), $written);
        foreach ($calls as $i => $call) {
            self::assertStringStartsWith($call, $written[$i]);
            self::assertStringContainsString('https://github.com/o/r/actions/runs/42 did not succeed', $written[$i]);
        }
        if ($enabled === 'false') {
            self::assertStringStartsWith('::warning title=Scheduled run failed: Windows build::', $out[0] ?? '');
        }
    }

    /** Windows minutes bill at nearly twice Linux's, so the Windows matrix is not on every push. */
    public function testWindowsIsNotBuiltForEveryDevBuild(): void
    {
        $release = (string) file_get_contents(self::WORKFLOWS . '/release.yml');
        self::assertMatchesRegularExpression(
            "/build-windows:.*?if: needs\.plan\.outputs\.kind == 'release'/s",
            $release,
            'release.yml builds the Windows assets for every dev build again',
        );

        $windows = (string) file_get_contents(self::WORKFLOWS . '/windows.yml');
        $on = (string) preg_replace('/^jobs:.*/ms', '', $windows);
        self::assertStringContainsString('paths:', $on, 'windows.yml runs for changes that cannot break it');
    }

    /**
     * Every php_gtk4.dll a release attests is built in php-sdk's shell against a PHP devel pack, so both
     * are pinned by content like gvsbuild: php-sdk by commit (a tag can be moved), the devel pack by
     * version and SHA256 per PHP minor and thread model, checked before it is unpacked.
     */
    public function testTheWindowsSdkAndDevelPacksArePinnedByContent(): void
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/windows-build.yml');
        self::assertSame(
            1,
            preg_match('/^\s*PHP_SDK_REF: [0-9a-f]{40} # php-sdk-\d+\.\d+\.\d+$/m', $yml),
            'windows-build.yml: PHP_SDK_REF is not a commit (with its tag in the comment Renovate moves)',
        );
        self::assertStringContainsString('php-sdk-binary-tools $env:PHP_SDK_REF', $yml, 'php-sdk ignores the pin');
        self::assertStringContainsString('checkout -q FETCH_HEAD', $yml);

        if (preg_match('/^\s*PHP_SDK_VS:\s*(\S.*)$/m', $yml, $table) !== 1) {
            self::fail('windows-build.yml: no PHP_SDK_VS table');
        }
        preg_match_all('/"(\d+\.\d+)":"/', $table[1], $minors);
        self::assertNotEmpty($minors[1]);
        foreach ($minors[1] as $minor) {
            foreach (['nts', 'ts'] as $ts) {
                self::assertSame(
                    1,
                    preg_match('/^ {4}' . preg_quote("$minor $ts ", '/') . '\d+\.\d+\.\d+ [0-9a-f]{64}$/m', $yml),
                    "windows-build.yml: PHP_DEVEL_PACKS has no '<version> <sha256>' pin for PHP $minor $ts",
                );
            }
        }
        self::assertStringContainsString('throw "PHP_DEVEL_PACKS has no pin', $yml, 'a missing pin must fail the job');
        self::assertStringContainsString('throw "devel pack hash mismatch', $yml, 'the devel pack is not verified');
    }

    /** A key fetched over the network is only as good as its pin, and an apt source over http is none. */
    public function testAptLlvmOrgIsReachedOverHttpsWithAPinnedKey(): void
    {
        $pins = [];
        foreach (glob(self::WORKFLOWS . '/*.yml') ?: [] as $path) {
            $yml = (string) file_get_contents($path);
            $file = basename($path);
            if (!str_contains($yml, 'apt.llvm.org')) {
                continue;
            }
            self::assertStringNotContainsString('http://apt.llvm.org', $yml, "$file: apt.llvm.org over http");
            self::assertStringContainsString('https://apt.llvm.org/noble/', $yml, "$file: no apt.llvm.org source");
            if (preg_match("/^\s*LLVM_KEY_SHA256: '([0-9a-f]{64})'$/m", $yml, $m) !== 1) {
                self::fail("$file: the apt.llvm.org key is not pinned");
            }
            self::assertStringContainsString('echo "$LLVM_KEY_SHA256  /tmp/apt.llvm.org.asc" | sha256sum -c -', $yml);
            // ...and the checked file is the one apt trusts, and only for this source
            self::assertStringContainsString('install -m 644 /tmp/apt.llvm.org.asc /usr/share/keyrings/', $yml);
            self::assertStringContainsString('signed-by=/usr/share/keyrings/apt.llvm.org.asc', $yml);
            self::assertDoesNotMatchRegularExpression('/apt-key|trusted\.gpg\.d|llvm\.sh/', $yml, $file);
            $pins[] = $m[1];
        }
        self::assertGreaterThanOrEqual(2, count($pins), 'cpp-lint.yml and release.yml both install clang 20');
        self::assertCount(1, array_unique($pins), 'the workflows pin different apt.llvm.org keys');
    }

    /**
     * A job whose token can write to the repository runs no third-party PHP code: a compromised dev
     * dependency would otherwise run with that token. The coverage job measures read-only and hands the
     * number to coverage-badge, which pushes it. A workflow without a top-level `permissions:` gets the
     * repository's default token, which may write, so every workflow that is not a reusable recipe sets one.
     */
    public function testNoJobThatCanWriteRunsComposerDependencies(): void
    {
        $writes = static fn(string $yml, string $indent): bool => preg_match(
            "/^{$indent}permissions:(.*(?:\n{$indent}  .*)*)/m",
            $yml,
            $block,
        ) === 1 && preg_match('/write/', (string) preg_replace('/#.*/', '', $block[1])) === 1;
        $thirdParty = '/composer (install|update)|vendor\/|\.\/ci\.sh|tests[\/\\\\]run|make test/';

        foreach (glob(self::WORKFLOWS . '/*.yml') ?: [] as $file) {
            $yml = (string) file_get_contents($file);
            $reusable = str_contains($yml, 'workflow_call');
            if (!$reusable) {
                self::assertMatchesRegularExpression('/^permissions:/m', $yml, basename($file) . ': default token');
            }
            foreach ($this->jobs($yml) as $name => $job) {
                if (!$writes($yml, '') && !$writes($job, '    ')) {
                    continue;
                }
                $runs = $job;
                if (preg_match('#uses: \./\.github/workflows/(\S+)#', $job, $called) === 1) {
                    $runs .= (string) file_get_contents(self::WORKFLOWS . '/' . $called[1]);
                }
                self::assertDoesNotMatchRegularExpression(
                    $thirdParty,
                    $runs,
                    basename($file) . ": job $name can write to the repository and runs composer's dependencies",
                );
            }
        }

        $jobs = $this->jobs((string) file_get_contents(self::WORKFLOWS . '/release.yml'));
        self::assertArrayHasKey('coverage-badge', $jobs, 'the coverage badge is no longer published');
        self::assertStringContainsString('needs.coverage.outputs.lines', $jobs['coverage-badge']);
        self::assertStringNotContainsString('uses:', $jobs['coverage-badge'], 'coverage-badge runs an action');
    }

    /**
     * The released .so is the file the suite ran against: built, loaded, tested and run through phpt in
     * one job, then uploaded - not rebuilt in a job that only checks its version. And without WebKit,
     * which the release says is source-only. The provenance covers the source tarball too.
     */
    public function testTheReleasedSoIsTheBuildTheSuiteRan(): void
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/release.yml');
        $jobs = $this->jobs($yml);
        self::assertArrayHasKey('build', $jobs, 'release.yml has no build job any more');
        self::assertArrayHasKey('publish', $jobs, 'release.yml has no publish job any more');
        $build = $jobs['build'];
        self::assertStringContainsString("GTK4_CONFIGURE_ARGS: ''", $build, 'the shipped .so may carry WebKit');
        // built and hashed before composer installs anything, tested, then uploaded only if unchanged
        $order = ['./ci.sh --only=build', 'sha256sum gtk4.so', 'composer install', './ci.sh --only=load,test,phpt'];
        $at = array_map(static fn(string $step): int|false => strpos($build, $step), $order);
        self::assertNotContains(false, $at, 'the build job lost a step: ' . implode(', ', $order));
        $sorted = $at;
        sort($sorted);
        self::assertSame($sorted, $at, 'the build job runs out of order: ' . implode(', ', $order));
        self::assertStringContainsString('steps.built.outputs.sha256', $build, 'the upload is not the tested file');
        self::assertStringContainsString('cp gtk4.so "dist/$name"', $build);
        self::assertStringContainsString('name: so-php', $build);
        self::assertSame(1, substr_count($yml, 'name: so-php'), 'another job uploads a .so of its own');
        self::assertStringNotContainsString('name: so-php', $jobs['publish']);
        self::assertStringContainsString("needs.build.result == 'success'", $jobs['publish']);

        if (preg_match('/subject-path: \|\n((?: {12}\S.*\n)+)/', $jobs['publish'], $subjects) !== 1) {
            self::fail('release.yml attests nothing');
        }
        foreach (['dist/*.so', 'dist/*.zip', 'dist/*.tar.gz'] as $asset) {
            self::assertStringContainsString($asset, $subjects[1], "$asset carries no build provenance");
        }
        $tarball = strpos($jobs['publish'], '-o "dist/php-gtk4-$relver.tar.gz" HEAD');
        self::assertNotFalse($tarball, 'publish no longer builds the source tarball');
        self::assertLessThan(strpos($jobs['publish'], 'subject-path:'), $tarball, 'the tarball comes after the attest');
    }

    /** @return array<string, string> the jobs of a workflow, name => body */
    private function jobs(string $yml): array
    {
        $jobs = substr($yml, (int) strpos($yml, "\njobs:\n"));
        preg_match_all('/^  ([\w-]+):\n(.*?)(?=^  [\w-]+:\n|\z)/ms', $jobs, $m, PREG_SET_ORDER);

        return array_column($m, 2, 1);
    }

    /** @return list<string> job names without a `${{ }}` expression in them */
    private function literalJobNames(): array
    {
        $names = [];
        foreach (glob(self::WORKFLOWS . '/*.yml') ?: [] as $file) {
            preg_match_all("/^    name: '?(.+?)'?$/m", (string) file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                if (!str_contains($name, '${{')) {
                    $names[] = $name;
                }
            }
        }
        return $names;
    }

    /**
     * The one templated name a required check may stand for: tests.yml runs PHP x
     * threading, and GitHub reports one check per cell. The PHP versions come from the
     * matrix itself, so bumping it here is enough; the release and Windows jobs are never
     * required checks (they are not part of a PR) and are deliberately not expanded.
     *
     * @return list<string>
     */
    private function matrixJobNames(): array
    {
        $yml = (string) file_get_contents(self::WORKFLOWS . '/tests.yml');
        $template = "PHP \${{ matrix.php }}\${{ matrix.ts == 'ts' && ' ZTS' || '' }}";
        self::assertStringContainsString(
            "name: $template",
            $yml,
            'tests.yml job name changed shape - update this expansion and ruleset-main.json with it',
        );
        if (preg_match("/^        php: \[(.+)\]$/m", $yml, $m) !== 1) {
            self::fail('tests.yml: no php matrix to expand the job name with');
        }

        $names = [];
        foreach (explode(',', $m[1]) as $version) {
            $version = trim($version, " '");
            $names[] = "PHP $version";
            $names[] = "PHP $version ZTS";
        }
        return $names;
    }

    /** @return list<string> every status check ruleset-main.json makes required */
    private function requiredContexts(): array
    {
        $ruleset = json_decode(
            (string) file_get_contents(__DIR__ . '/../.github/ruleset-main.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($ruleset);

        $contexts = [];
        /** @var list<array{type: string, parameters?: array{required_status_checks?: list<array{context: string}>}}> $rules */
        $rules = $ruleset['rules'] ?? [];
        foreach ($rules as $rule) {
            foreach ($rule['parameters']['required_status_checks'] ?? [] as $check) {
                $contexts[] = $check['context'];
            }
        }
        self::assertNotSame([], $contexts, 'the ruleset requires no status checks at all');
        return $contexts;
    }
}
