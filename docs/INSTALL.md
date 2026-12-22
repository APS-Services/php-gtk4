# Installing php-gtk4

php-gtk4 is a PHP extension that binds GTK 4. It is a **CLI** extension: desktop applications are
started with `php script.php` — web SAPIs (FPM, Apache, CGI) are not a target.

There are three ways to get it, on both platforms:

| Route | When |
| --- | --- |
| **[PIE](https://github.com/php/pie)**: `pie install php-gtk4/php-gtk4` | The short path. Builds from source on Linux, downloads the prebuilt DLL on Windows. |
| **Prebuilt binary** from the [releases page](https://github.com/apss-pohl/php-gtk4/releases) | Your PHP matches one of the published builds exactly, and you would rather place the file yourself. |
| **Build from source** | Everything else — a different distribution, a newer GTK, or you want to hack on the extension. |

PIE is the PHP Foundation's extension installer; it needs PHP 8.1+ to run and can install into any
PHP 8.5+ you point it at. It does *not* install system dependencies: on Linux the GTK 4 development
headers below have to be there first, because PIE builds the extension the same way you would.

```sh
pie install php-gtk4/php-gtk4                          # the extension
pie install php-gtk4/php-gtk4 --enable-gtk4-webkit     # ...with the WebKit classes (Linux)
composer require --dev php-gtk4/stubs                  # IDE and PHPStan stubs for the Gtk4\ namespace
```

The stubs are a separate Composer package and are declarations only — the extension defines the
classes, so the package is never autoloaded. It is what makes an editor and PHPStan understand
`Gtk4\` without pointing them at a checkout.

Every merge into `main` also publishes a development build, tagged `vX.Y.Z-rc.<run>` on the
[releases page](https://github.com/apss-pohl/php-gtk4/releases). PIE installs one only when asked, and on
Linux only — dev builds ship no Windows binaries:

```sh
pie install php-gtk4/php-gtk4:0.4.0-rc.14              # that exact build
pie install "php-gtk4/php-gtk4:^0.4@RC"                # the newest 0.4 dev build, or 0.4.0 once released
```

Only the newest five dev builds are kept; [RELEASING.md](RELEASING.md) "Dev builds" has the details.

The prebuilt binaries are **not portable**: each one is bound to a PHP version, NTS, and (on Linux)
the C++ ABI, glibc and GTK 4 soname it was built against — the filename spells all of it out. When
in doubt, build from source; it is one `phpize && ./configure && make` away and always correct.

This document covers installing and enabling the extension. The full build reference — configure
options, the sanitizer/coverage variants, the CI stages — is [BUILD.md](BUILD.md).

## Requirements

| What | Linux | Windows |
| --- | --- | --- |
| PHP | 8.5 or newer, CLI, NTS or ZTS | 8.5 or newer, CLI, x64, NTS or TS |
| GTK | 4.14 or newer (runtime: `libgtk-4-1`) | 4.14 or newer from [gvsbuild](https://github.com/wingtk/gvsbuild) |
| Display | X11 or Wayland session | the desktop |
| To build | `php8.5-dev`, `libgtk-4-dev`, GCC 11+ / Clang 14+, `pkg-config` | VS 2022 (*Desktop development with C++*), PHP devel pack, PHP SDK |

php-gtk4 refuses to build or load on PHP < 8.5 and GTK < 4.14.

## Linux

### Dependencies

Debian / Ubuntu (24.04 or newer; PHP 8.5 comes from the
[ondrej/php](https://launchpad.net/~ondrej/+archive/ubuntu/php) PPA, or packages.sury.org on Debian,
where the release does not ship it):

```sh
sudo apt install php8.5-cli libgtk-4-1                       # to run a prebuilt .so
sudo apt install php8.5-dev libgtk-4-dev build-essential pkg-config   # to build from source
```

Fedora:

```sh
sudo dnf install php-cli gtk4                                # runtime
sudo dnf install php-devel gtk4-devel gcc-c++ pkgconf        # build
```

Arch:

```sh
sudo pacman -S php gtk4 base-devel
```

### Option A — PIE

With the build dependencies above installed:

```sh
pie install php-gtk4/php-gtk4
```

PIE downloads the source of the newest release, runs `phpize && ./configure && make && make install`
and can enable the extension in your `php.ini` for you. `--enable-gtk4-webkit` is passed straight
through to `./configure`.

### Option B — a prebuilt `.so`

Pick the asset whose name matches your PHP and distribution, download it together with
`SHA256SUMS`, verify it, and drop it into PHP's extension directory:

```sh
sha256sum -c SHA256SUMS --ignore-missing
ext=$(php-config8.5 --extension-dir)
sudo install -m 644 gtk4-<ver>-php8.5-nts-x86_64-linux-gnu-<dist>.so "$ext/gtk4.so"
```

The assets carry build provenance; `gh attestation verify <file> --repo apss-pohl/php-gtk4` checks it.

If the file does not match your PHP (wrong version, ZTS, another distribution), it will refuse to
load — that is the naming doing its job. Build from source instead.

### Option C — from source

```sh
tar xf php-gtk4-<ver>.tar.gz && cd php-gtk4-<ver>      # or: git clone + cd php-gtk4
phpize8.5
./configure --with-php-config=/usr/bin/php-config8.5
make -j"$(nproc)"                                      # -> modules/gtk4.so
sudo make install                                      # -> PHP's extension dir
```

On a clone, `./buildall.sh` does build + install for every PHP version in its table, and
`./ci.sh --only=build` builds `./gtk4.so` in the repo root without installing anything.

### Enabling it

The extension is loaded like any other, but **php-gtk3 must not be loaded in the same process**:
libgtk-3 and libgtk-4 export the same C symbols and whichever library loads first wins, so a gtk4
call would land in GTK 3. If this machine has php-gtk3 enabled, do not enable gtk4 globally — use
the launcher instead (see below).

System-wide, on a machine without php-gtk3 (Debian/Ubuntu):

```sh
echo 'extension=gtk4' | sudo tee /etc/php/8.5/mods-available/gtk4.ini
sudo phpenmod -v 8.5 -s cli gtk4          # CLI only; php-gtk4 has no business in FPM
```

Other distributions: put `extension=gtk4` into an ini file in the scanned directory that
`php --ini` reports (Fedora `/etc/php.d/`, Arch `/etc/php/conf.d/`).

Per script, no ini changes at all:

```sh
php8.5 -d extension=gtk4 script.php       # from the extension dir
php8.5 -d extension=/path/to/gtk4.so script.php
bin/php-gtk4 script.php                   # from a clone: filters php-gtk3 out, keeps every other extension
```

### Verifying

```sh
php8.5 -d extension=gtk4 -r 'echo Gtk4\VERSION, " ", Gtk4\BUILD_INFO, PHP_EOL;'
php8.5 -d extension=gtk4 -m | grep gtk4
```

## Windows

### Dependencies

1. **PHP 8.5+ for Windows**, x64, from <https://windows.php.net/download/> — the *NTS* build unless
   you specifically need TS. Prebuilt DLLs exist for both, x64, VS17 for PHP 8.5 and VS18 for 8.6.
2. **GTK 4** built with MSVC, from gvsbuild — php-gtk4, PHP and GTK must share one CRT, so a MinGW
   or MSYS2 GTK will not do. Unpack the prebuilt release asset:

   ```powershell
   # GTK4_Gvsbuild_<ver>_x64.zip from https://github.com/wingtk/gvsbuild/releases (~300 MB)
   Expand-Archive GTK4_Gvsbuild_<ver>_x64.zip -DestinationPath C:\gtk
   ```

   The tree must contain `C:\gtk\bin`, `C:\gtk\lib` and `C:\gtk\share`.
3. `C:\gtk\bin` on `PATH` — that is where `gtk-4-1.dll` and its dependencies live, and GTK finds its
   `share\` tree (icons, schemas) relative to them:

   ```powershell
   [Environment]::SetEnvironmentVariable('Path', $env:Path + ';C:\gtk\bin', 'User')
   ```

Building additionally needs Visual Studio 2022 (PHP 8.5) or 2026 (PHP 8.6) with *Desktop
development with C++*, the PHP *development package* matching your `php.exe`, and
[php-sdk-binary-tools](https://github.com/php/php-sdk-binary-tools).

### Option A — PIE

```powershell
pie install php-gtk4/php-gtk4
```

PIE never builds on Windows: it picks the release zip matching your PHP version, thread model and
architecture, puts the DLL in `ext\` as `php_gtk4.dll` and can enable it for you. You still need
`C:\gtk\bin` on `PATH` from step 3 above — the DLL links against GTK, it does not contain it.

### Option B — a prebuilt `.dll`

Download `php_gtk4-<ver>-8.5-nts-vs17-x86_64.zip` from the releases page (`-ts-` if your PHP is
thread-safe), verify it against `SHA256SUMS`, and copy the DLL inside it into PHP's `ext\`
directory as `php_gtk4.dll`:

```powershell
Get-FileHash php_gtk4-<ver>-8.5-nts-vs17-x86_64.zip -Algorithm SHA256
Expand-Archive php_gtk4-<ver>-8.5-nts-vs17-x86_64.zip -DestinationPath .
Copy-Item php_gtk4-<ver>-8.5-nts-vs17-x86_64.dll C:\php\ext\php_gtk4.dll
```

PHP version, threading (NTS) and compiler series (VS17; `-vs18-` for PHP 8.6) in the name must all
match your `php.exe` — `php -i` prints them. Anything else: build from source.

### Option C — from source

In a `phpsdk-vs17-x64.bat` shell (`phpsdk-vs18-x64.bat` for PHP 8.6), with the devel pack's
`phpize.bat` on `PATH`, from the repo root:

```bat
phpize
configure --with-gtk4=C:\gtk
nmake                                :: -> x64\Release\php_gtk4.dll (Release_TS for a TS PHP)
```

The whole Windows toolchain — why gvsbuild, what `config.w32` does, the pinned GTK version — is in
[BUILD.md § Windows](BUILD.md#windows).

### Enabling it

Add to `php.ini` (the file `php --ini` reports):

```ini
extension_dir = "C:\php\ext"
extension = php_gtk4
```

Or per script, without touching `php.ini`:

```bat
php -d extension=C:\php\ext\php_gtk4.dll script.php
bin\php-gtk4 script.php              :: from a clone: puts %GTK4_ROOT%\bin on PATH, loads the built DLL
```

`bin\php-gtk4.cmd` defaults to `GTK4_ROOT=C:\gtk-build\gtk\x64\release`; set `GTK4_ROOT` to your GTK
tree and `GTK4_DLL` to a specific build if the defaults do not fit.

### Verifying

```bat
php -d extension=php_gtk4 -r "echo Gtk4\VERSION, PHP_EOL;"
```

## Hello, window

Same script on both platforms — with the extension enabled, `php hello.php` opens a window:

```php
<?php
use Gtk4\{GApplicationFlags, GtkApplication, GtkLabel, GtkWindow};

$app = new GtkApplication('org.example.Hello', GApplicationFlags::DEFAULT_FLAGS);
$app->connect('activate', function (GtkApplication $app): void {
    $win = new GtkWindow();
    $win->set_application($app);
    $win->title = 'php-gtk4';
    $win->set_default_size(320, 200);
    $win->set_child(new GtkLabel('It works.'));
    $win->present();
});
exit($app->run($argv));
```

From a clone, `bin/php-gtk4 examples/demo.php` (`bin\php-gtk4 examples\demo.php` on Windows) opens
the demo application: every bound class with its own page.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| `Unable to load dynamic library 'gtk4'` | Wrong `extension_dir`, or the file is not there. `php --ini`, `php-config --extension-dir`. |
| `undefined symbol: ...` at load | The `.so` was built for another PHP or another GTK. Build from source. |
| `Cannot load module 'gtk4' ... module compiled with module API=...` | PHP version mismatch (NTS vs ZTS counts too). Build against the PHP you run. |
| `configure: error: PHP 8.5 or newer required` | Older `phpize`/`php-config`. Pass `--with-php-config=/usr/bin/php-config8.5`. |
| `configure: error: gtk4 >= 4.14 required` | `libgtk-4-dev` too old or absent; check `pkg-config --modversion gtk4`. |
| `php-gtk3 is loaded` warning at startup | Both bindings in one process. Use `bin/php-gtk4`, or `php -n -d extension=gtk4`, or disable gtk3. |
| `cannot open display` / no window, or `Error: ...: no display - build widgets once ...` | No X11/Wayland session (`Gtk::init()` returned false, and widgets cannot be built): over SSH use X forwarding, or `xvfb-run` for headless runs. Or the script builds a widget before `Gtk::init()`, or outside a `GtkApplication`'s `startup`/`activate`. |
| Windows: *The specified module could not be found* | `C:\gtk\bin` not on `PATH`, or a 32-bit/TS mismatch between `php.exe` and the DLL. |
| Windows: window opens without icons or themes | GTK cannot find its `share\` tree — keep the DLLs in the unpacked gvsbuild tree instead of copying them out. |
| `PHP Warning: Gtk: ... assertion '...' failed` | GTK refused a value your script passed; the line named is the call. Fix the call, or see `gtk4.diagnostics` below. |

## Runtime settings

### `gtk4.diagnostics`

GTK refuses a value it does not accept by logging — `g_return_if_fail()` — which means the script
did something wrong. php-gtk4 turns those into PHP errors **at the line that caused them**, rather
than leaving them on stderr with no file, no line and no `error_log`:

```text
PHP Warning:  Gtk: gtk_editable_get_chars: assertion 'end_pos == -1 || end_pos >= start_pos'
              failed in /home/you/app.php on line 12
```

`set_error_handler()` catches them like any other PHP error, and `error_reporting`, `error_log` and
`@` all apply. The directive is `PHP_INI_ALL`, so `ini_set()` changes it at runtime:

| value | GLib `CRITICAL` | GLib `WARNING` |
| --- | --- | --- |
| `warning` *(default)* | `E_WARNING` | `E_WARNING` |
| `fatal` | `E_ERROR` | `E_WARNING` |
| `stderr` | GLib's own output, unchanged ||
| `off` | dropped ||

GTK returns and carries on after a `CRITICAL`, so the default reports without ending the
application. `fatal` is for development and CI, where an unguarded boundary should stop the run: after
the `Fatal error` the script ends the way `exit()` ends it, inside a signal handler too.

`off` silences GLib's messages only. php-gtk4's own reports, such as an exception a signal handler
threw that nothing caught (`php-gtk4: uncaught RuntimeException in 'clicked' handler: ...`), are an
`E_WARNING` in every mode, `off` included, except `stderr`, which prints them there too.

That warning carries the exception's message. Where it would end up in a log others read, a handler of
`Gtk::set_exception_handler()` takes its place and decides what goes there, for instance where and what
was thrown, but neither the message nor the exception itself, whose fields (private ones included) a
logger may serialize:

```php
use Gtk4\Gtk;

Gtk::set_exception_handler(static function (\Throwable $e, string $origin) use ($log): void {
    $log->error('uncaught in a GTK callback', [
        'origin' => $origin,  // the signal, vfunc or callback, e.g. 'clicked'
        'type' => $e::class,
    ]);
});
```

In `ExceptionMode::Log` a handler that throws takes nobody's place: the warning, message included,
follows all the same, with a second one naming what the handler threw.

`G_DEBUG=fatal-criticals` (or `fatal-warnings`) in the environment overrides all of this: GLib then
aborts the process at the first critical (with `fatal-warnings`, the first warning or critical) of any
library, those GTK raises inside its own
code included, before the PHP line that caused it can report it. php-gtk4 leaves the variable to work
as GLib documents it, a developer's request to stop right there (under a debugger, say), and only makes
sure the message is printed to stderr first. Do not set it for a normal run.

One wrinkle worth knowing: PHP's ini scanner reads `off` (and `no`, `false`, `none`) as the boolean
false and hands the extension an empty string, which it takes as `off`. Writing
`gtk4.diagnostics="off"` quoted, or `ini_set('gtk4.diagnostics', 'off')`, passes the word itself.

`gtk4.build_info` and `gtk4.features` are informational (`phpinfo()`); the `Gtk4\BUILD_INFO` and
`Gtk4\FEATURES` constants are baked in at build time and are the authoritative copies.

## Uninstalling

Remove the ini entry (`sudo phpdismod -v 8.5 gtk4`, or delete the `extension=` line) and delete
`gtk4.so` / `php_gtk4.dll` from the extension directory. Nothing else is written outside it.

## See also

- [BUILD.md](BUILD.md) — the full build reference, configure options, Windows toolchain, ZTS/threads.
- [CONTRIBUTING.md](CONTRIBUTING.md) — working on the extension itself.
- [../README.md](../README.md) — usage, coexisting with php-gtk3.
