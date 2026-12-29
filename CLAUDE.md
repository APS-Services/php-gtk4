# CLAUDE.md

The rules to know before changing code in this repository. The why is in `docs/DESIGN.md` (read it and
`docs/TODO.md` before touching `src/core/`), the generator in `gen/README.md`, building in `docs/BUILD.md`,
the workflow in `docs/CONTRIBUTING.md`, releases in `docs/RELEASING.md`. Keep this file to rules that still
hold: history and rationale go there.

php-gtk4 is a PHP extension in C++20 against the native Zend API, built with `phpize`/`config.m4`. Most
classes are generated from GObject-Introspection (`gen/gir.php`), the runtime in `src/core/` is hand-written.
The module is called **`gtk4`** in `config.m4`, `config.w32`, `src/gtk4.cpp` and `gtk4.ini`.

## Hard constraints

- **CLI only.** Web SAPIs are no target; under any SAPI but `cli`/`phpdbg` the module stays inactive.
- **PHP 8.5+**, no shims for older PHP. The scripts default to 8.6; 8.5 is the floor and only CI checks it, so
  an API or syntax new in 8.6 passes locally and fails there.
- **C++20** (GCC 11+, Clang 14+).
- **GTK 4.14+, never GTK 3 APIs, nothing GIR marks deprecated.** The generator skips API newer than
  `GTK_FLOOR` (`gen/gir/config.php`); don't call it by hand either. Where GTK *behaves* differently between
  versions, ask at runtime (`gtk_get_minor_version()`, as `gen/overrides/Gsk.TextNode.get_color.cpp` does):
  a `.so` runs on newer GTKs than the one it was built on, so a compile-time check answers the wrong question.
- **Linux first, Windows through `config.w32`.** What changes in `config.m4` (defines, features, source
  directories) changes in `config.w32` too; the hardening flags are the exception. Platform-specific code in
  `src/` is only `pin_module()` (`src/gtk4.cpp`) and the channel constructor in `GLib::io_add_watch()`.
  No header under `src/` may equal a GLib/GTK header path case-insensitively (`HeaderNamesTest`). A GTK bug
  `src/` cannot work around on Windows is a patch in `.github/gtk-patches/` (docs/BUILD.md "Patched GTK on
  Windows").
- **WebKitGTK is optional and Linux-only** (`--enable-gtk4-webkit`). No hand-written file outside
  `src/WebKit/`, `src/JavaScriptCore/` and `src/Soup/` may include a WebKit, JSC or libsoup header. A new
  conditional namespace goes into `CONDITIONAL_NAMESPACES` (`gen/gir/config.php`), `config.m4`, `config.w32`,
  `ci.sh` and `tests/Features.php` (`FeatureGateTest`).
- **php-gtk3 and gtk4 never in one process**: both libraries export the same C symbols. Run scripts with
  `bin/php-gtk4 script.php` (filters gtk3 out, takes `./gtk4.so`; `GTK4_SO=gtk4` for the installed one).

## Generated files

**Never edit them; change the input, regenerate, commit both together.** CI fails on a diff.

| Generated | From | With |
| --- | --- | --- |
| `src/<Ns>/*.cpp` with a `GENERATED` header, `src/<Ns>/<Ns>.stub.php`, `src/gen_*`, `tests/Generated/`, `gen/report.md`, `docs/INVENTORY.md`, status column of `docs/GTK3-MAP.md` | `gen/allowlist.txt`, `gen/skip.txt`, `gen/overrides/`, `gen/gir/config.php`, … | `./ci.sh --only=gen --fix` |
| `*_arginfo.h`, `stubs/gtk4.php`, the comment block above every `ZEND_METHOD` | the `*.stub.php` files | `./ci.sh --only=stubs --fix` |

Hand code lives in four places: `gen/overrides/` (a whole method, a `.pre`/`.post` hook, a class prelude),
`gen/skip.txt` (what is not exposed, each line with its reason), `gen/handwritten.txt` with the class in
`src/gtk4.stub.php`, and the registration of non-GObject types in `src/classes.h` and `src/gtk4.cpp`.
`src/core/` holds no `ZEND_METHOD`s. The `gen` stage needs GTK 4.14's GIR and clang-format 20; on another
machine it is skipped visibly, in CI that is a failure.

`gen/gen_stub.php` is vendored from php-src; its local changes stay inside `// php-gtk4 begin`/`end` fences
(`update-deps.sh` compares the rest with php-src). The IDE stub gives every method a dummy body, never `{}`:
`unset()` the parameters, a placeholder return for non-void (`StubsTest`).

## Build

```sh
./ci.sh --only=build                       # phpize + configure + make -> ./gtk4.so, compile_commands.json
GTK4_CONFIGURE_ARGS= ./ci.sh --only=build  # without WebKit; unset = with it where the headers are installed
```

- **Never run `phpize --clean`** (deletes `tests/*.php`) **or `make clean`** (deletes every `.so`/`.o` below
  the tree, nested worktrees included). `bin/clean-build` removes this checkout's build products only.
- Re-run `phpize` after editing `config.m4`; `ci.sh` does it.
- `Gtk4\BUILD_INFO`'s commit comes from `build_revision.h` (`Makefile.frag`, every make; Windows:
  `config.w32` at configure time); only `src/build_info.cpp` includes it.
