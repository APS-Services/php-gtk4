# Security policy

## Supported versions

php-gtk4 is 0.x: only the newest release gets fixes, and the API may change between releases. There is no
long-term branch to backport to.

| Version | Supported |
| --- | --- |
| newest release | yes |
| anything older | no — upgrade |

## Reporting a vulnerability

**Do not open a public issue.** Use GitHub's private reporting: the *Security* tab of this repository →
*Report a vulnerability*. That opens a thread only the maintainer can see. If that page is unavailable to
you, mail <pohl@apsservices.de> with `php-gtk4` in the subject.

What makes a report actionable:

- the PHP version and build (`php -v`, NTS or ZTS) and `php -r 'echo Gtk4\BUILD_INFO;'`, which names the
  GTK version the extension was built against and the features it has,
- the GTK version actually loaded (`Gtk4\Gtk::get_major_version()` and friends — the library in use is not
  always the one built against),
- a PHP script that reproduces it, as small as you can make it, and whether it needs a display,
- what you expected instead: an exception, a refused argument, an error.

Expect a first answer within a week. This is a single-maintainer project with no bounty programme; a fix
ships in the next release, and you are credited in `CHANGELOG.md` unless you would rather not be.

## What counts as a vulnerability here

php-gtk4 runs desktop applications from the command line. **The PHP script is trusted** — it already has
the machine, so a script that deliberately crashes its own process is not a security bug. The threat model
is untrusted *data* reaching a trusted script: a `.ui` file, an image, clipboard contents, a `GVariant`, a
file path, or anything a `WebKitWebView` loads.

In scope:

- memory unsafety reachable from PHP values — a use-after-free, a buffer overflow, type confusion between
  a PHP handle and the GObject behind it,
- a value a PHP script can build that ends the process instead of raising a PHP error. The binding's own
  rule is that this must not happen (docs/DESIGN.md, `RobustnessTest`), so a case that does is a bug
  worth reporting even when nobody untrusted is involved,
- untrusted data that reaches code execution it should not: a `.ui` file resolving a signal handler the
  application never registered, a deserialised value escaping its type, an out-of-bounds read fed by an
  image or a clipboard payload.

### Stylesheets, render node files and `.ui` files from untrusted sources

GTK's CSS parser, which also reads serialized render nodes, recurses once per nested block. php-gtk4 checks
the text it hands that parser itself - `GtkCssProvider::load_from_string()` and `load_from_bytes()`,
`GskRenderNode::deserialize()` - and refuses nesting deeper than 256 levels with a `ValueError`, before
GTK would run off the C stack, and text ending in a cut-off UTF-8 character, which GTK's tokenizer read
past the end of. That bounds the nesting *in the text*, not what GTK builds from it:

- From GTK 4.16, `var()` inserts a CSS variable's value where it is used, so variables that refer to each
  other nest their values when GTK computes a style - a chain of 100 variables of 200 levels each, every
  one well within the limit, still ran GTK off the stack. A variable may come from another stylesheet, so
  no check of one text can bound this; it is GTK's to fix.
- What GTK reads on its own is not checked, because php-gtk4 never sees it:
  `GtkCssProvider::load_from_path()`, `load_from_file()`, `load_from_resource()` and `load_named()`, a
  stylesheet's `@import` and its `url()` images, the textures and fonts a render node names by any URL but
  `data:`, and the files a `.ui` document names (an image, a texture).

That data can also make the process open any file the user may read, special files included, and with
GVfs remote URIs: an `@import url("file:///dev/zero")`, a texture URL or a `.ui` property naming
`/dev/zero` or a FIFO blocks the GUI thread for as long as the read goes on. This is GTK's behaviour and out
of php-gtk4's reach, so an application should not load CSS or render node data from an untrusted source at
all; `.ui` data from one should be read into a string by the application itself, cleared of what names
other files, and never handed a path the application did not choose.

