# TODO

What is still open. Decisions live in docs/DESIGN.md, what shipped in `CHANGELOG.md` and the git
history; an item leaves this file when it is done or decided against, it is not ticked.

## Open work

- **File the `gtk_entry_set_extra_menu(entry, NULL)` report upstream.** Written and verified
  against GTK `main`; filing it needs an account on gitlab.gnome.org. Nothing to fix here - the
  complaint is spurious and the whole trail (the commit that lost the NULL check, why, and the
  sibling setters that kept it) is in the pin comment in `tests/robustness-criticals.txt`.
- **File the GDK Win32 modal-list report upstream.** `gdksurface-win32.c`: `_gdk_push_modal_window()`
  prepends the surface on every `modal = TRUE`, nothing pops it on `FALSE`, and
  `_gdk_remove_modal_window()` at destroy deletes one link - so two writes leave a freed surface
  in the list, and the next `WM_ACTIVATE` walks it (`_gdk_modal_blocked()`): an access violation in
  whatever window comes next. Read on the `gtk-4-14` branch on 2026-09-11, hit by the robustness
  sweep on gvsbuild's GTK 4.22. Until it is fixed upstream `GdkToplevel::set_modal()` and the
  `modal` property stay in `gen/skip.txt` (`GtkWindow::set_modal()` writes once per change and is
  the API); re-expose them behind a `GTK_CHECK_VERSION` once a release carries the fix.
- **The shutdown script's D-Bus part on Windows.** `tests/scripts/shutdown.php` skips it there: with
  a live connection to GLib's built-in session bus the process exit died with an access violation
  on the TS runner (2026-09-11, NTS was fine). Needs a Windows machine with a debugger to say
  whether it is ours (teardown vs. the D-Bus worker thread at exit) or GLib's.
- **A PHP-driven print preview.** `GtkPrintOperation` does not implement
  `GtkPrintOperationPreview` in PHP: its slots (`render_page`, `end_preview`, `is_selected`) are only
  valid inside the `preview` signal, where GTK keeps the state private, and dereference NULL
  outside it. Binding them needs the signal to hand PHP an object that carries that state.
- **Guards the getters lack** (`TypeDeclarationTest::UNGUARDED` pins the 17 GTK criticals the
  getter sweep provokes; each fixed one comes out there): `CHILD_PARAMS` (`gen/gir/config.php`)
  guards `GtkFixed`, `GtkNotebook` and `GtkOverlay` setters but not their getters
  (`get_child_position()`, `get_child_transform()`, `get_menu_label()`, `get_tab_detachable()`,
  `get_tab_reorderable()`, `get_clip_overlay()`, `get_measure_overlay()`); an iterator of another
  buffer reaches `GtkTextBuffer::get_text()`/`get_slice()`, `GtkTextIter::get_text()`/`get_slice()`
  and `GtkTextView::get_iter_location()`/`get_line_yrange()`; `GtkTextView::get_gutter()` takes a
  window without one (`set_gutter()` is guarded); `GtkUnit::None` reaches the unit getters of
  `GtkPageSetup`, `GtkPaperSize` and `GtkPrintSettings`.
- **The sweep excuses that work could still close** (`GtkInstancesTest::SKIP_BUDGET` counts all of
  them; the rest are for good - only GDK makes touch, pad and grab-broken events, only a WebDriver client an
  automation session):
  - `WebKitAuthenticationRequest`: a 401 from an HTTP server the suite runs itself on `localhost`
    (`stream_socket_server()` + `GLib::io_add_watch()`), the way `captured()` already serves pages.
  - `WebKitITPFirstParty` / `WebKitITPThirdParty`: the same server on two origins, one embedding the
    other, to give the ITP summary third-party traffic.
  - `GtkPrintSetup` and the `preview` signal's `GtkPrintOperationPreview`: what a print dialog hands
    out once the user answers it; needs the dialog driven by XTEST input like `tests/XInput.php` drives
    the choosers.
- **Cross-thread hand-off** for the "one GUI thread + workers" shape: a thread-safe
  `GLib::invoke_on_main(callable)` (serialise the callable or require a `parallel`-style channel;
  `g_main_context_invoke` on the GUI context, the callable released on that thread). Needs a
  concrete consumer (`ext-parallel` or PHP-native threads) before designing the API.
- **What the generator still cannot shape**, in the order of how many members each blocks
  (`gen/report.md`; the count moves as classes are bound). None of these is a missing *type* -
  the one-class-away list is empty - they are shapes the emitters do not map yet:
  - *a C array as an input parameter* (31), for the element types that are not scalars or strings:
    `GApplication::open()` wants an array of `GFile` (unbound), `GActionMap::add_action_entries()`
    an array of C structs. The scalar and string cases are mapped.
  - *`gpointer`* (25, unsupported by design), *`GType` as a value* (19), *`GObject.Value`* (9),
    *`GLib.HashTable`* (6), *`GLib.List`* (6) and *`GLib.PtrArray`* where the element type is
    unbound (5). Counted on 2026-09-10 over the member lines of `gen/report.md` - methods, vfuncs
    and properties together - so the same grep reproduces them.

## Keep (verified good, do not "clean up")

Namespace `Gtk4\`; PHP class == GType name + registry; toggle-ref hold + qdata identity;
GValue-array GClosure marshaller; single GValue bridge; catch → leave scope → report; `ci.sh`
stages; ASan/UBSan/LSan + valgrind + gcov; `EveryClassTest`/`ExampleTest`; PHP 8.5/8.6 × NTS/ZTS
on GTK 4.14 (Linux) and the pinned gvsbuild GTK (Windows); C++20.