- `VERSION` is the only version and the only release trigger: don't bump it in a feature change, never create
  a tag or a release by hand.
- A new pkg-config module in `config.m4` goes into the package list of every workflow that builds.

## Lint, QA, build, test — `./ci.sh`

One script with the stages of GitHub Actions; `./ci.sh --help` lists stages, options and environment.

```sh
./ci.sh --fix                           # apply formatter, stub and Markdown fixes
./ci.sh --skip=cpp-lint,php-qa          # fast edit-build-test loop
./ci.sh --only=test --filter SignalTest # one test class; tests/run.sh takes phpunit arguments directly
./ci.sh --only=asan --filter X          # sanitizer run of one class
PHPT_TESTS=tests/phpt/x.phpt ./ci.sh --only=phpt
```

- clang-tidy, phpstan (level max) and php-cs-fixer have **no backlog: every finding fails**.
  There is no PHPStan baseline. PHPStan reads `stubs/gtk4.php`, so a wrong stub type shows in the
  tests that use it.
- `// NOLINTNEXTLINE(check) reason` (or `NOLINTBEGIN`/`NOLINTEND`) only for findings inside GLib/Zend macro
  expansions and for GLib signatures we cannot change; never a trailing `// NOLINT`, which clang-format moves.
- Markdown wraps at 110 columns, emphasis is `*asterisks*`. PHP keeps to 120 columns.
- Commits and PR titles are Conventional Commits (`bin/commit-lint`): they are the release notes. A change a
  user notices gets a line under `[Unreleased]` in `CHANGELOG.md`.

## Definition of done for a new element

A new class, method or constant ships with **all four** in the same change:

1. **Implementation**: generated (`gen/README.md` "Adding a class"), or a `ZEND_METHOD(Gtk4_Class, name)` plus
   registration in `src/gtk4.cpp` MINIT. Register parents first, and pass the `*_TYPE_*` macro, never a type
   looked up by name: GTK registers its GTypes lazily.
2. **Tests**: the generated smoke test, plus a hand-written `tests/<Class>Test.php` for everything beyond
   round-tripping. Every hand-written method is exercised at least once, its error path included.
3. **Declaration** in the stub: typed signature, docblock, `@property` tags; then regenerate.
4. **`examples/<Class>.php`**: returns `Demo::page(...)`, runs nothing itself, is listed in `Demo::SECTIONS`
   (`examples/bootstrap.php`) and *shows* what the class does. The `$win` it gets is the application's own
   window: never veto its `close-request`, make it modal or destroy it; create one instead. When the class
   changes how an application is written, use it in `examples/notes/` too.

### The declared type is a promise the engine does not keep

PHP verifies neither return nor property types of an *internal* class, and PHPStan believes the stub. So:

- **Return an instance of what you declared.** `wrap()` answers with the nearest registered *class*; when that
  misses the declared interface, bind the missing class in `gen/allowlist.txt`, never weaken the signature
  (`TypeDeclarationTest`).
- **Convert at the boundary, do not coerce.** Everything crossing PHP → C goes through the checks in
  `src/php_gtk4.h`: `check_utf8` (valid UTF-8, no NUL; not for `GBytes` or a `filename`, which are bytes),
  `check_range<T>`, `check_flags`, `check_enum_member`, `check_domain*` (a bound GTK only asserts,
  `PARAM_DOMAINS`), `absolute_filename` (PHP's cwd, not the process's), `css_bytes` (a stylesheet or a
  serialized render node as text; what GTK loads from a file itself is unchecked, SECURITY.md). The generator
  emits all but the last, **a hand-written method must not forget them**; a method that takes such text is
  hand-written for `css_bytes`. A property write converts like the setter's parameter (`core/marshal`).
