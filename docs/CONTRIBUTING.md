# Contributing

Everything below is enforced by `./ci.sh` and GitHub Actions; this page is the short version of
what those checks expect. `CLAUDE.md` has the rules to know before changing code (it is written for an AI
pair programmer, but it is the same set of rules).

## Setup

```sh
git clone https://github.com/apss-pohl/php-gtk4 && cd php-gtk4
composer install                            # PHPUnit, phpstan, php-cs-fixer
git config core.hooksPath .githooks         # pre-commit = fast QA, pre-push = full ./ci.sh
./ci.sh --only=build                        # see docs/BUILD.md for requirements
./ci.sh                                     # everything green before you start
```

Besides the build requirements (`php8.6-dev`, the PHP the scripts default to, and `libgtk-4-dev` —
docs/BUILD.md; `PHP=php8.5 PHP_CONFIG=/usr/bin/php-config8.5` points them at the 8.5 floor), the
checks need `gir1.2-gtk-4.0` (the `gen` stage regenerates from the installed GIR files, and the
pre-commit hook runs it), `glib-networking` (without a TLS backend `GTlsCertificateTest` fails with
"TLS support is not available") and Node.js with `npx` (`md-lint`).

The hooks are the local gate: `commit-msg` checks the commit message (see below), `pre-commit` runs
the generated-file and stub checks, PHP style (without phpstan),
clang-format and markdownlint in about ten seconds and remembers which tree passed; `pre-push` runs
the rest of `ci.sh` (clang-tidy, phpstan, build, load, tests, phpt) and only repeats the pre-commit
steps if the tree being pushed was never checked (a `--no-verify` commit). Skip once with
`--no-verify` when you know why.

## Hard constraints

- **PHP 8.5+ only**, NTS or ZTS. No compatibility shims for older PHP; use 8.5 features freely.
  Distributions ship NTS, so testing a ZTS build takes a one-off source build into a prefix of
  your own — docs/BUILD.md "Testing a ZTS build locally". Worth it before touching
  `src/core/globals.h` or adding a callback GLib can run on a thread of its own.
- **C++20**, **GTK 4.14+**. API newer than 4.14 is not bound yet (`GTK_FLOOR` in `gen/gir/config.php`); where
  GTK behaves differently between versions, ask at runtime (`gtk_get_minor_version()`). Never GTK 3 APIs.
- **Naming is snake_case, final.** Methods mirror the C API minus the type prefix
  (`gtk_window_set_title` → `set_title`); properties keep GTK's names with underscores. No
  camelCase aliases.
- **Everything PHP-visible lives in the `Gtk4\` namespace**; PHP class name = `Gtk4\<GTypeName>`.
- Zero clang-tidy findings, zero phpstan (level max) findings; CI fails on the first one. There is no
  baseline: a finding is fixed, not suppressed. The exceptions are scoped and named: the one `ignoreErrors`
  entry in `phpstan.neon` (`throws.unusedType` in the stubs' placeholder bodies), a
  `@phpstan-ignore <identifier>` on the one test line it covers, and the `NOLINT` cases CLAUDE.md lists
  (GLib/Zend macro expansions, GLib signatures).

## Definition of done for a new class / method / constant

All four in the same change, or CI rejects it — the detail (what each of these means, the
generator's part in it) is in CLAUDE.md "Definition of done", which is the authority:

1. **Implementation** — generated from GIR for a GObject class (`gen/allowlist.txt`, overrides in
   `gen/overrides/`), hand-written `ZEND_METHOD`s + `src/gtk4.cpp` MINIT registration otherwise.
2. **Tests** — the generated smoke test, plus `tests/<Class>Test.php` for everything beyond it.
3. **Declaration** — the stub (hand-written `src/gtk4.stub.php` or the generated per-namespace one),
   then `./ci.sh --only=gen,stubs --fix`. Never edit generated files.
4. **Example** — `examples/<Class>.php` returning `Demo::page(...)`, listed in `Demo::SECTIONS`.

`EveryClassTest`, `RobustnessTest`, `ExampleTest` and `StubsTest` are generic — they pick up new
classes automatically and must not be edited for one.

## Code rules worth knowing before the first patch

- A PHP `Throwable` must never unwind through GLib frames. Every trampoline ends with
  `phpgtk::report_pending_exception(origin)`; non-signal callbacks go through `src/core/callback.*`.
  `gen/overrides/Gtk.CustomSorter.cpp` is the template.
- Errors raised to PHP use the PHP 8 vocabulary: bad argument → `ValueError`/`TypeError`; wrong
  object state → `LogicException`; the handle itself cannot do it → plain `Error`.
- Every C++ function has a comment block above it. For `ZEND_METHOD`s it is generated from the
  stub; helpers get a hand-written `//` line.
