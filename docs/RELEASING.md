
# Releasing

`VERSION` at the repo root is the single source of truth. One line, and the only thing a human edits to
change what the project calls itself:

```text
0.1.0-dev
```

The `-dev` suffix is the whole state machine. It says "this branch is developing *toward* 0.1.0" — which is
what makes a pre-release from an arbitrary merge meaningful; a pre-release has to be a candidate *for* a named
version, and without the suffix the file would name the version already shipped.

| `VERSION` | every merge into `main` publishes |
| --------- | --------------------------------- |
| `0.2.0-dev` | a dev build, **`v0.2.0-rc.<run>`**, as a pre-release |
| `0.2.0` | the real release **`v0.2.0`** — once; later merges are a no-op until someone bumps again |

`.github/workflows/release.yml` reads the file and decides. Nothing else *triggers* a release: no tag pushes,
no manual `gh release create`, no magic word in a commit. Bumping the file *is* the release action. (Commit
messages do shape what a release *says* — see "What a release body says" below.)

## Cutting a release

```sh
$EDITOR VERSION                      # 0.2.0-dev -> 0.2.0
$EDITOR CHANGELOG.md                 # move Unreleased under '## [0.2.0] - YYYY-MM-DD'
./update-deps.sh                     # Windows devel packs, vendored gen_stub.php behind?
# Windows GTK pin: take Renovate's open gvsbuild PR, if there is one? (docs/BUILD.md)
./ci.sh --with=asan,coverage,valgrind   # fast feedback; release.yml runs these itself before publishing
```

Open that as a `chore(release): 0.2.0` PR — the title is the squashed commit, so it follows the commit
convention like every other one. Merging it tags, builds, and publishes. Then immediately open the
follow-up: `VERSION` → `0.3.0-dev`, a fresh `## [Unreleased]` — so the
tree never sits in the state where merges publish nothing.

## What a release body says

Two halves, in this order:

1. The `## [0.2.0]` section of `CHANGELOG.md`, **verbatim**. The workflow *fails* if it is missing —
   deliberately: the prose is the one part of a release that cannot be reconstructed from git. A dev
   build has no such section and gets the "development build, not a release" note instead.