- **A value PHP can build must not end the process.** Unbounded recursion, a state or argument GLib asserts:
  guard it (a table in `gen/gir/config.php`, else `gen/overrides/`) or refuse the member (`gen/skip.txt`).
  `emit()` refuses by `EMIT_GUARDS`. `RobustnessTest` and `SequenceSweepTest` sweep for such values,
  `ArgumentGuardTest` pins single cases.

Errors raised to PHP, by what went wrong:

| Wrong | Thrown |
| --- | --- |
| an argument | `ValueError`/`TypeError`/`ArgumentCountError` in the positional form (`zend_argument_*_error`), so the message names the parameter |
| the object's state for this call | `LogicException` |
| the handle: dead or disposed (as `$this` and as an argument), not constructible, not cloneable; a failed GTK precondition without a `GError` | plain `Error` |
| a `GError` | `Gtk4\GError` (`throw_gerror()`) |

## Runtime rules (`src/core/`, overrides, trampolines)

Each prevents a crash. The header of the named module explains it.

- **A PHP throwable never unwinds through GLib frames.** Every trampoline into PHP ends with
  `report_pending_exception(origin)` (`core/error`); `exit()` travels the same way. A vfunc or interface
  property thunk entered with a Throwable pending sets it aside for the call (`set_aside_exception()`/`put_back_exception()`).
  Once the script is over no PHP frame is left to return to: `enter_script_end()` (`core/teardown`) provides one.
  An engine fatal (a bailout) would longjmp across them: C calls PHP only through `call_php()` (`core/error`),
  which catches it and goes on as the exit it stands for. What else of a trampoline runs PHP (a `__destruct()`,
  an error handler) is counted in `GTK4_G(calls_from_c)`, through `set_aside_exception()`/`put_back_exception()`,
  `callback_invoke()` or `closure_marshal()`, so RSHUTDOWN survives only a bailout out of PHP it called itself
  (`survive_bailouts()`).
- **Every entry from GLib into PHP asks `on_request_thread()` first** and calls `refuse_foreign_thread()` off
  it: GLib calls some handlers on a worker thread, where Zend is not usable. Ask before wrapping arguments.
  Releasing is an entry too: a type GLib's workers reference all the time is an `object_threaded_type()`, and
  what a worker drops last otherwise (a `GTask`) is released on the main loop (`on_toggle()`, `core/object`).
- **Non-signal callables go through `core/callback`.** Never release a callable in a destroy notify:
  `callback_free()` parks it, `callback_drain()` releases it where no GTK frame is above. Template:
  `gen/overrides/Gtk.CustomSorter.cpp`. A callable's answer to GTK is checked, not coerced: a filter's through
  `callback_answer_bool()`, a compare's through `callback_answer_order()`.
- **What GTK iterates while a callback runs must not change.** Such a trampoline holds a `BusyRun` from its
  first line, a changing method asks `callback_allows_change()` (`ITERATED_BY_CALLBACKS`, `ITERATING_VFUNCS`).
- **A model PHP answers for is counted with `model_count()`** (`core/model`), not `g_*_model_get_n_items()`:
  the thunks take any other question for GTK's and hold the next `items-changed` to that count.
- **A callable C keeps (signal closure, GLib source, `notified`-scope callback) is tracked in
  `core/teardown`**, so RSHUTDOWN releases it while Zend is alive. The trampoline of an `async` one frees it
  after its one call.
- **Ownership:** `attach_new()` for what a constructor made, `attach()` for a `GtkRoot`, `wrap_new()` for
  `transfer full` results and what a static factory made (floating), `wrap()` for the rest (gen/README.md
  "Constructor ownership rule"). A result pointing back into its owner without a reference holds the owner's
  *handle*: `RETURNS_HOLD_SELF`, `RETURNS_OWNED_BY_SELF`, `BOXED_OWNERS`; never a reference between the
  GObjects, which is a cycle in C.