- `// NOLINTNEXTLINE(check) reason` only for findings inside GLib/Zend macro expansions, never a
  trailing `// NOLINT`. Don't reorder includes.
- Markdown wraps at 110 columns, emphasis with `*asterisks*`.
- Read docs/DESIGN.md and `docs/TODO.md` before touching `src/core/`.
- A change to a lifetime mechanism in `src/core/` (refs and holds, owner references, closures, callbacks,
  sources, teardown) extends `tests/scripts/stress.php` in the same PR: it is the only script valgrind
  checks, and the one LSan checks for the runtime. `./ci.sh --only=leaks` runs the whole suite under LSan and
  fails on a leak through `src/`; one GTK makes itself goes to `tests/leaks-known.txt` with its reason.
- A test waits for something to happen with `GtkTestCase::pumpUntil()`, never with a `sleep`, a fixed
  pause or a count of main-loop iterations. Running a few iterations to drain work that is already queued
  (an idle) is no wait.

## Running the checks

```sh
./ci.sh --fix                              # apply every auto-fix (format, cs, stubs, md-lint)
./ci.sh --skip=cpp-lint,php-qa             # fast edit-build-test loop
./ci.sh --only=test --filter WidgetTest    # one test class
./tests/run.sh --filter 'ErrorTest::testNullRemovesHandler$'
GTK4_TEST_GL=1 ./tests/run.sh              # the suite on GTK's GL renderer (Mesa llvmpipe), like CI's gl job
./ci.sh --only=phpt                        # php-src run-tests.php over tests/phpt (stderr, fatals, exit codes)
./ci.sh --only=asan --filter X             # sanitizer run of one class
./ci.sh --with=asan,leaks,coverage,valgrind  # what CI runs in total
```

A segfault shows up as PHPUnit dying mid-run; bisect with `--filter 'Class::method$'`. GLib's own
`CRITICAL`/`WARNING` messages are PHP errors (`gtk4.diagnostics`), so the test that provokes one
fails with its text and a passing run says nothing on stderr. The default `warning` reports a
`CRITICAL` as an `E_WARNING` at the PHP line that caused it; `-d gtk4.diagnostics=fatal` makes it
an `E_ERROR` that stops at the first one, and `-d gtk4.diagnostics=stderr` gives GLib's raw output
— both useful when chasing one.

The two expensive stages only do the work that is needed: clang-tidy skips every file it already
linted at that exact content (`.ci/tidy-ok`; a header change relints everything, `GTK4_LINT_ALL=1`
forces a full pass) and the build is incremental. `./ci.sh` on a tree with no C++ change is around
half a minute; the same run pays ~200 s of clang-tidy and ~50 s of compiling when you touch a
header, which is the work, not overhead. `pre-push` therefore runs the whole thing —
`GTK4_PREPUSH=fast git push` drops `build,load,test,phpt` if you are in a hurry, and CI still runs
them on the PR.

## What CI runs on a pull request

Required are the checks `.github/ruleset-main.json` lists.

| Workflow | Job | Required | Checks |
| -------- | --- | -------- | ------ |
| `cpp-lint.yml` | C++ static analysis | yes | `gen`, `stubs`, `cpp-lint` with clang 20; also runs on `main`, to keep the clang-tidy cache warm |
| `php-qa.yml` | Commit messages, PHP QA | yes | PR title and commits, php-cs-fixer, phpstan, markdownlint |
| `tests.yml` | PHP 8.5, PHP 8.6 | yes | build, suite and phpt on GTK 4.14; ZTS as well when `src/core/`, `src/php_gtk4.h`, `src/classes.h` or `config.m4` changed (not required) |
| `tests.yml` | Valgrind / ASan / UBSan / LSan | yes | memory errors and leaks in the suite, built with WebKit (`asan`, `leaks`); valgrind on `tests/scripts/stress.php` without it |
| `tests.yml` | WebKitGTK build & tests | no | the uninstrumented build with the `WebKit*`, `JSC*` and `Soup*` classes: suite, phpt, `WebKitWebViewTest` on GL |
| `tests.yml` | GL renderer | no | the suite on GTK's GL renderer, which applications use; the other runs draw with cairo, except that the WebKit job repeats `WebKitWebViewTest` on GL |
| `tests.yml` | Newer GTK (Debian 13) | no | the same checks on GTK 4.18: later deprecations, version workarounds |
| `windows.yml` | Windows | no | build and suite, NTS and ZTS, only for changes its `paths:` list names, and weekly |
| `gtk-drift.yml` | Newest GTK (Arch Linux) | no | weekly, and when the workflow itself changes: build, suite and phpt on the newest stable GTK |

