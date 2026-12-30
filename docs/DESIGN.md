# Design

The decisions php-gtk4 is built on, and what follows from each. This is the "why" the rest of the
documentation refers back to: `CLAUDE.md` has the working rules that follow from these decisions,
[gen/README.md](../gen/README.md) the generator's flow, [CHANGELOG.md](../CHANGELOG.md) what
shipped when, and [docs/TODO.md](TODO.md) what is still open. The table at the end says which module of
`src/core/` does what.

A decision leaves this file when it stops being true, not when it stops being new.

- **Native Zend API, no framework.** PHP-CPP was dropped after a day: it could not express typed
  signatures, enums, attributes or object handlers and forced a non-standard build. The API is
  declared once in a php-src style stub (`src/gtk4.stub.php` and the generated per-namespace
  stubs), `gen_stub.php` derives the arginfo, `phpize`/`config.m4` build it (PIE-installable), and
  the same sources build on Windows through `config.w32`. PHP 8.5+, C++20, GTK 4.14+, CLI only:
  under any SAPI but `cli` and `phpdbg` the module loads inactive (a startup warning, no classes or
  constants, no hooks) rather than failing MINIT, which would stop a server with the extension enabled for
  every SAPI from starting at all.
- **Most of the code is generated, and the rest was written with an AI.** The class bindings
  (`src/<Ns>/`, the stubs, the smoke tests, the example skeletons, the class map's status) come
  out of `gen/gir.php`; the runtime core, the generator itself, the tests and the documentation
  were written with Claude Code, reviewed and driven by the maintainer. That is why the gates are
  strict and generic: every method is swept with hostile values, every getter checked against its
  declared type, every GLib critical fails a test, clang-tidy treats every finding as an error.
  Read the code with that in mind, and hold changes to the same gates.
- **Generated from GObject-Introspection, hand-written runtime.** `gen/gir.php` emits one `.cpp`
  per class from the installed `.gir` files for an allow-list with its transitive closure; a type
  outside the closure means the member is skipped and reported, never a placeholder. Hand work lives
  in exactly four places: `gen/overrides/` (a method body, a pre/post hook into a generated method,
  or a class prelude), `gen/skip.txt` (what is deliberately not exposed, each line with its reason),
  `gen/handwritten.txt` (a class owned by hand from then on) and the MINIT of the non-GObject types
  in `src/gtk4.cpp`. Generated files are never edited; CI fails when a fresh run differs.
- **Modern GTK 4 only.** Everything GIR marks deprecated is skipped in favour of its replacement;
  nothing carries `#[\Deprecated]`. `GtkTreeView`, `GtkDialog` and the pixbuf calls GTK 4.12
  deprecated (`gtk_image_set_from_pixbuf`, `gdk_pixbuf_get_from_texture`) are not bound; the list
  widgets, the async dialogs and the texture bridges that replaced them are
  (`GdkTexture::new_from_bytes()`, `GdkMemoryTexture`). A member a GTK newer than the floor deprecates
  goes to `gen/skip.txt` too (`GdkTexture::new_for_pixbuf()`, GTK 4.20; `GdkPixbufAnimation`, GdkPixbuf 2.44).
- **The C API's names, in snake_case, one spelling.** `gtk_window_set_title` is `set_title`,
  properties keep GTK's names with underscores (`$win->default_width`), enum cases are CamelCase
  PHP enums, flags are constant classes. No camelCase aliases.
- **One handle per object, identity preserved.** A PHP handle holds a toggle reference on its
  GObject; while GTK holds other references the GObject holds the `zend_object`, so a PHP subclass
  and its state survive `$box->append(new MyButton())` and come back as the same object from
  `get_first_child()`. A qdata back-pointer makes `===` hold. The D-Bus classes are the exception:
  GLib's worker thread refs a connection for every message, and GObject runs a toggle notify on
  whichever thread's ref crossed the line, so their handles hold a plain reference and a PHP
  subclass' state lives only as long as the script's own reference (`object_threaded_type()`). Any
  other object a worker drops last (a `GTask`) has its handle released on the main loop. The
  ownership rule at construction is fixed, not per class: floating references are sunk, `transfer
  full` results adopted, a `GtkRoot`
  belongs to GTK's toplevel list. Only what the caller owns is sunk (constructors, `attach_new()`; static
  factories and `transfer full` results, `wrap_new()`): a handle on an object GTK hands out (`wrap()`: a
  signal argument, a getter) takes a plain reference and leaves a floating one to its creator - a list
  view's row widget is still floating while the `bind` handler runs, and sinking it there gave GTK's
  reference to the handle, which finalized the row when the handle went (issue #58). Boxed structs are value
  handles (cloneable, compared by value, in-place C operations bound as copies); refcounted non-GObject
  types (`GdkEvent`, cairo, `GskRenderNode`) are handles on a registry with the type's ref/unref pair.
- **An object of a private class still answers its interface.** `wrap()` walks the GType chain to the nearest
  registered class. When GTK hands out an instance of a class of its own that only implements a registered
  interface, the handle is the generated fallback `Gtk4\<Interface>Object`: `GtkSelectionModelObject` for a
  stack's pages, `GdkToplevelObject` for a window's surface (`INTERFACE_FALLBACK_BASE` in `gen/gir/config.php`
  names the base class a fallback extends).
- **GObject properties are PHP properties, and a declared one wins.** `$win->default_width` reads and writes
  GTK's `default-width`. A property the PHP class declares under the same name is the author's: a `GtkWindow`
  subclass may have its own `$title`, and GTK's stays reachable through `get_title()`.
- **An owner link lives between handles, not GObjects.** What GTK hands out with a bare pointer
  back into the object it came from (a stack's pages, a composite widget's private child, a web
  view's find controller, a text iter) keeps its owner's *handle* alive, as a zval the cycle
  collector sees; a widget owner also reports the held children it is the parent of. A reference
  from the dependent's GObject to the owner's was weighed for each of these and refused: between
  a widget and its child, and between a web view and its find controller, it is a cycle in C; for
  a stack's pages it makes the stack's GObject hold the stack's handle, so a `GtkStack` subclass
  storing its pages would never be collected (`WrapTest`), and a text iter holding its buffer's
  GObject did the same to a `GtkTextBuffer` subclass storing an iter (`OwnerCycleTest`).
  While the request shutdown drops the holds, a handle GTK lets go of is parked and freed between
  two of them: freed on the spot, its owner link or a property took along the cell GTK was working
  on (issue 161). While the script runs the handle goes on the spot, `__destruct()` and properties
  with it, but the last reference on a *widget* that goes along with it waits for the main loop.
  A signal handler or callback that captures its way back to the object it is connected to is a
  cycle through C as well (handle, GObject, closure, handle). A handle with the toggle reference
  reports the callables its GObject keeps (`teardown_callables_of()`), so the collector frees the
  pair. One with a plain reference (the D-Bus classes, the find controller, a session's cookie
  manager) can go while its GObject and the handler live on, so it reports none and that cycle
  stays until the request ends: take the instance from the handler's first argument instead of
  capturing it.
- **PHP subclasses are real GTypes.** `class MyWidget extends GtkWidget` registers a GType at its
  first `new`; `vfunc_<name>()` methods override class-struct slots through generated thunks and
  `parent::vfunc_<name>()` chains down to GTK; `implements GListModel` adds the GTK interface to the
  type. Abstract GTK classes are constructible only through a PHP subclass.
- **A Throwable never crosses GLib.** Every trampoline ends by reporting a pending exception to
  `Gtk::set_exception_handler()`; `ExceptionMode::Log` lets GTK continue, `Rethrow` quits the
  running loops and propagates it. `exit()` inside a callback is no exception to report: it quits the
  loops and ends the script in either mode. A vfunc GTK calls while a Throwable is on its way out still
  runs, with the Throwable set aside: answering with the slot's default instead would be a lie about the
  object, and a `GListModel` that says "0 items" for that reason leaves a `GtkListView` holding rows GTK
  believes gone, which a GTK built with assertions aborts on. GLib's own criticals and warnings are PHP errors
  (`gtk4.diagnostics`), and a critical on an ordinary path is a missing guard, so the test suite
  fails on it. A `fatal` diagnostic ends the script the same way, as an unwind exit after its
  `E_ERROR`, never by the engine's `longjmp` across GLib and C++ frames.
- **Convert at the boundary, never coerce.** A value GTK would only assert on is refused first with
  the PHP 8 vocabulary: a bad argument is a `ValueError`/`TypeError` naming the parameter, a wrong
  state a `LogicException`, a dead handle an `Error`. The generator emits those checks from tables
  that mirror GTK's own assertions; a value PHP can build must not end the process. A declared
  return type is a promise the engine does not verify for an internal class, so every getter
  returns what it declares and generic sweeps check every method and getter.
- **Values, not GLib shapes, at the PHP side.** Out parameters are return values (several become a
  list; a boolean-plus-outs returns the outs or null); `GError **` throws `Gtk4\GError`; `GBytes` is
  a string, `GVariant` a PHP value (a `Gtk4\GVariant` handle spells a type inference cannot: a
  tuple inside a variant, `ay` from a string), a `GFile` a path, a `GType` a class name, C arrays
  are lists;
  signals take exactly `(string $signal, callable $handler)` and closures capture their context.
- **Single GUI thread.** ZTS builds keep per-request state in module globals, but GTK stays
  single-threaded: only the thread that ran `Gtk::init()` may drive the main loop, and the
  loop-driving methods throw `Error` from any other. GLib calls a few handlers on a worker thread of its
  own (a `GDBusAuthObserver` while `new_for_address()` authenticates). PHP does not run there, under ZTS not
  even `EG()` is valid: every entry into PHP asks `on_request_thread()`, warns through GLib's own writer and
  answers with the type's zero (for `allow-mechanism` that refuses the mechanism) or the native vfunc. A
  signal closure GLib finalizes on such a thread hands its callable back to the thread that connected it.
  Worker threads must never touch widgets — hand
  results over with `GLib::idle_add()`. Serving GUI windows from several request threads at once is
  not possible with GTK in any language binding
  ([docs/BUILD.md § Threads](BUILD.md#threads-and-zts)).
- **Five places lean on the engine beyond its API; re-check them on every PHP minor.** No public
  call covers them on every supported minor (8.6 removed `zend_exception_save()`/`_restore()`; the
  enum table's accessor is public, what it holds is not documented; no API refuses a fiber switch
  case by case), and 8.6 already broke the enum check once:
  - `set_aside_exception()`/`put_back_exception()` (`src/core/error.cpp`) take a pending Throwable
    out of the engine around a vfunc call by repeating what `zend_objects_destroy_object()` does
    around a `__destruct()`, the frame's `opline` and `EG(opline_before_exception)` included.
    `RethrowModeTest` (a vfunc that throws with one parked keeps it as previous) and `VfuncTest`
    assert it: the slot runs while a throw is on its way out, and a list view's dispose that asks
    a PHP model for its size while an internal call's arguments are torn down - the throw still
    inside its `DO_ICALL`, the one case where the frame's `opline` matters - lands in the right
    `catch`. Without the frame half of `set_aside_exception()` those two fail; the restore in
    `put_back_exception()` is not observable from PHP (the engine rethrows into the frame after
    it anyway), so read that one against `zend_objects_destroy_object()`.
  - The signal call cache (`php_closure_new()`, `src/core/gsignal.cpp`) borrows instead of
    `zend_fcc_addref()`: it relies on the `zend_fcall_info_cache` that `zend_fcall_info_init()`
    fills pointing only at what the callable it keeps holds (a closure, its object, a class),
    and resolves a `__call` trampoline per call (the one `connect()` resolved is released at
    once: it leaked 256 bytes per connection). `SignalTest` fails if the connection holds the
    handler's object beyond its callable; ASan catches a cache that points past it.
  - The enum check at startup (`enums_verify()`, `src/core/enums.cpp`) reads the cases' values
    from the backed-enum table (`zend_class_backed_enum_table()`, value -> case name). It read
    them from each case constant's AST until 8.6 inserted the case id there and shifted the
    value; an unknown shape now stops the module from loading ("unknown enum layout" or "unknown
    flags layout") instead of verifying nothing.
  - The `Fiber::suspend()` guard (`fibers_minit()`, `src/core/mainloop.cpp`) replaces the handler of
    `Fiber::suspend()` in `zend_ce_fiber`'s function table at MINIT (MSHUTDOWN puts it back), and
    refuses the suspend while `g_main_depth()` is deeper than when the fiber was last started or
    resumed: GLib puts the source it dispatched before back when a dispatch returns, and a fiber that
    left one of its own dispatches open, resumed from a later one, left it the freed source. Loaded
    at startup, MINIT comes before any request, so before JIT code or a ZTS thread could hold the old
    handler; under `dl()` (the Windows bundles) it comes inside the first request, where code the
    function JIT already compiled may call the old one unguarded. The depth is noted by a fiber
    switch observer: `zend_fiber_resume_internal()` makes the fiber `EG(active_fiber)` and its
    `caller` the context switched from, before the switch; `zend_fiber_suspend_internal()` clears
    `caller` first, and a fiber that returns switches from its own context, so neither matches
    (php-src Zend/zend_fibers.c, 8.5 and 8.6). `MainLoopTest` fails if either moves: the refusal in a
    child process, a fiber started in such a callback that still suspends, and one resumed in a
    callback that suspends there again but not in a loop of its own.
  - `run_php()` (`call_php()`, `src/core/error.cpp`) catches a bailout out of PHP that C called and puts back
    what `_zend_bailout()` and the abandoned frames left: `EG(current_execute_data)`, the VM stack (the pages
    the call's frames took are freed), `EG(error_reporting)`, `EG(jit_trace_num)`, `EG(active_fiber)` and the
    observers' `EG(current_observed_frame)`, the state `zend_fiber_capture_vm_state()` saves for a switch
    (php-src Zend/zend.c and Zend/zend_fibers.c, 8.5 and 8.6). Then it throws the unwind exit the fatal stands
    for (`CG(unclean_shutdown)` and the exit status 255 stay as the fatal set them). `ShutdownTest`
    (`tests/scripts/fatal-across-glib.php`) fails if the loop a fatal callback, signal handler or vfunc left
    behind still runs, or GTK no longer works after it. A bailout out of PHP below GLib's frames that no
    `call_php()` of its own guards (`GTK4_G(calls_from_c)` differs) goes on to the engine as before: the
    signal marshaller and `callback_invoke()` count until their last report, but the result and arguments the
    callers of `callback_invoke()` destroy afterwards, and a fiber resumed across callbacks, are not counted.
- **WebKitGTK is an optional feature, generated like the rest.** `--enable-gtk4-webkit` compiles
  the `WebKit*` classes (the web view, its settings, session, user content, policy decisions,
  permission requests) and JavaScriptCore's `JSCContext`/`JSCValue` - `evaluate_javascript()`
  answers with a value, a script message arrives as one - from `WebKit-6.0.gir` into
  `src/WebKit/` and `src/JavaScriptCore/`, two of the three namespaces `CONDITIONAL_NAMESPACES` gates:
  left out of the source glob without the flag, registered under `#ifdef` with it, their tests
  skipped where the build lacks them (`tests/Features.php`), `Gtk4\FEATURES` saying which.
  The third is libsoup in `src/Soup/` (`SoupCookie`, `SoupMessageHeaders`: WebKitGTK's HTTP library
  is how cookies and headers reach PHP). Linux only; Windows gets WebView2 later.
  **WebKitGTK's WebExtensions API (2.52) is deliberately not bound**: Ubuntu builds WebKitGTK
  with `ENABLE(WK_WEB_EXTENSIONS)` off, so every entry point - `webkit_web_extension_new()`,
  every `webkit_web_extension_match_pattern_new_*()` - is a stub that answers NULL without so
  much as a warning. The symbols and the GIR are there; the feature is not. Binding it against
  the WebKitGTK this project builds and tests on would ship a class whose every constructor
  throws. Revisit when a distribution enables it.
- **What is deliberately not bound**, and why - none of it is a backlog:
  - *deprecated in GTK 4.10* - `GtkDialog`, `GtkInfoBar`, `GtkStatusbar`, `GtkEntryCompletion`,
    `GtkAppChooser*`, `GtkStyleContext` and `GtkTreeIter`, which no current class replaces one to
    one (`docs/GTK3-MAP.md` marks them 🚫 and says what to use instead: the async dialogs, a
    `GtkRevealer` with a label, CSS classes, a position in a `GListModel`; the application choosers
    have no current widget in their place). The binding exposes the modern API only. A deprecated
    class with a bound successor is listed there under it as ✅, for example
    `GtkColorButton`/`GtkFontButton` under `GtkColorDialogButton`/`GtkFontDialogButton` and
    `GtkComboBox`/`GtkComboBoxText` under `GtkDropDown`. Binding one would mean lifting this rule and
    its check in `tests/DeprecationTest.php`: only if a real program turns out to need it.
  - *out of scope by design* - `GtkPrinter`/`GtkPrintJob`/`GtkPrintUnixDialog` (a separate
    library, gtk4-unix-print, built on the deprecated `GtkDialog`), `GskGLShader` (deprecated in
    4.16), the Broadway/NGL/Vulkan renderer classes, and GIO's stream hierarchy beyond the memory
    streams an image needs to decode and encode (`GInputStream`/`GMemoryInputStream`,
    `GOutputStream`/`GMemoryOutputStream`): no file, socket, buffered or data streams.
  - WebKitGTK's WebExtensions API, for the reason in the WebKitGTK entry above.

## The runtime core, module by module

`src/core/` is the hand-written runtime; each header explains its module in full (`css` has none,
see `src/core/css.cpp`). Method bodies are in `src/<Ns>/`, one file per class.

| Module | What it does |
| --- | --- |
| `object` | the GObject handle and its handlers, properties, toggle reference and identity, owner links, `wrap()`/`unwrap()`, the GType registry |
| `boxed` | value handles for boxed structs: copy, clone, compare, fields as properties |
| `fundamental`, `paramspec` | handles for refcounted types that are no GObjects: `GParamSpec`, `GdkEvent`, `GskRenderNode`, `CairoContext` |
| `marshal` | the one bridge between `GValue` and `zval`: properties, signal arguments and results |
| `variant`, `collections`, `gerror`, `enums` | `GVariant`, C lists and arrays, `GError` and enums/flags as PHP values, both ways |
| `phpvalue` | a GObject that carries a PHP value, so PHP data fits in a `GListStore` |
| `gsignal` | `connect()`, `emit()` and what `emit()` refuses |
| `callback` | callables that are no signal handlers, and the guard on what GTK iterates while one runs |
| `subtype` | PHP subclasses as GTypes, vfunc thunks, GTK interfaces implemented in PHP |
| `action` | widget actions activated from PHP, resolved and type-checked before GTK sees them |
| `css` | what CSS text has to pass before GTK's parser reads it: nesting, UTF-8, the final NUL |
| `error` | the exception boundary, `Log` and `Rethrow`, `exit()` |
| `diagnostics` | GLib's messages as PHP errors, and the request-thread check |
| `mainloop` | the running loops `Rethrow` quits, and the GUI-thread check |
| `teardown` | request shutdown: disconnects signal handlers, removes sources, clears `notified` callbacks, then drops the holds on handles |
| `globals` | the per-request state, one struct per thread |