- **GLib messages are recorded, not reported, where they arrive** (`core/diagnostics`): no PHP and no
  `zend_error()` inside the log writer. php-gtk4's own reports go through `diagnostic()`.
- **Per-request state lives in the module globals** (`GTK4_G(x)`, `src/core/globals.h`), never in a plain
  static: ZTS builds are supported. Statics are for what is process-wide: registries filled in MINIT, or data
  behind a mutex or an atomic. GTK stays single-threaded: what drives the loop calls `assert_gui_thread()`.
- **A changed lifetime mechanism** (refs, holds, closures, callbacks, sources, teardown) extends
  `tests/scripts/stress.php` in the same change: it is the leak check for the runtime (the `leaks` stage
  checks the methods the suite calls). `tests/lsan.supp` and `tests/valgrind.supp` hold third-party symbols
  only; `tests/leaks-known.txt` names what GTK leaks behind one call, each with its reason.
- `G_TYPE_POINTER` is unsupported on purpose. Five places lean on engine internals, the `Fiber::suspend()`
  guard (`core/mainloop`) among them: re-check them on every PHP minor (docs/DESIGN.md).

## Conventions

- **Names are snake_case, final:** the C name without its type prefix (`gtk_window_set_title` → `set_title`),
  properties with underscores, vfuncs as `vfunc_<name>()`. No camelCase aliases; the exceptions are enum cases
  (`GtkAlign::Center`) and `GError::getDomain()`.
- Everything PHP-visible is `Gtk4\<GTypeName>`. Signals are `connect(string $signal, callable $handler)`, no
  user data.
- Every C++ function has a comment block directly above it: generated for a `ZEND_METHOD` (edit the stub), a
  hand-written `//` line otherwise.
- `src/core/*.cpp` defines inside `namespace phpgtk {}`, class files say `using namespace phpgtk;`. File-local
  helpers go into an anonymous namespace. Own header first, don't reorder includes.
- A method shared by an interface's implementors is written once on the interface and tagged
  `@implementation-alias Gtk4\<Interface>::m` in the stub.

## Tests

PHPUnit (`tests/*.php`) is the primary harness. `tests/phpt/` is only for what needs a process of its own and
its output: `fatal` diagnostics, uncaught fatals, RSHUTDOWN output, `--INI--`/`--ENV--` startup
(`tests/phpt/README.md`). A case whose assertion is how the process ends runs a `tests/scripts/` child.

- Run through `tests/run.sh`, never `php -n`: it filters gtk3 and gives the suite Xvfb with the **X11
  backend** (GTK 4.14's Wayland backend corrupts the heap), a private session bus, private XDG directories and
  `XDEBUG_MODE=off` (under Xdebug the whole suite ends in a segfault; debug one filtered test). Never start a
  `GTestDBus` in the suite: GTK holds the session bus, so it is bypassed and stalls 30 s. A D-Bus call to an
  object this process exports must be asynchronous.
- A test that touches GTK extends `GtkTestCase`: `window()`/`ownWindow()` are destroyed in `tearDown()`, and
  **a toplevel left behind fails the test**. Wait with `pumpUntil()`, never with a `sleep` or a count of
  iterations; `pumpFor()` is for waits about time itself. `opaque()` passes wrong arguments past PHPStan.
- **A GLib `CRITICAL` fails the test that caused it: fix the boundary.** One provoked on purpose is declared
  with `expectsGtkCritical($substring)`. `tests/robustness-criticals.txt` (`tests/README-robustness-pin.md`)
  and `tests/sequence-crashes.txt` (its header) are review surfaces, not suppression files.
- `EveryClassTest`, `RobustnessTest`, `TypeDeclarationTest` and `ExampleTest` are generic: don't edit them for
  one class. A class `new` cannot build gets a branch in `tests/GtkInstances.php`, or a reason in its
  `UNREACHABLE`.
- A smoke round-trip GTK does not honour goes to `gen/smoke-skip.txt`; a default instance that writes into the
  user's profile gets a factory in `SMOKE_FACTORIES`.
- A test of an optional feature calls `Features::requires('webkit')`. Run both builds when touching one.
- `Gtk::testing_*` are compiled into every build for tests that need C-side state; not supported API.
- A segfault shows as PHPUnit dying mid-run: isolate it with `--filter 'Class::method$'`.
- `DocsTest` checks the paths in backticks in the docs that end in an extension or a `/`; `bin/` scripts it
  does not see.
