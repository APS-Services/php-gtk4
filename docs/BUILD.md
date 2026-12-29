# Building php-gtk4

php-gtk4 is a standard `phpize` extension: `config.m4` generates `configure`, `make` produces
`gtk4.so`. There is no other build system. `ci.sh` and `buildall.sh` are wrappers around exactly
that flow.

## Requirements

| What | Linux (primary target; Windows below) |
| --- | --- |
| PHP | **8.5 or newer**, NTS or ZTS. `php8.5-dev` for `phpize`/`php-config`. `config.m4` refuses < 8.5. |
| GTK | **4.14 or newer** — `libgtk-4-dev` (pulls GLib ≥ 2.76, cairo-gobject). Ubuntu 24.04 is the CI floor. |
| Compiler | GCC 11+ or Clang 14+ (`-std=c++20`). |
| `ci.sh` | `gir1.2-gtk-4.0` (the GIR files the default `gen` stage and the pre-commit hook regenerate from), Node.js/`npx` (`md-lint`, markdownlint-cli2), `jq` (`update-deps.sh`). |
| Optional | `libwebkitgtk-6.0-dev` (`--enable-gtk4-webkit`; the `gen` stage needs it in any case, for `WebKit-6.0.gir`), `xvfb`, `glib-networking` (a TLS backend, or `GTlsCertificate` answers "TLS support is not available" and `GTlsCertificateTest` fails), `valgrind`, `gcovr`, clang-tidy/format 20 for the QA stages. |

Debian/Ubuntu in one line:

```sh
sudo apt install php8.5-dev libgtk-4-dev build-essential pkg-config xvfb glib-networking
sudo apt install gir1.2-gtk-4.0 nodejs npm jq      # ./ci.sh gen + md-lint stages, update-deps.sh
```

## Build

```sh
phpize8.5
./configure --with-php-config=/usr/bin/php-config8.5
make -j"$(nproc)"                         # -> modules/gtk4.so
sudo make install                         # copies it into PHP's extension dir
```

Or let the scripts do it:

```sh
./ci.sh --only=build     # phpize + configure + make, then copies modules/gtk4.so to ./gtk4.so
./buildall.sh            # build + install for every enabled version in its table (sudo for the install)
ONLY=8.5 ./buildall.sh   # one specific version, even if disabled in the table
WITH_WEBKIT=1 ./buildall.sh
```

`./gtk4.so` in the repo root is what `bin/php-gtk4`, `tests/run.sh` and every `ci.sh` stage use.
Build metadata is readable as `Gtk4\BUILD_INFO` / `Gtk4\FEATURES`: date and enabled features are set at
configure time, the git hash on every `make` (`Makefile.frag`, docs/RELEASING.md).

### Configure options

| Option | Effect |
| --- | --- |
| `--enable-gtk4-webkit` | Adds `webkitgtk-6.0` to the pkg-config set and compiles the `WebKit*`, `JSC*` and `Soup*` classes (`src/WebKit/`, `src/JavaScriptCore/`, `src/Soup/`); `Gtk4\FEATURES` then says `webkit=yes`. Without it those three directories are left out of the build and the classes do not exist. |
| `--enable-gtk4-sanitize` | ASan + UBSan (+ LSan) instrumented build; `ci.sh --only=asan` builds it as `gtk4-asan.so`. |
| `--enable-gtk4-coverage` | gcov instrumentation; `ci.sh --only=coverage` builds `gtk4-cov.so` and renders HTML with gcovr. |

Variants rebuild in place; `ci.sh` cleans with `bin/clean-build`, which keeps the finished `.so` files.

Every build but the sanitizer and coverage variants is hardened, whatever the compiler's defaults:
`-fstack-protector-strong`, `-D_FORTIFY_SOURCE=3` (2 on a compiler older than GCC 12 or Clang 9; no effect
against a debug PHP, whose `phpize` builds without optimization) and full RELRO (`-Wl,-z,relro,-z,now`), set
in `config.m4`; `ci.sh --only=build` fails when the module lacks full RELRO or the stack protector. On
Windows MSVC's defaults apply (`/GS`, ASLR, DEP).

### Rules that bite

- **Editing `config.m4` requires re-running `phpize`** — `configure` is generated from it. `ci.sh`
  does that on every build.