A check `ci.sh` cannot run on your machine (the `gen` stage on another GTK or clang-format, clang-tidy without
the WebKit headers) is a visible skip there and a failure in CI. A new pkg-config module in `config.m4` goes
into the package list of every workflow that builds. What runs on `main` is in `docs/RELEASING.md` "Gating".

## Debugging

Xdebug works on the PHP side of an example, breakpoints inside signal handlers and GLib callbacks
included — the call stack then shows your closure above `GtkApplication::run()`. Install
`php8.6-xdebug` and the [PHP Debug](https://marketplace.visualstudio.com/items?itemName=xdebug.php-debug)
extension (`.vscode/extensions.json` recommends it); how `xdebug.mode` is set in `php.ini` does not
matter, the launch configuration decides.

`.vscode/launch.json` has seven ready configurations, each of which also carries a `windows`
block, so the same entry is the start point on either system. On Windows it launches `php.exe`
directly — with `-dextension=` pointing at the DLL `nmake` wrote and the gvsbuild `bin\` prepended
to `PATH` — rather than `bin\php-gtk4.cmd`: the debug extension spawns without a shell, and Node
refuses a `.cmd` there (`spawn EINVAL`, the CVE-2024-27980 fix). That launcher is only `PATH` +
`-dextension` on Windows anyway, so nothing is lost; the *tasks* still call it, because a task runs
in a shell. The php.exe and GTK paths are this workspace's — change them there when yours differ.
Xdebug itself is a separate install on Windows: without it the entries still *run* the application,
they just stop at no breakpoint.

The three **Example:** configurations also set `GTK_DEBUG=interactive`, so the GTK inspector opens
with the page (and `Ctrl+Shift+D` works). On Windows GTK notes that it could not open a separate
display connection for it and is "using default display for GtkInspector; expect some spillover" —
expected, and a notice rather than a critical.

Nothing sets `GSK_RENDERER`, deliberately: GTK then realizes the best renderer it can — the GL one
where the GPU driver supports it, `GskCairoRenderer` otherwise — and is silent about the fallback.
A stale `GSK_RENDERER=gl` or `GDK_GL=always` in the environment (a GTK 3 habit) forces the attempt
and turns that fallback into a warning per window, e.g. `Failed to realize renderer 'GskGLRenderer'
… OpenGL requires Direct Composition` on Windows. Clear it where VS Code inherits it — a launch
configuration cannot, since the adapter merges `env` over `process.env` and JSON cannot say "unset".

| Configuration | Runs |
| ------------- | ---- |
| **Example: the open file's page** | `examples/demo.php <the open file's class>` — F5 in `examples/GtkCssProvider.php` debugs that page |
| **Example: pick a class** | the same, asking for the class name |
| **Example: the whole demo application** | `examples/demo.php` |
| **Application: Notes** | `examples/notes/notes.php` — the one example that is a program, not a page |
| **Script: the open PHP file** | `${file}` — a scratch script, `tests/scripts/stress.php` |
| **PHPUnit: one filtered test** | `vendor/bin/phpunit --filter <what you type>` |
| **Listen for Xdebug** | nothing; waits for a process you start yourself |

An example file *describes* a page and runs nothing, so debugging one means running `demo.php` with
its class name — which is what those configurations do for you.

From a terminal, with the "Listen for Xdebug" configuration started:

```sh
bin/php-gtk4-debug examples/demo.php GtkBox     # bin/php-gtk4 + Xdebug pointed at port 9003
XDEBUG_PORT=9004 bin/php-gtk4-debug script.php  # when something else owns 9003
```

Two things to know:

- Nothing rebuilds the extension for you — run the **php-gtk4: build extension** task
  (Ctrl+Shift+B) after touching `src/`, or you are stepping through PHP that calls a stale
  `./gtk4.so`.
- Debug a *filtered* test, never the whole suite: under Xdebug the process segfaults at request
  shutdown after `ReflectionMethod::invoke()` on internal methods (`RobustnessTest`,
  `EveryClassTest`), after the results are printed. That is why `tests/run.sh` sets
  `XDEBUG_MODE=off`; it is not our bug and not worth chasing.

## Commit messages

**[Conventional Commits](https://www.conventionalcommits.org) are mandatory**, because they *are*
the release notes: `bin/release-notes` groups them by type into the body of every release
(`docs/RELEASING.md`). A wrong type is a wrong section in the next release.

```text
<type>[(scope)][!]: <subject>

<body>
```

```sh
git commit -m 'feat(css): GtkCssProvider and the display it attaches to'
git commit -m 'fix: GdkTexture keeps a private constructor'
git commit -m 'refactor(core)!: wrap() returns the nearest registered class'   # ! = breaking
```

| Type | For | Release section |
| ---- | --- | --------------- |
| `feat` | a new class, method, constant — anything a user can call | Features |
| `fix` | wrong behaviour, a crash, a leak | Fixes |
| `perf` | same behaviour, less time or memory | Performance |
| `refactor` | internal shape only | Refactoring |
| `docs` | `*.md`, docblocks, `examples/` prose | Documentation |
| `test` | `tests/`, `tests/phpt/`, the stress script | Tests |
| `build` | `config.m4`, `config.w32`, `composer.json`, dependencies | Build & CI |
| `ci` | `ci.sh`, `.github/`, the hooks | Build & CI |
| `chore` | releases, housekeeping (`chore(release): 0.2.0`) | Chores |
| `style` | formatting only, no behaviour | Chores |
| `revert` | undoing a commit | Chores |

The scope is optional and lower-case — a class (`css`, `core`, `gen`) or a file. A breaking change
is `!` before the colon, or a `BREAKING CHANGE:` footer; either one lifts the commit into the
release's first section. The subject is not capitalisation-checked (it usually starts with an
identifier), must not end in a period, and the whole header stays under 100 characters.

Three places enforce it, all running the same `bin/commit-lint`:

```sh
git commit -m 'wip'                  # rejected by .githooks/commit-msg, before you leave the editor
./ci.sh --only=commits               # the commits this branch has not pushed yet
COMMIT_LINT_RANGE=main..HEAD ./ci.sh --only=commits    # any range
bin/release-notes                    # what the next release body will say
```

CI checks the **PR title** as well, because `main` takes squash merges and the title becomes the
commit message then. `git commit --fixup` is fine locally; autosquash it away (`git rebase -i
--autosquash`) before pushing, or CI rejects the branch.

## Reporting a bug

Issues go through the forms in `.github/ISSUE_TEMPLATE` — blank issues are disabled. The bug form
asks for the things nobody can reconstruct afterwards: `Gtk4\VERSION` / `BUILD_INFO` / `FEATURES`,
`php -v`, `pkg-config --modversion gtk4`, the OS, the display server (X11, Wayland, headless — GTK
behaves differently per backend), how the extension was installed, and a **single-file script** that
reproduces it. `ci.sh` and the test suite are the same tools you would use to answer such a report,
so a bug that reproduces in a `tests/` case is the most useful shape of all.

## Pull requests

- Branch from `main`; one topic per PR. `pre-push` has already run `./ci.sh` when you push.
- The PR title is a Conventional Commit too — a squash merge makes it the commit on `main`.
- Add a line under `## [Unreleased]` in `CHANGELOG.md` for anything user-visible.
- Don't bump `VERSION` in a feature PR — that is the release trigger (`docs/RELEASING.md`).
- Renovate (`.github/renovate.json5`) handles composer, npm, actions, pip and the hash-pinned downloads;
  don't bundle those. `./update-deps.sh` reports what it cannot see (the Windows
  devel packs in `PHP_DEVEL_PACKS`, the vendored `gen/gen_stub.php`).