Out of scope, and better filed as an ordinary issue or upstream:

- bugs inside GTK, GLib or WebKitGTK themselves — report those to their projects; php-gtk4 guards or pins
  what it can (`docs/TODO.md` records the ones it works around),
- a GLib `CRITICAL` that stays a PHP warning and does not end the process,
- the `Gtk::testing_*` hooks, which exist for the test suite and say so in their docblocks,
- anything requiring the attacker to already run arbitrary PHP in the process.

## Loading untrusted content in a web view

WebKitGTK's defaults are the safe ones, and php-gtk4 changes none of them. The calls below switch a
protection off or widen what web content can reach, and each one's docblock says so too. With content you do
not control (any remote page, a file a user opened), leave them alone or know exactly why not. The same goes
for the GObject property behind a setter (`$settings->enable_developer_extras = true`).

| Call | What it gives up |
| --- | --- |
| `WebKitSettings::set_disable_web_security(true)` | the same-origin policy: every page reads and scripts every other origin |
| `WebKitSettings::set_allow_universal_access_from_file_urls(true)` | a `file://` page reads any origin |
| `WebKitSettings::set_allow_file_access_from_file_urls(true)` | a `file://` page reads other local files |
| `WebKitSettings::set_enable_developer_extras(true)` | the Web Inspector for whoever uses the application: script in every page, its cookies and storage |
| `WebKitNetworkSession::set_tls_errors_policy(WebKitTLSErrorsPolicy::Ignore)` | TLS: a forged certificate loads like a valid one (`Fail` is the default) |
| `WebKitNetworkSession::allow_tls_certificate_for_host()` | TLS for that host and certificate: pass only one the user accepted |
| `WebKitWebContext::set_automation_allowed(true)` | control of the context's web views to a WebDriver session |
| `WebKitWebContext::add_path_to_sandbox()` | the web process sandbox: web content, and an exploit in it, reaches that path |
| `WebKitDownload::set_destination()` | nothing by itself, but a file name the server suggests (`decide-destination`) is untrusted input |
| `WebKitDownload::set_allow_overwrite(true)` | existing files: the download replaces the file at its destination |
| `WebKitCookieManager::set_persistent_storage()` | the cookies, login sessions included, go to disk unencrypted |
| `WebKitUserContentManager::add_script()` | nothing while the source is yours: the script runs with the full rights of every page it is injected into |
| `WebKitWebContext::register_uri_scheme()` | every page of the context, remote ones included, can request the scheme, unless it is registered with `WebKitSecurityManager::register_uri_scheme_as_local()` |

## What `open_basedir` and `disable_functions` do not cover

PHP's `open_basedir` and `disable_functions` restrict PHP's own functions. They do not restrict GTK, GLib,
GIO or WebKit, which open files, load modules and talk to other processes themselves. Through php-gtk4 a
script that runs with both set still reaches:

- files outside `open_basedir`, to read and to write: `GdkPixbuf::savev()`,
  `GKeyFile::load_from_file()` and `save_to_file()`, `CairoSurface::write_to_png()`, the print export
  (`GtkPrintOperation::set_export_filename()`), the builder, CSS and texture loaders
  (`GtkBuilder::add_from_file()`, `GtkCssProvider::load_from_path()`, `GdkTexture::new_from_filename()`),
  and WebKit's downloads and `WebKitWebView::save_to_file()`,
- native code: `GdkPixbuf::init_modules($path)` loads the image loader modules it finds in `$path`,
- other processes: `GtkUriLauncher` hands a URI to the desktop's handler, `GTestDBus` starts a `dbus-daemon`,
  and `GDBusConnection` calls any service on the bus, some of which start programs.

`GSubprocess`, `GSettings`, `GFile` objects and GIO's sockets are not bound. php-gtk4 is a CLI extension and
the script is trusted (see above), so neither setting is a sandbox for it: run PHP you do not trust in one
the operating system provides (a separate user, a container).