- **Never run `phpize --clean`**: it deletes `tests/*.php` (php-src assumes `.phpt` tests live
  there). Nor `make clean`: phpize's recipe removes every `*.so` and object file under the tree,
  including those of git worktrees nested in the checkout. `bin/clean-build` removes only this
  checkout's build products.
- **`VERSION` is the single source of truth.** `configure` turns it into `PHP_GTK4_VERSION` (what
  `phpversion('gtk4')` and `Gtk4\VERSION` report) and refuses one that is not `X.Y.Z` or `X.Y.Z-dev`.
- **Generated files are committed and checked**: `src/gtk4_arginfo.h` and `stubs/gtk4.php` come
  from `src/gtk4.stub.php` via `./ci.sh --only=stubs --fix`. Never edit them by hand.
- `./ci.sh --only=build` also writes `compile_commands.json` for clangd (from `make -Bn`, so
  `bear` is not needed); `.vscode/settings.json` points clangd at it.

## Running what you built

```sh
bin/php-gtk4 script.php                    # prefers ./gtk4.so, filters php-gtk3 out of the ini scan dir
GTK4_SO=gtk4 bin/php-gtk4 script.php       # force the installed extension
php8.5 -n -dextension=./gtk4.so script.php # no ini at all
bin/php-gtk4 examples/demo.php             # the demo application (every class, one page each)
```

php-gtk3 and php-gtk4 must never be loaded in one process — libgtk-3 and libgtk-4 export the same C
symbols and the first library loaded wins. `buildall.sh` therefore installs `gtk4.ini` without
enabling it. See "Coexisting with php-gtk3" in the README.

## Verifying the build

```sh
./ci.sh                                   # every default stage: commits, gen, stubs, lint, QA, build, load, test, phpt
./ci.sh --only=load                       # does the .so load (ExtensionTest checks its version)
./ci.sh --only=test --filter SignalTest   # PHPUnit under Xvfb (tests/run.sh)
./ci.sh --with=asan,leaks,coverage,valgrind  # the extra stages CI runs on top
```