- Windows: the build is `config.w32` (PHP SDK + gvsbuild GTK, see the Windows section of `docs/BUILD.md`).
  Nothing under `src/` may become platform-specific except `pin_module()` and the channel constructor in
  `GLib::io_add_watch()`; anything that touches `config.m4` (sources, defines, features) needs the same change
  in `config.w32`. The hardening flags are the exception (GCC/Clang only; MSVC's defaults cover Windows):
  `config.m4` sets them for every build but the sanitizer and coverage variants, and `ci.sh --only=build`
  checks the module.
- WebKit (`--enable-gtk4-webkit`): the `WebKit*`/`JSC*`/`Soup*` classes are generated like the rest, from GIR
  files `libwebkitgtk-6.0-dev` installs (which the `gen` stage therefore needs), into `src/WebKit/`,
  `src/JavaScriptCore/` and `src/Soup/` - the three namespaces `CONDITIONAL_NAMESPACES` in
  `gen/gir/config.php` gates. Their tests skip themselves in a build without the flag (`tests/Features.php`).
  `./ci.sh` enables WebKit for you wherever the headers are installed, so the local suite covers them by
  default; run the other build as well when touching them (`GTK4_CONFIGURE_ARGS= ./ci.sh --only=build,test`,
  an empty value forcing it off).