2. `### Changes since v0.1.0` — every commit since the previous release, grouped by
   [Conventional Commit](https://www.conventionalcommits.org) type (`bin/release-notes`). That is why
   the format is mandatory and enforced on every commit and every PR title
   (`docs/CONTRIBUTING.md` "Commit messages"): a wrong type puts a change in the wrong section, and
   a subject written for nobody is what the release then says.

```sh
bin/release-notes                 # since the newest tag - what the next dev build will list
bin/release-notes --stable        # since the newest real release, skipping the v*-rc.* dev tags
bin/release-notes v0.1.0          # since that tag
```

A real release measures itself from the previous *real* release (`--stable`), a dev build from the
tag before it, so consecutive dev builds each list only what they added. Breaking changes (`!` or a
`BREAKING CHANGE:` footer) come first; anything whose subject is not conventional is kept under
"Other" rather than dropped — the notes never hide a commit.

## Version consistency

`VERSION` has no mirrors. `configure` (`config.m4`, `config.w32` on Windows) reads it into `PHP_GTK4_VERSION`
in `config.h`, which is `phpversion('gtk4')`, and `const VERSION` in `src/gtk4.stub.php` takes the same
define through `@cvalue` (`Gtk4\VERSION`; the IDE stub shows `''`, like `BUILD_INFO`). What checks it:

- `configure` refuses a `VERSION` that is not `X.Y.Z` or `X.Y.Z-dev`, so a malformed one cannot be built.
- `phpversion('gtk4')`, `Gtk4\VERSION` and `./VERSION` must agree; a binary configured before the last bump
  does not. `./ci.sh --only=build` reconfigures when `VERSION` differs from the last configure; a hand build
  needs `./configure` again.
- `ExtensionTest::testConstantsAreNamespaced()` asserts the same three from inside the test suite.
- The release workflow re-checks each `.so` it is about to upload against `VERSION` before publishing it -
  the same file its `build` job just ran the test suite and phpt against.

Nothing accepts a version from a command line or an environment variable. There is exactly one input.

## Dev builds

Every merge into `main` gets its own immutable pre-release, tagged `v<version>-rc.<run>` — the version
file with its `-dev` suffix swapped for `-rc`, plus GitHub's monotonic run number:

```text
v0.2.0-rc.7   v0.2.0-rc.11   v0.2.0-rc.14   …
```

The tag has to be a version **Composer** can parse, not merely valid SemVer: PIE resolves versions from
Packagist, and Packagist skips any tag Composer rejects. The first scheme, `v0.2.0-dev.7`, was exactly that
case — Composer accepts `-dev` only as a bare suffix, so `0.2.0-dev.7` is an "Invalid version string", none
of those builds ever appeared on Packagist, and `pie install` could not see them. `0.2.0-rc.7` normalizes to
`0.2.0.0-RC7` (stability `RC`) and sorts the way you want under both rule sets: `0.2.0-rc.7` <
`0.2.0-rc.11` < `0.2.0`. `PiePackageTest` replays the workflow's tag expression against Composer's own
parser. Run numbers skip whenever a run does not publish; gaps are fine, collisions would not be.

`rc` here means "a build of `main` on its way to that version", not a hand-picked release candidate: every
merge produces one. `VERSION` keeps its `-dev` suffix — that is the state machine above — and the module
reports it unchanged.

**The newest five pre-releases stay downloadable.** After every publish the workflow deletes the rest, tags
included (`KEEP_PRERELEASES` in `release.yml`). The rule is uniform and does not care which version a
pre-release belongs to, so publishing a real release does not wipe the dev builds — it is simply one more
thing newer than them, and there are still five to fall back to. Deleting a release does not affect anyone
who already downloaded it.

Nothing is ever overwritten: a tag, once published, keeps pointing at the commit it was built from, and its
assets are the ones built from that commit. The cost is that there is no fixed "latest dev build" URL —
GitHub only serves `/releases/latest` for real releases. Find the newest with:

```sh
gh release list --limit 5 --json tagName,isPrerelease --jq '[.[]|select(.isPrerelease)][0].tagName'
```

A dev build's assets carry `-rc.<run>` in their filenames while the module itself reports the plain
`0.2.0-dev` — two dev builds are different files and must not collide in a downloads folder, but the version
the binary reports still comes from `VERSION` and nowhere else. `Gtk4\BUILD_INFO` (`src/build_info.cpp`)
carries the git hash, so a build identifies its exact commit from the inside. That holds for a build without
a `.git` too - the source tarball and the GitHub zipball PIE installs from - because `.git-commit` is marked
`export-subst` in `.gitattributes`: `git archive` (which is what GitHub serves) replaces its `$Format:%h$`
placeholder with the commit, and the build reads the file before asking git: `Makefile.frag` on every
`make` (it writes `build_revision.h` when the commit changed, so an incremental build recompiles
`src/build_info.cpp` alone), `config.w32` at configure time.

### Installing a dev build with PIE

A plain `pie install php-gtk4/php-gtk4` still installs the newest real release: PIE's minimum stability is
`stable` unless the constraint says otherwise. A dev build has to be asked for, by exact version or with a
stability flag:

```sh
pie install php-gtk4/php-gtk4:0.4.0-rc.14      # exactly that build
pie install "php-gtk4/php-gtk4:^0.4@RC"        # the newest 0.4 dev build, or 0.4.0 once it is out
```

Linux only: PIE builds it from source, the same as a release. On Windows PIE never builds, and a dev build
ships no Windows zips (see "Gating"), so there is nothing for it to take. Packagist follows the pruning
above: once a dev build is deleted its version is gone, and a `pie.json` pinned to it stops resolving. Pin a
dev build to try something out, not for anything that has to install again next month.

## Artifacts

Every release, dev builds included, carries:

```text
php-gtk4-0.2.0.tar.gz                                     # source dist - what PIE builds on Linux
gtk4-0.2.0-php8.5-nts-x86_64-linux-gnu-ubuntu24.04.so
gtk4-0.2.0-php8.6-nts-x86_64-linux-gnu-ubuntu24.04.so
php_gtk4-0.2.0-8.5-nts-vs17-x86_64.zip                    # Windows, one per PHP x thread model
php_gtk4-0.2.0-8.5-ts-vs17-x86_64.zip
php_gtk4-0.2.0-8.6-nts-vs18-x86_64.zip                    # 8.6: Visual Studio 2026
php_gtk4-0.2.0-8.6-ts-vs18-x86_64.zip
SHA256SUMS
```

A dev build is the Linux half of that set, with `0.2.0-rc.7` in place of `0.2.0` — no Windows zips (see
"Gating").

A `.so` is not portable the way a phar or a manylinux wheel is: it is bound to the PHP `ZEND_MODULE_API`
number, the thread-safety mode, the C++ ABI, glibc, and the GTK 4 soname it linked against. So the filename
carries that whole identity, and the release body says out loud that these are a convenience — the source is
the supported path. Built on `ubuntu-24.04`, the GTK 4.14 floor CI already targets: the binaries run there and
newer, not older.

**WebKit and ZTS are source-only on Linux.** Each `.so` is NTS and built without `--enable-gtk4-webkit`
(`Gtk4\FEATURES` says `webkit=no`; the workflow refuses to upload one that says otherwise): that is the
configuration every pull request's NTS cells test, and the `build` job builds it once, runs the PHPUnit
suite and phpt against exactly that file, and uploads it - no second build between the test and the asset.
It hashes the file before `composer install` brings in the suite's dependencies and uploads it only if the
hash still matches, so third-party code in that job cannot swap what gets attested.
`verify` tests the wider build with WebKit on the same commit. A WebKit or ZTS module comes from the source
tarball or PIE (`pie install php-gtk4/php-gtk4 --enable-gtk4-webkit`).

The Windows assets are zips rather than bare dlls because that is what PIE downloads, and their names are
not decoration: PIE builds the name it looks for out of the extension name and the package version
(`php_<extension>-<version>-<php>-<ts|nts>-<compiler>-<arch>.zip`, lower case, holding a `.dll` of the same
name at the archive root). `PiePackageTest` pins the workflow to that shape. Both thread models ship,
because PIE never builds on Windows — an unpublished one is an install that finds nothing. They still need
a gvsbuild GTK 4 tree's `bin\` on `PATH` (docs/BUILD.md "Windows").

Tags are created by the workflow and therefore cannot carry a maintainer's GPG signature.
`actions/attest-build-provenance` on the source tarball, the `.so` files and the zips is the replacement —
verifiable with `gh attestation verify <file> --repo apss-pohl/php-gtk4`, and it attests the artifacts people
actually build from and run rather than the commit.

## Shipping

Two packages come out of this one repository, and neither is a second source of truth.

| Package | Registry | Installed with |
| ------- | -------- | -------------- |
| `php-gtk4/php-gtk4` | Packagist, from the root `composer.json` | `pie install php-gtk4/php-gtk4` |
| `php-gtk4/stubs` | Packagist, from the mirror below | `composer require --dev php-gtk4/stubs` |

The root `composer.json` is both the development manifest (`require-dev`, `scripts`, `autoload-dev` — all
of which a consumer ignores) and the published package: `"type": "php-ext"` plus a `php-ext` block is what
makes [PIE](https://github.com/php/pie) able to install it. `extension-name` is spelled out because PIE
would otherwise derive `php-gtk4` from the package name, and the module is `gtk4`. `configure-options`
is what lets `pie install php-gtk4/php-gtk4 --enable-gtk4-webkit` work.

On Linux and macOS PIE runs `phpize && ./configure && make && make install` against the Composer dist, so
whoever installs needs the build tools *and* the GTK 4 development headers — PIE does not install system
dependencies, and `config.m4` refuses anything below GTK 4.14 with a message that says so. On Windows PIE
does not build at all: it takes one of the release zips above.

## The stubs package

`stubs/` is also a Composer package, `php-gtk4/stubs`, so a project can `composer require --dev` the
IDE/PHPStan stub instead of pointing its editor at a checkout. Composer cannot install a subdirectory of a
repository, so the package has a repository of its own, `apss-pohl/php-gtk4-stubs`, that nobody edits: the
`publish-stubs` job in `release.yml` runs on every publish of `apss-pohl/php-gtk4`, copies `stubs/gtk4.php`,
`stubs/composer.json`, `stubs/extension.neon`, `stubs/README.md`, `LICENSE`, `THIRD-PARTY-NOTICES.md` and
`LICENSES/PHP-3.01.txt` into a checkout of it, and `.github/scripts/publish-stubs` commits, tags it with the
same `vX.Y.Z` and pushes main and the tag together. The notices go with it because `gtk4.php` is mostly GTK's
own documentation and says so (`DocsTest::testTheStubsPackageShipsTheThirdPartyNotices` pins the list).
Packagist follows the tags, so the stub version always equals the extension version. Dev builds are published
too, as `vX.Y.Z-rc.<run>`, so a project on `pie install php-gtk4/php-gtk4:X.Y.Z-rc.<run>` can
`composer require --dev php-gtk4/stubs:X.Y.Z-rc.<run>` and type-check against exactly that build. They are
pruned with the pre-releases: the job passes the extension's `v*` tags, as the `publish` job's prune left
them, to the script, which deletes every dev-build tag in the stubs repository that is not among them. So the
two keep the same builds even when a failed run is re-run after newer ones - it keeps its run number, and the
prune goes by release date. A tag missing from that list (`publish` has just created it) fails the job before
anything is pushed or deleted: the list is wrong, or the job was re-run on its own after newer builds pruned
the pre-release. Packagist drops a version with its tag, so a lock file pinned to an old dev build stops
installing once it is pruned, exactly as `pie install` does for the extension. An API that did not change
since the previous build gets no new commit: the tag goes on the commit that already holds those files. The
script is safe to re-run after a failed run: a tag that exists with the same files is kept, one with other
files fails the job, and a tag is never moved (`tests/PublishStubsTest.php`). Only `apss-pohl/php-gtk4` runs
the job: a fork's run numbers are its own, and its tags would collide with upstream's in the one stubs
repository.

The job needs one secret, `STUBS_DEPLOY_KEY`: the private half of a deploy key with write access on the stubs
repository (`ssh-keygen -t ed25519`, public key under that repository's *Deploy keys* with *Allow write
access*, private key as an Actions secret here). Without it the job fails, so a release whose stubs
were not published does not look green.
The package is deliberately without an `autoload` section - the extension defines every class, loading the
stub next to it would redeclare them all - and ships `extension.neon` (`scanFiles`) under `extra.phpstan` so
`phpstan/extension-installer` registers it.

## Gating

`release.yml` runs `./ci.sh` in full (PHP 8.5 and 8.6, ubuntu-24.04) and publishes nothing until it has
passed, rather than keying off the result of `tests.yml`. That re-runs work the PR already did, and costs ~10
minutes per merge. It buys a release job that cannot publish a broken artifact because of a `workflow_run`
race, which at this stage is the better half of the trade. `concurrency: release-main` with
`cancel-in-progress: false` serialises two merges landing back to back — which also keeps the prune step from
racing itself. The gate does not depend on there being anything to publish: `verify` runs on every merge,
`coverage` whenever it passed, also while `VERSION` names a version already released (`WorkflowsTest`).

Because that gate exists, `tests.yml`, `php-qa.yml` and `windows.yml` run on pull requests only: the commit
being merged is the one the pull request just validated, and this job validates it again on `main`. Leaving
`push: [main]` on them meant every merge paid for the same work three times over — a measured 132–146 Linux
and 52 Windows minutes, of which about two thirds was repetition. `cpp-lint.yml` is the exception and still
runs on `main`: a workflow run may read its own branch's caches and the *default* branch's, so a lint on main
is what keeps every pull request's clang-tidy cache warm. Its own `verify` here skips `cpp-lint` for the same
reason — clang-tidy does not depend on the PHP version, so this matrix used to run it twice per merge, each
time cold, which since the WebKit namespaces arrived no longer fits in the job's 30-minute budget.

A real release is gated on more than a dev build, because a dev pre-release is not what anybody
installs: `verify` adds the ZTS cells (the only run on `main` that exercises the thread model the extension
claims to support), a `release-gate` job runs the sanitizers and valgrind, and the Windows builds run the
PHPUnit suite against the very dll that ships. `publish` waits for all of them and for the coverage floor.
Those first two are what "Cutting a release" above asks the maintainer to run locally: the local run is for
fast feedback, and this is what makes forgetting it harmless rather than a shipped regression.

Only two jobs hold a token that can write to the repository: `publish` and `coverage-badge`. Neither runs
`composer install` or anything from `vendor/` (`WorkflowsTest` holds every workflow to that): the `coverage`
job, which needs PHPUnit and its dependencies, measures read-only and hands its one number to
`coverage-badge`, which checks its shape and pushes the badge.

**A README badge may only come from a workflow that runs on `main`** (`WorkflowsTest`).
`badge.svg?branch=main` shows that workflow's newest run on main, so a pull-request-only workflow freezes its
badge at whatever it last said there: `php-qa.yml` and `tests.yml` claimed "passing" while the release run on
main was failing. The coverage badge reads `coverage.json` from the orphan `badges` branch and is rewritten
after every push to main whose `verify` passed, also when the coverage misses the floor.

The Windows assets are built for real releases only. They are what `pie install` puts on a Windows machine,
and four Windows jobs per merge, billed at nearly twice the Linux rate, would be most of what a dev build
costs. So a dev build installs through PIE on Linux, where PIE builds from source, and not on Windows.
`windows.yml` is what says whether Windows still compiles at all, on the pull requests that touch anything
it depends on and once a week regardless.

Branch protection on `main` should require the checks `.github/ruleset-main.json` lists (by the job names in
`.github/workflows/`), with squash merges — one merge is one commit is one dev build. A required check must
come from a workflow that always starts: a `paths:` filter on one would mean it never runs for a change
outside those paths, never reports, and the pull request waits for a check that cannot arrive. That is why
`cpp-lint.yml` is not filtered and leans on its cache instead, and why `windows.yml` — which is filtered — is
not a required check. `WorkflowsTest` holds both ends of that to each other.

The same reasoning moved two checks off every push. `gcov` runs once per merge here rather than on every push,
because what matters is the floor (`COVERAGE_MIN_LINES`), not a number per commit. The ZTS cells in
`tests.yml` run when `src/core/`, `src/php_gtk4.h`, `src/classes.h` or `config.m4` changed - ZTS is there to
catch per-request state put in a plain static instead of the module globals, so that is the change that can
break it - and unconditionally before a release. Both are safe to make conditional only because neither is a
required status check; the `changes` job always includes NTS, which is.

## Not covered yet

Publishing to PECL. `pie install php-gtk4/php-gtk4` works (see "Shipping"), and PECL is a separate
registration with its own review; whether it is worth having both is a 1.0 question.