`ci.sh --help` lists every stage and flag; what CI runs is in `docs/CONTRIBUTING.md`. Tests need a display:
`tests/run.sh` wraps `xvfb-run` and pins `GDK_BACKEND=x11` (GTK 4.14's Wayland backend corrupts the heap under
the suite's window churn).

## Threads and ZTS

Two separate questions hide behind "thread safe":

**Building against a ZTS PHP** works. Every piece of per-request state (exception handler and mode,
the parked Throwable, running-loop stack, tracked closures/sources/callables, live `PhpValue`
instances) lives in the module globals struct in `src/core/globals.h`, accessed through `GTK4_G()`
— one copy per thread under ZTS, one in total under NTS. The GType ↔ class registries are filled
once in MINIT and read-only afterwards, so they are shared. CI builds and tests NTS and ZTS for
every supported PHP on Linux and Windows (`tests.yml`, `windows.yml`); the release binaries stay NTS.

### Testing a ZTS build locally

Distributions ship NTS only, so a ZTS interpreter has to be built once — into a prefix of your
own, so nothing system-wide changes and no `sudo` is needed:

```sh
cd /path/to/php-src            # a PHP >= 8.5 source tree
./configure --prefix="$HOME/.local/php-8.5-zts" --enable-zts \
    --disable-cgi --without-pear --with-zlib \
    --enable-mbstring --enable-tokenizer --with-libxml --enable-dom \
    --enable-xmlwriter --enable-xmlreader --enable-simplexml --enable-phar
make clean && make -j"$(nproc)" && make install
```

Neither the extension list nor `make clean` is optional. `tests/run.sh` runs PHPUnit through
`bin/php-gtk4` rather than `php -n` (see "Running the tests"), so dom/mbstring/tokenizer/xmlwriter
have to be in the interpreter, and the PNG fixtures the tests build need `zlib` — CI's images
bundle it, a source build does not enable it by default. `make clean` matters when the tree was
configured NTS before: ZTS turns on `ZEND_MAX_EXECUTION_TIMERS` and stale objects link against
symbols that were not compiled (`undefined reference to zend_max_execution_timer_init`).

A source build loads no `php.ini` at all, and PHP's *built-in* defaults are not the ones a
distribution ships — `zend.exception_ignore_args` is `0` rather than `1`, so an exception's stack
trace keeps its arguments alive and tests that assert an object is freed will fail. Install one:

```sh
cp php.ini-production "$HOME/.local/php-8.5-zts/lib/php.ini"
```

Then point `ci.sh` at it — `PHPIZE` is derived from `PHP_CONFIG`:

```sh
PHP="$HOME/.local/php-8.5-zts/bin/php" PHP_CONFIG="$HOME/.local/php-8.5-zts/bin/php-config" \
    ./ci.sh --only=build,load,test
```

Worth doing before pushing anything that touches `src/core/globals.h` or that GLib/GTK can call
back on a thread of its own: `GTK4_G()` resolves through per-thread storage under ZTS, so a
callback that runs on one of GTK's worker threads reads globals that do not exist there. A
`GLogWriterFunc` that recorded into the module globals segfaulted exactly this way — NTS has a
single globals block and never noticed, and the sanitizer and valgrind stages did not either.
`ours()` in `src/core/diagnostics.cpp` is the guard for that case: the log writer touches the module globals
only on the thread that claimed them at RINIT.

**Using GTK from more than one thread** does not work, and that is GTK's rule, not ours: every
`gtk_*` call must come from the thread that owns the default `GMainContext` — the one that ran
`Gtk::init()`. The extension records that thread and `Gtk::init()`, `GtkApplication::run()`,
`GMainLoop::run()` and `GLib::main_context_iteration()` throw `Error` when called from another
one. Consequences:

- *Several threads each opening windows* — not possible. No lock on our side can make it correct;
  the same holds for PyGObject, gtk-rs and every other binding. (php-gtk4 is a **CLI** extension:
  desktop applications run with `php script.php`; web SAPIs are not a target.)
- *One GUI thread plus PHP worker threads* — the useful shape, and the standard GTK pattern: workers
  never touch widgets and post results to the GUI thread with `GLib::idle_add()`. What is still
  missing for that is a thread-safe way to hand a callable from one PHP thread to the GUI thread's
  context (a `parallel`-style channel or a `GLib::invoke_on_main()`); tracked in `docs/TODO.md`.

## Windows

**Status: builds through PHP's own Windows build system** — `config.w32` is the counterpart of
`config.m4`, driven by the PHP SDK (`phpize.bat` → `configure` → `nmake`), with GTK 4 from
[gvsbuild](https://github.com/wingtk/gvsbuild). The output is `php_gtk4.dll`. There is no IDE
project and there will be none (php-gtk3 had one; see docs/DESIGN.md and `docs/TODO.md`). CI builds and
tests it for PHP 8.5 and 8.6, NTS and ZTS (`.github/workflows/windows.yml` — the same matrix as
Linux; 8.5 on `windows-2022`, 8.6 on `windows-2025-vs2026`), and every release ships one
`php_gtk4-<ver>-<X.Y>-<nts|ts>-<vs17|vs18>-x86_64.zip` per supported PHP and thread model, the name PIE
looks for.

### Why gvsbuild

Windows PHP is built with MSVC (VS17 for 8.5, VS18 for 8.6, see
<https://windows.php.net/downloads/php-sdk/deps/series/>). gvsbuild builds GTK with the same
compiler, so the extension, PHP and GTK share one CRT and one `malloc` — no MinGW/MSVC boundary to
crash at. It also ships `pkgconf` and the `.pc` files, which is what `config.w32` reads the include
and library lists from, so the flag list never has to be maintained by hand.

### Requirements

| What | Windows |
| --- | --- |
| Visual Studio | 2022 for PHP 8.5, 2026 for PHP 8.6 (Community is fine), workload *Desktop development with C++*. The series must match the PHP build (VS17, VS18): `php.exe` refuses a module built for another series (the module build id names it) or linked with a newer MSVC than its core. |
| PHP | `php.exe` 8.5+ from <https://windows.php.net/download/> (NTS or TS) **and** the matching *Development package* (`php-devel-pack-<ver>[-nts]-Win32-vs17-x64.zip`, `-vs18-` for 8.6): headers, `php8.lib`, `phpize.bat`. |
| PHP SDK | [php-sdk-binary-tools](https://github.com/php/php-sdk-binary-tools) (`git clone`); it provides the `phpsdk-vs17-x64.bat` (`-vs18-` for PHP 8.6) shell in which everything below runs. |
| GTK 4 | A gvsbuild tree: `<root>\include\gtk-4.0`, `<root>\lib\*.lib`, `<root>\lib\pkgconfig`, `<root>\bin\*.dll`. |
| Composer | for the test suite only. |

Getting the GTK tree, either way gives the same layout:

```powershell
# (a) prebuilt: the GTK4_Gvsbuild_<ver>_x64.zip asset of a gvsbuild release (~300 MB), unpacked to C:\gtk
Expand-Archive GTK4_Gvsbuild_2026.12.0_x64.zip -DestinationPath C:\gtk

# (b) from source (an hour or more; needs Python + the tools gvsbuild's README lists)
py -m pip install --user gvsbuild
gvsbuild build gtk4          # -> C:\gtk-build\gtk\x64\release
```

### Build

In a `phpsdk-vs17-x64.bat` (8.5) or `phpsdk-vs18-x64.bat` (8.6) shell, with the devel pack's
directory (the one containing `phpize.bat`) on `PATH`, from the repo root:

```bat
phpize
configure --with-gtk4=C:\gtk        # or set GTK4_ROOT=C:\gtk; default C:\gtk-build\gtk\x64\release
nmake                               # -> x64\Release\php_gtk4.dll (Release_TS for a TS PHP)
```

`config.w32` does what `config.m4` does: refuses PHP < 8.5, defines the version from
`VERSION`, bakes git hash/date into `Gtk4\BUILD_INFO` at configure time (from `.git-commit` in a source
archive, from git in a checkout - docs/RELEASING.md; on Linux `Makefile.frag` reads the hash on every
`make`), compiles every `src/**/*.cpp` with
`/std:c++20 /EHsc`, and takes the include/library flags from `<root>\bin\pkgconf.exe`
(`--define-prefix`, so the tree may live anywhere) — falling back to the known gvsbuild layout when
`pkgconf` is missing. `--enable-gtk4-webkit` is refused and `src\WebKit`, `src\JavaScriptCore`, `src\Soup` are
left out of the sources (WebKitGTK is Linux-only; WebView2 is the plan).

### Running what you built

`php_gtk4.dll` links against `gtk-4-1.dll` and friends, so `<root>\bin` must be on `PATH` (or its
DLLs next to `php.exe`); GTK finds its `share\` tree (schemas, icons) relative to them.

```bat
bin\php-gtk4 examples\demo.php           :: PATH=<GTK4_ROOT>\bin + -dextension=x64\Release\php_gtk4.dll
set GTK4_ROOT=C:\gtk                     :: where the DLLs are (default C:\gtk-build\gtk\x64\release)
set GTK4_DLL=x64\Release_TS\php_gtk4.dll :: which build (default: whatever is under x64\)
tests\run --filter SignalTest            :: PHPUnit on the real desktop (no Xvfb on Windows)
```

`bin/php-gtk4.cmd` and `tests/run.cmd` are the Windows counterparts of `bin/php-gtk4` and
`tests/run.sh`. There is no php-gtk3 to filter out and no display to fake, so they are only
`PATH` + `-dextension`; `tests/run.cmd` sets `GSK_RENDERER=cairo`, `GTK_A11Y=test` and
`XDEBUG_MODE=off` like the Linux runner does.

Those two are defaults, not overrides: a `GSK_RENDERER` or `GDK_GL` already in the environment
wins. A shell that carries `GSK_RENDERER=gl` from other GTK work makes the whole suite fail with
`Failed to realize renderer 'GskGLRenderer' ... OpenGL requires Direct Composition` - one GLib
CRITICAL per windowed test, and `GtkTestCase` fails a test on any of them. Clear it before
running, and note that `GDK_DISABLE=gl` is not the cure: GTK then complains just as loudly that
OpenGL was disabled that way.

### The pinned GTK version (`GVSBUILD_VERSION`)

Linux CI takes GTK from apt; Windows CI has no package manager and downloads gvsbuild's prebuilt
`GTK4_Gvsbuild_<ver>_x64.zip` instead, pinned to one gvsbuild release by `GVSBUILD_VERSION` in
`.github/workflows/windows-build.yml` — the one reusable Windows recipe that both `windows.yml` (CI)
and the `build-windows` job of `release.yml` call (the pin is also the cache key, so the 300 MB zip is
fetched once per version). The Windows build
stays on that GTK until the number is bumped. Renovate (`.github/renovate.json5`, the Renovate GitHub
App) opens that PR: it moves `GVSBUILD_VERSION`, `GVSBUILD_SHA256` and `GVSBUILD_REF` together, the
hash taken from the same zip of the new release, and the PR runs the Windows build before it is merged.
It does the same for `PHP_SDK_REF`, the commit of a php-sdk-binary-tools tag (the tag itself is the
comment behind it: a tag can be moved).

The PHP devel pack each minor and thread model builds against is pinned the same way, by version and
SHA256, in `PHP_DEVEL_PACKS` next to them. PHP keeps the ABI within a minor, so a pinned pack keeps
building for the newer patch releases setup-php installs, and moving it is a choice rather than a fix.
Renovate has no datasource for windows.php.net: `./update-deps.sh --only=phpdevel` reports a newer pack
with the hash windows.php.net lists for it, and the line is changed by hand.

The archive is pinned twice: `GVSBUILD_VERSION` names it and `GVSBUILD_SHA256` says what it must
contain. A GitHub release asset can be replaced by its owner and the workflow caches the unpacked
tree, so the hash is verified before unpacking and the cached tree carries a stamp that is checked
again on a cache hit. Read the hash for a version from the API:

```sh
gh api repos/wingtk/gvsbuild/releases/tags/2026.12.0 --jq '.assets[] | select(.name | test("GTK4")) | .digest'
```

To move to a newer GTK on Windows: pick a release from <https://github.com/wingtk/gvsbuild/releases>,
set `GVSBUILD_VERSION`, `GVSBUILD_SHA256` and `GVSBUILD_REF` (the tag's commit, from
`git ls-remote https://github.com/wingtk/gvsbuild refs/tags/<ver>`) in `windows-build.yml`
(`WorkflowsTest` fails if a caller carries its own pin), push, and let `windows.yml` prove it. Do it
when a newer GTK is needed or when a release is cut (it is on the checklist in `docs/RELEASING.md`), not
on a schedule; an old pin is not a failure. Never below the 4.14 floor — `config.w32` checks
`gtk4 >= 4.14` (through pkgconf, or `gtkversion.h` on the fallback path).

### Patched GTK on Windows

Some GTK bugs crash a process before php-gtk4's code can do anything about them. Their fixes are
patches to GTK itself, in `.github/gtk-patches/`, and `bin/build-gtk-windows.ps1` rebuilds gvsbuild's
`gtk-4-1.dll` with them. It takes everything else from gvsbuild's recipe at `GVSBUILD_VERSION`
(`gvsbuild/projects/gtk.py`, read at `GVSBUILD_REF`, the commit of that tag, which Renovate moves with
the version): the GTK version and the hash of its tarball, gvsbuild's own patches,
which go first, and its meson options. It builds against the headers and import libraries of the
gvsbuild tree, with gvsbuild's build type (`debugoptimized`, so GTK keeps its cast checks and
assertions), and only that one DLL. A missing library fails the build (`--wrap-mode=nofallback`)
instead of being built from GTK's own copy. `windows-build.yml` builds it
once per Visual Studio series, gvsbuild pin, patch set and script (an Actions cache), puts it into the
tree before the extension is built and tested, and a release publishes the build of the first
`build-windows` cell, the lowest PHP's Visual Studio (2022 today), as `gtk-4-1-gvsbuild-<ver>-x86_64.zip`:
a DLL from a newer MSVC needs a Visual C++ runtime as new as it.
Its exports are gvsbuild's, so an extension built against either DLL runs with both.

A new gvsbuild needs each patch looked at: the script stops when one no longer applies, and a patch
whose fix GTK has taken is deleted. By hand (Visual Studio with the C++ tools, Python 3 and Git for
Windows; meson and ninja go into a virtual environment, pinned by version and hash in
`bin/build-gtk-windows-requirements.txt`):

```powershell
bin\build-gtk-windows.ps1 -GtkRoot C:\gtk -GvsbuildVersion 2026.12.0 `
  -GvsbuildCommit 9c5bf707fba325fc4c8b25eebcacc19a825c7730 -Out C:\gtk-patched\gtk-4-1.dll
```

| Patch | Fixes |
| --- | --- |
| `0001-gdk-win32-no-null-tsf-sink.patch` | Without Windows' text services (TSF), as in the session of a service such as a self-hosted CI runner, GDK keeps no input-locale sink and dereferenced that NULL when GtkSettings reads `gtk-im-module` for a new display: `Gtk::init()` crashed the process (`gdkwin32misc.c:393` in GTK 4.22.4, unchanged in GTK's main). A desktop session has TSF and was never affected. |
| `0002-gdk-win32-no-blur-behind-without-composition.patch` | Without desktop composition, as in the same session, every new surface asked DWM for blur-behind anyway: `DwmEnableBlurBehindWindow` failed with `DWM_E_COMPOSITIONDISABLED` (0x80263001) and GDK warned once per window (`gdksurface-win32.c:230` in GTK 4.22.4, unchanged in GTK's main), which an application that treats warnings as errors stops at. GDK now skips blur-behind when `DwmIsCompositionEnabled()` answers FALSE, as it already did when the call failed. A desktop session has composition (always, since Windows 8). |
| `0003-gdk-win32-popup-without-monitor.patch` | Without a monitor, as in the same session, the display's monitor list is empty: `gdk_win32_surface_layout_popup()` fell back to the primary monitor, item 0 of that empty list, and read the work area of NULL, so `GtkPopover::popup()` (and every popup surface: a `GtkDropDown`'s list, a menu) ended the process with an access violation (`gdksurface-win32.c:999` in GTK 4.22.4, unchanged in GTK's main). The primary monitor is now NULL when there is none, and the popup is laid out against its parent surface. A session with a monitor was never affected. |

When GTK has taken the last patch, the patched GTK goes as a whole, in one change: the patch files
with `.github/gtk-patches/`, `bin/build-gtk-windows.ps1` and its requirements file (and their entries
in `windows.yml`'s `paths:`), and the `pip_requirements` and `GVSBUILD_REF` entries in
`.github/renovate.json5`; in `windows-build.yml` `GVSBUILD_REF`, the `publish-gtk` input and the steps
"Cache the patched GTK",
"Build the patched GTK", "Save the patched GTK to the cache" and "Use the patched GTK", and the
`publish-gtk` copy in "Stage the dll under its artifact name"; in `release.yml` the `publish-gtk` cell of
`build-windows`, the `gtk-4-1-gvsbuild-*` count and loop in "Zip the Windows builds the way PIE looks for
them" and the `gtk-4-1-gvsbuild-*-x86_64.zip` paragraph of the release notes; `CLAUDE.md`'s sentence on
it; and this section. PHP_8.6_GTK's
`update-bundle.ps1` takes `gtk-4-1.dll` from php-gtk4's release in its step 6 and throws when the zip is
missing: that step goes before the first release without it (PHP_8.6_GTK's `BUILD.md` says which lines).

### What is Linux-only

- `ci.sh` and all of its stages (clang-tidy, sanitizers, coverage, valgrind, `run-tests.php` over
  `tests/phpt`). Lint on Linux/WSL, build on Windows. `tests/phpt` asserts stderr text from GLib
  and needs Xvfb; it is not run on Windows.
- `--enable-gtk4-webkit`, and with it every `WebKit*`/`JSC*`/`Soup*` class.
- `bin/php-gtk4`'s php-gtk3 filtering — not needed, there is no php-gtk3 for Windows PHP 8.

### Platform-specific code

Two places in `src/` are platform-specific: `GLib::io_add_watch()` in `src/GLib/GLib.cpp`, which makes the
`GIOChannel` with GLib's Win32 socket constructor on Windows, where a `SOCKET` is not a C file descriptor, and
`pin_module()` in `src/gtk4.cpp`, which keeps the extension and libgtk-4 mapped after PHP unloads it —
`dlopen(RTLD_NODELETE)` on Linux, `GetModuleHandleEx(GET_MODULE_HANDLE_EX_FLAG_PIN)` on Windows. Keep it that
way: GTK's API is identical on both, so new bindings never need an `#ifdef`. WebView on Windows will follow
php-gtk3's `_Unix.cpp` / `_Windows.cpp` split when it arrives.

WSL2 with Ubuntu 24.04 remains the way to run the full `ci.sh` on a Windows machine: it is exactly
the CI environment, and WSLg provides the display.

## Releases

Bumping `VERSION` on `main` is the only release trigger — `release.yml` builds one `.so` per
supported PHP, one Windows zip per PHP and thread model, and publishes them. Never tag by hand.
The extension is a PIE package (`pie install php-gtk4/php-gtk4`, root `composer.json`) and the
stubs a Composer one; details in `docs/RELEASING.md` "Shipping".
