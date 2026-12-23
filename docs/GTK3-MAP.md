# php-gtk3 → php-gtk4 API map

Inventory of every class the old **php-gtk3** extension exposes
([scorninpc/php-gtk3](https://github.com/scorninpc/php-gtk3), `src/`), its GTK 4 replacement, and whether
php-gtk4 already implements it.

Source of truth: php-gtk3 class headers (158 headers, ~2400 exported methods) vs. the classes the stubs
declare (`src/gtk4.stub.php` and the generated `src/<Ns>/<Ns>.stub.php`).

Status column regenerated 2026-12-22 by `gen/map-status.php` (run by `gen/gir.php --install`);
the notes are hand-written and may lag.

The model differences a port runs into - no `Gtk::main()`, no containers, signals without user
data, dialogs that answer in a callback, list models instead of tree views, paintables instead
of pixbufs - are in [PORTING.md](PORTING.md). This file is the class-by-class reference.

## Legend

| Mark | Meaning |
| --- | --- |
| ✅ | declared in php-gtk4 — every class the replacement column names is in a stub. A deprecated php-gtk3 class whose current successor the column names (`GtkComboBox` → `GtkDropDown`) is ✅ too, while the deprecated class itself stays unbound. ✅ is not method-for-method parity with php-gtk3, the notes say what differs |
| 🟡 | partially implemented — some of the classes the replacement column names are declared, not all |
| ❌ | not bound yet — the GTK 4 API exists, is current and a port target; a row a program asked for links the request in its notes |
| 🚫 | **excluded by design** — the class is still in GTK 4 but deprecated, and no current class takes its place one to one, so the replacement column names the class itself. php-gtk4 binds nothing GIR marks deprecated ([DESIGN.md](DESIGN.md), "What is deliberately not bound"); the notes say what to use instead. Not a backlog |
| ⛔ | **gone in GTK 4** — the class is not in GTK 4 at all; the row names what to use instead |
| 🧩 | out of scope for now (separate library / later milestone: GtkSourceView, Glade, …) |

## Status at a glance

| | classes |
| --- | ---: |
| ✅ implemented | 91 |
| 🟡 partial | 3 |
| ❌ to port (GTK 4 equivalent exists) | 0 |
| 🚫 excluded by design (deprecated in GTK 4) | 8 |
| ⛔ removed in GTK 4 | 36 |
| 🧩 out of scope / later milestone | 3 |

php-gtk4 currently declares (2026-12-22) 586 classes, interfaces and enums: 29 hand-written
(`src/gtk4.stub.php`) and 557 generated - Gtk (239), WebKit (119), Gio (54), Gsk (50), Gdk (40), Pango (28),
Graphene (8), GdkPixbuf (6), Soup (6), JavaScriptCore (4), GLib (3). `stubs/gtk4.php` has the names.

---

## Core / GObject layer (`php-gtk3/src/G/`)

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GObject` | 13 | `GObject` (unchanged) | ✅ | `connect`, `connect_after`, `emit`, `handler_disconnect`, `get_property`, `set_property` + `$obj->prop` access (hand-written, `src/core/object`). |
| `GApplication` | 37 | `GApplication` | ✅ | Generated (wave 0): the whole GTK 4 method set (hold/release, `run` with argv, registration, actions via `GActionMap`/`GActionGroup`). `open`, `send_notification`, option groups wait for `GFile`/`GNotification`/`GOptionGroup` (gen/report.md). |
| `GIcon` | 4 | `GIcon` / `GThemedIcon` / `GFileIcon` | 🟡 | `GIcon` and `GThemedIcon` are bound; `GFileIcon` waits for `GFile`, which nothing maps yet (a path crosses as a string). |
| — | — | `GParamSpec` | ✅ | New in php-gtk4, no php-gtk3 counterpart. |
| — | — | `GVariant` (as plain PHP values) | ✅ | New: `src/core/variant.cpp`, used by `GSimpleAction`; `Gtk4\GVariant` types a value where inference cannot. |
| — | — | `GAction` / `GActionMap` / `GActionGroup` / `GSimpleAction` | ✅ | New: GTK 4 replaces `GtkAction`/`GtkUIManager` with the `GAction` stack. |

## Gtk top-level (`php-gtk3/src/Gtk/Gtk.h`)

| php-gtk3 method | GTK 4 replacement | php-gtk4 | Notes |
| --- | --- | :---: | --- |
| `Gtk::main_iteration`, `Gtk::events_pending`, `Gtk::main_do_event` | `GMainContext` iteration | ⛔ | GTK 4 has no `gtk_main()`. php-gtk4 policy: `GtkApplication::run()` or `GMainLoop::run()`. |
| `Gtk::timeout_add`, `Gtk::source_remove` | `g_timeout_add` / `g_source_remove` | ✅ | `GLib::timeout_add()`, `GLib::idle_add()`, `GLib::source_remove()`. |
| `Gtk::get_major_version` / `minor` / `micro` | `gtk_get_major_version` … | ✅ | `Gtk::get_major_version()` / `get_minor_version()` / `get_micro_version()`, plus `Gtk::check_version()` for "is the GTK in use at least X". The library actually loaded, not the one built against. |
| `Gtk::show_uri_on_window` | `GtkUriLauncher` (4.10+) | ✅ | `gtk_show_uri` is deprecated in 4.10; the launcher answers in a callback. |
| `Gtk::is_destroyed` | — | ⛔ | php-gtk3 handle bookkeeping; php-gtk4 uses a toggle-ref hold + qdata identity instead. |
| — | `Gtk::init`, `set_exception_handler`, `set_exception_mode` | ✅ | New in php-gtk4 (`Gtk4\ExceptionMode`). |
| — | `GMainLoop` (`run`/`quit`/`is_running`) | ✅ | New class. |

## Widgets — base and containers

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkWidget` | 257 | `GtkWidget` | ✅ | Generated (wave 0): the whole GTK 4 method set (layout, margins, align/expand, focus, tree navigation, state flags, tooltips, CSS classes, actions). The ~230 remaining php-gtk3 methods are GTK 3-only (`GdkEvent` unions, `size_allocate` w/ `GtkAllocation`, style properties, `gtk_widget_destroy`, DnD, accel closures) or need types outside the closure (`GtkLayoutManager`, `GdkDisplay`, controllers — later waves). |
| `GtkContainer` | 38 | — | ⛔ | **Removed in GTK 4.** Children are set per-widget (`set_child`) or via container-specific API (`GtkBox::append`, `GtkGrid::attach`). `set_child()` is already on `GtkWindow`/`GtkButton`. |
| `GtkBin` | 2 | — | ⛔ | Removed; folded into `set_child`/`get_child`. |
| `GtkBox` | 14 | `GtkBox` | ✅ | `append`, `prepend`, `insert_child_after`, `remove`, `set_spacing`, `set_homogeneous`, `set_orientation`, `get_children`. `pack_start`/`pack_end` are gone, and GTK inserts rather than reparents — move = `remove()` then insert. |
| `GtkHBox` / `GtkVBox` | 1 + 1 | `GtkBox` w/ orientation | ⛔ | Removed in GTK 3.2 already; use `new GtkBox(GtkOrientation::Horizontal, 0)`. |
| `GtkGrid` | 21 | `GtkGrid` | ✅ | Largely unchanged (`attach`, `attach_next_to`, `insert_row/column`). |
| `GtkTable` | 15 | `GtkGrid` | ⛔ | Removed; port callers to `GtkGrid`. |
| `GtkFixed` | 3 | `GtkFixed` | ✅ | `put`/`move` survive; `gtk_fixed_get_children` does not. |
| `GtkLayout` | 10 | `GtkFixed` + `GtkScrolledWindow` | ⛔ | Removed in GTK 4. |
| `GtkAlignment` | 4 | `halign`/`valign`/`margin-*` on `GtkWidget` | ⛔ | Removed in GTK 3.14. |
| `GtkMisc` | 0 | `halign`/`valign` | ⛔ | Removed. |
| `GtkAspectFrame` | 2 | `GtkAspectFrame` | ✅ | Still exists, no longer a `GtkBin`. |
| `GtkFrame` | 9 | `GtkFrame` | ✅ | `set_shadow_type` removed (CSS instead). |
| `GtkPaned` | 9 | `GtkPaned` | ✅ | `add1`/`add2` → `set_start_child`/`set_end_child`. |
| `GtkOverlay` | 5 | `GtkOverlay` | ✅ | `add_overlay`, `set_child`. |
| `GtkRevealer` | 8 | `GtkRevealer` | ✅ | Unchanged apart from `set_child`. |
| `GtkStack` | 22 | `GtkStack` | ✅ | Unchanged apart from `GtkStackPage` accessors. |
| `GtkStackSwitcher` | 5 | `GtkStackSwitcher` | ✅ | |
| `GtkStackSidebar` | 3 | `GtkStackSidebar` | ✅ | |
| `GtkScrolledWindow` | 12 | `GtkScrolledWindow` | ✅ | `add_with_viewport` gone → `set_child`. |
| `GtkViewport` | 9 | `GtkViewport` | ✅ | `set_shadow_type` gone. |
| `GtkFlowBox` | 30 | `GtkFlowBox` | ✅ | Mostly unchanged. |
| `GtkFlowBoxChild` | 4 | `GtkFlowBoxChild` | ✅ | |
| `GtkListBox` | 28 | `GtkListBox` | ✅ | Still current; the newer `GtkListView` is the recommended alternative for large models. |
| `GtkListBoxRow` | 2 | `GtkListBoxRow` | ✅ | |
| `GtkNotebook` | 40 | `GtkNotebook` | ✅ | `set_tab_label`, `append_page` etc. survive. |
| `GtkExpander` | 18 | `GtkExpander` | ✅ | |
| `GtkActionBar` | 5 | `GtkActionBar` | ✅ | |
| `GtkHeaderBar` | 15 | `GtkHeaderBar` | ✅ | `pack_start`/`pack_end`/`set_title_widget`; `set_title`/`set_subtitle` removed. |
| `GtkEventBox` | 5 | — | ⛔ | Removed; every `GtkWidget` takes event controllers now (`GtkGestureClick`, `GtkEventControllerMotion`). |
| `GtkSizeGroup` | 6 | `GtkSizeGroup` | ✅ | |
| `GtkSeparator` | 1 | `GtkSeparator` | ✅ | |
| `GtkDrawingArea` | 1 | `GtkDrawingArea` | ✅ | `set_draw_func` replaces the `draw` signal; needs a cairo binding. |
| `GtkRequisition` | 1 | `GtkRequisition` | ✅ | Boxed struct with `width`/`height`; `GtkWidget::get_preferred_size()` returns the minimum and natural one, `measure()` replaces `size_request`. |

## Widgets — controls

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkWindow` | 85 | `GtkWindow` | ✅ | Generated (wave 0): the GTK 4 method set (title, sizes, modal/resizable/decorated/deletable, fullscreen/maximize, transient-for, default widget, focus, hide-on-close, …). **Removed in GTK 4:** `move`/`resize`/`get_position`/`get_size`, `set_position`, `set_type_hint`, `iconify`/`stick`/`set_keep_above`, `set_icon*`, `get_screen`, `add_accel_group`. |
| `GtkApplicationWindow` | 2 | `GtkApplicationWindow` | ✅ | Takes the application in its constructor and holds the window-scoped action map; `examples/notes/` subclasses it. |
| `GtkButton` | 29 | `GtkButton` | ✅ | Generated (wave 0): the GTK 4 method set (label, child, icon name, has-frame, use-underline, static `new_with_label`/`new_with_mnemonic`/`new_from_icon_name`). **Removed:** `set_image`/`set_always_show_image`/`set_relief`/`set_alignment`/`set_use_stock`/`get_event_window`, `enter`/`leave`/`pressed`/`released` signals. |
| `GtkToggleButton` | 10 | `GtkToggleButton` | ✅ | `set_inconsistent` kept; `set_mode` removed → use `GtkCheckButton`. |
| `GtkCheckButton` | 6 | `GtkCheckButton` | ✅ | GTK 4 merges `GtkRadioButton` in via `set_group`. |
| `GtkRadioButton` | 9 | `GtkCheckButton::set_group` | ⛔ | Class removed in GTK 4. |
| `GtkColorButton` | 13 | `GtkColorDialogButton` (4.10+) | ✅ | The button owns a `GtkColorDialog` and answers with its `rgba` property; `GtkColorButton` itself is deprecated and stays unbound. |
| `GtkFontButton` | 16 | `GtkFontDialogButton` (4.10+) | ✅ | As the colour button, with a `PangoFontDescription` in `font-desc` and `GtkFontLevel` deciding how much of a font the dialog offers. |
| `GtkAppChooserButton` | 11 | `GtkAppChooserButton` (dep. 4.10) | 🚫 | GTK 4.10 leaves application choosers to the platform and has no widget in their place; `GtkUriLauncher` opens a URI in its default application. |
| `GtkMenuButton` | 2 | `GtkMenuButton` | ✅ | Takes a `GMenuModel` popover, not a `GtkMenu`. |
| `GtkLabel` | 43 | `GtkLabel` | ✅ | Generated (wave 0): the GTK 4 method set (text/markup/mnemonic, `set_use_markup`, ellipsize, justify, wrap (`set_line_wrap` renamed), lines, width chars, xalign/yalign, mnemonic widget, selection, `get_current_uri`). `set_angle`/`set_pattern`/`get_layout` are GTK 3-only or Pango-dependent. |
| `GtkEntry` | 41 | `GtkEntry` (+ `GtkText`) | ✅ | Text handling moved into `GtkEditable`/`GtkText`; `set_icon_from_pixbuf` etc. use `GdkPaintable` now. |
| `GtkEntryBuffer` | 9 | `GtkEntryBuffer` | ✅ | Unchanged. |
| `GtkEntryCompletion` | 27 | `GtkEntryCompletion` (dep. 4.10) | 🚫 | No direct replacement: a `GtkPopover` with a `GtkListView` of the matches under the entry, or a `GtkDropDown` with `enable_search`. |
| `GtkComboBox` | 40 | `GtkDropDown` | ✅ | `GtkComboBox` is deprecated in 4.10 and not bound; port to `GtkDropDown`. |
| `GtkComboBoxText` | 11 | `GtkDropDown` + `GtkStringList` | ✅ | `GtkComboBoxText` is deprecated in 4.10 and not bound; `GtkDropDown::new_from_strings()` builds the drop-down over a `GtkStringList`. |
| `GtkSpinner` | 3 | `GtkSpinner` | ✅ | |
| `GtkProgressBar` | 14 | `GtkProgressBar` | ✅ | |
| `GtkAdjustment` | 3 | `GtkAdjustment` | ✅ | |
| `GtkCalendar` | 15 | `GtkCalendar` | ✅ | `get_date` answers with a `GDateTime`. |
| `GtkImage` | 29 | `GtkImage` | ✅ | Pixbuf setters deprecated → `GdkPaintable`/`GdkTexture`, `set_from_icon_name`, `set_from_file`. |
| `GtkStatusbar` | 7 | `GtkStatusbar` (dep. 4.10) | 🚫 | A `GtkLabel` at the bottom of the window, in a `GtkActionBar` when it holds more. |
| `GtkInfoBar` | 14 | `GtkInfoBar` (dep. 4.10) | 🚫 | A `GtkRevealer` around a `GtkBox` with a `GtkLabel` and the buttons. |
| `GtkStatusIcon` | 32 | — | ⛔ | Removed in GTK 4; no tray API. |

## Menus, toolbars, accelerators

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkMenu` | 25 | `GtkPopoverMenu` + `GMenuModel` | ⛔ | `GtkMenu` is gone in GTK 4. |
| `GtkMenuBar` | 5 | `GtkPopoverMenuBar` + `GMenuModel` | ⛔ | |
| `GtkMenuItem` | 19 | `GMenuItem` (model) | ⛔ | |
| `GtkMenuShell` | 14 | — | ⛔ | |
| `GtkCheckMenuItem` | 10 | stateful `GSimpleAction` + menu item | ⛔ | Already expressible: `GSimpleAction` with boolean state ✅. |
| `GtkSeparatorMenuItem` | 1 | menu-model section | ⛔ | |
| `GtkToolbar` | 16 | `GtkBox` w/ `.toolbar` CSS class | ⛔ | Removed in GTK 4. |
| `GtkToolButton` | 11 | `GtkButton` | ⛔ | |
| `GtkToolItem` | 27 | — | ⛔ | |
| `GtkSeparatorToolItem` | 3 | `GtkSeparator` | ⛔ | |
| `GtkButtonBox` | 7 | `GtkBox` | ⛔ | Removed in GTK 4. |
| `GtkAccelGroup` | 1 | `GtkApplication::set_accels_for_action` / `GtkShortcutController` | ⛔ | Both bound: accels for a window, a shortcut controller for one widget. |

## Dialogs

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkDialog` | 13 | `GtkDialog` (dep. 4.10) | 🚫 | `run()` is gone in GTK 4 and dialogs answer in a callback: `GtkAlertDialog`, `GtkFileDialog` and the other async dialogs, a modal `GtkWindow` for content of your own. |
| `GtkMessageDialog` | 6 | `GtkAlertDialog` (4.10+) | ✅ | |
| `GtkAboutDialog` | 33 | `GtkAboutDialog` | ✅ | Still current. |
| `GtkFileChooser` / `GtkFileChooserDialog` | 1 + 45 | `GtkFileDialog` (4.10+) | ✅ | Async API; it uses the file chooser portal where there is one. |
| `GtkFileFilter` | 8 | `GtkFileFilter` | ✅ | |
| `GtkColorChooserDialog` | 6 | `GtkColorDialog` (4.10+) | ✅ | |
| `GtkFontChooserDialog` | 7 | `GtkFontDialog` (4.10+) | ✅ | |
| `GtkAppChooserDialog` | 6 | `GtkAppChooserDialog` (dep. 4.10) | 🚫 | As `GtkAppChooserButton`. |
| `GtkRecentChooserDialog` | 33 | — | ⛔ | Recent-files API removed in GTK 4. |

## Text view

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkTextView` | 63 | `GtkTextView` | ✅ | Largely unchanged; `GdkEvent`-based methods and `add_child_in_window` differ. |
| `GtkTextBuffer` | 69 | `GtkTextBuffer` | ✅ | Unchanged, except pixbuf inserts → `GdkPaintable`. |
| `GtkTextIter` | 83 | `GtkTextIter` | ✅ | Boxed type — port via `src/core/boxed.cpp`. |
| `GtkTextMark` | 7 | `GtkTextMark` | ✅ | |
| `GtkTextTag` | 6 | `GtkTextTag` | ✅ | |
| `GtkTextTagTable` | 6 | `GtkTextTagTable` | ✅ | |
| `GtkWrapMode` | 0 | `GtkWrapMode` enum | ✅ | Becomes a PHP enum in the stub. |

## Tree / list model stack

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkTreeView` | 38 | `GtkColumnView` / `GtkListView` | ✅ | `GtkTreeView` still exists in 4.x but is **deprecated since 4.10**. Recommendation: bind the list-model stack instead. |
| `GtkTreeViewColumn` | 28 | `GtkColumnViewColumn` | ✅ | |
| `GtkTreeModel` | 6 | `GListModel` | ✅ | |
| `GtkListStore` | 25 | `GListStore` / `GtkStringList` | ✅ | |
| `GtkTreeStore` | 17 | `GtkTreeListModel` | ✅ | |
| `GtkTreeIter` | 1 | `GtkTreeIter` (dep. 4.10) | 🚫 | No iterator concept in `GListModel`: an item is addressed by its position (`GListModel::get_item`). |
| `GtkTreeSelection` | 20 | `GtkSelectionModel` (`GtkSingleSelection`, `GtkMultiSelection`) | ✅ | |
| `GtkTreeSortable` | 4 | `GtkSortListModel` + `GtkSorter` | ✅ | |
| `GtkCellRenderer` (+ `Text`, `Toggle`, `Pixbuf`, `Combo`) | 3 + 2 + 7 + 1 + 1 | `GtkListItemFactory` (`GtkSignalListItemFactory`, `GtkBuilderListItemFactory`) | 🟡 | Cell renderers are deprecated in 4.10 and not bound; the factory model replaces them. `GtkBuilderListItemFactory` is not bound yet, `GtkSignalListItemFactory` is. |

## Styling / builder / clipboard

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkCssProvider` | 16 | `GtkCssProvider` | ✅ | `load_from_data` signature changed (no length/GError out-param in 4.12+). |
| `GtkStyleContext` | 79 | `GtkStyleContext` (dep. 4.10) | 🚫 | Most of it is gone in GTK 4 and the rest, but for the display-wide providers, is deprecated in 4.10: CSS classes with `GtkWidget::add_css_class` / `remove_css_class`, a stylesheet with `Gtk::add_provider_for_display()`. |
| `GtkWidgetPath` | 39 | — | ⛔ | Removed in GTK 4. |
| `GtkBuilder` | 26 | `GtkBuilder` | ✅ | GTK 4 `.ui` syntax. `connect_signals` is replaced by `GtkBuilderScope`: `set_handlers(['on_click' => fn])` **before** `add_from_string()`, because GTK connects while parsing. `new_from_*` is not bound (it aborts the process on a bad document; `add_from_*` throws a `GError`); the string parsers take no length. `<template>` is not supported. |
| `GtkClipboard` | 26 | `GdkClipboard` | ✅ | Async, `GdkContentProvider`-based. Bound: `set_text`/`set_texture` and the `read_text`/`read_texture` async pair. The typed `GValue`/`GdkContentProvider` payloads follow with drag and drop (wave 3b). GDK owns the clipboards - `GdkDisplay::get_clipboard()`, never `new`. |
| `GtkIconTheme` | 8 | `GtkIconTheme` | ✅ | Returns `GtkIconPaintable` now (`lookup_icon()`); the paintable is the theme's to create. `Gio.Icon` overloads (`has_gicon`, `lookup_by_gicon`) stay unbound. |
| `GtkLogSuppression` | 0 | — | ⛔ | php-gtk3-specific helper. |

## Printing

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GtkPrintSettings` | 74 | `GtkPrintSettings` | ✅ | Unchanged in GTK 4. |
| `GtkPageSetup` | 25 | `GtkPageSetup` | ✅ | Unchanged. |
| `GtkPaperSize` | 24 | `GtkPaperSize` | ✅ | Boxed type. |

## Gdk (`src/Gdk/`)

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `GdkRGBA` | 4 | `GdkRGBA` | ✅ | Boxed type with `parse`, `to_string`, `equal`, `is_opaque` + `r/g/b/a` fields. Richer than php-gtk3's. |
| — | — | `GdkRectangle` | ✅ | New in php-gtk4 (`intersect`, `union`, `contains_point`, `equal`). |
| `GdkDisplay` | 5 | `GdkDisplay` | ✅ | `get_monitors()` returns a `GListModel` in GTK 4. |
| `GdkMonitor` | 5 | `GdkMonitor` | ✅ | `get_geometry`, `get_width_mm`; `get_workarea` removed in GTK 4. GDK owns them (`GdkDisplay::get_monitors()`): a standalone one answers NULL from `get_display()`, so `new` is refused. |
| `GdkScreen` | 4 | — | ⛔ | Removed in GTK 4; use `GdkDisplay`. |
| `GdkVisual` | 6 | — | ⛔ | Removed in GTK 4. |
| `GdkWindow` | 10 | `GdkSurface` | ✅ | Much smaller API; most methods (`maximize`, `get_children`, `get_default_root_window`) are gone. Reached through `GtkNative::get_surface()`; GDK creates it, so `new` and PHP subclasses are refused (they abort inside GDK). |
| `GdkDrawable` | 0 | — | ⛔ | Removed long ago. |
| `GdkCursor` | 7 | `GdkCursor` | ✅ | `new_from_name`, `new_from_texture`; `get_cursor_type` removed. An unknown name is still a cursor - GDK resolves it against the theme when a surface uses it. |
| `GdkPixbuf` | 21 | `GdkTexture` / `GdkPaintable` | ✅ | GdkPixbuf still exists as a library but GTK 4 widgets want `GdkPaintable`. |
| `GdkPixbufFormat` | 1 | `GdkPixbufFormat` | ✅ | |
| `GdkEvent` | 3 | `GdkEvent` | ✅ | Opaque and read-only in GTK 4: typed getters, a subclass per kind that has getters of its own (`GdkButtonEvent`, `GdkKeyEvent`, …; a motion event is a plain `GdkEvent`), handed out by `GtkEventController::get_current_event()` and `GtkGesture::get_last_event()`. |
| `GdkEventButton/Key/Motion/Scroll/Crossing/Focus/Configure/Touch/Any` | 8×2 | event controllers | ⛔ | **The event unions are gone.** GTK 4 uses `GtkEventControllerKey`, `GtkGestureClick`, `GtkEventControllerMotion`, `GtkEventControllerScroll`, `GtkEventControllerFocus`, all bound. |
| `GdkThreads` | 1 | `g_idle_add` | ⛔ | `GLib::idle_add()` ✅ covers it. |
| `Gdk::test_simulate_button` | 1 | — | ⛔ | GTK 3 test API. |

## Pango (`php-gtk3/src/Pango/`)

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `PangoLayout`, `PangoContext`, `PangoAttrList`, `PangoLayoutLine`, `PangoWrapMode` | 18 | `PangoLayout` / `PangoContext` / `PangoAttrList` / `PangoLayoutLine` / `PangoWrapMode` | 🟡 | Pango is unchanged between GTK 3 and 4 and bound with the drawing cluster. `PangoLayoutLine` is the one leaf still missing — it costs `PangoLayout::get_line*()`/`get_lines*()` (`gen/report.md`). |

## Out of scope / later milestones

| php-gtk3 class | gtk3 methods | GTK 4 replacement | php-gtk4 | Notes |
| --- | ---: | --- | :---: | --- |
| `WebKitWebView` (+ `_Unix`, `_Windows`) | 17 | `WebKitWebView` (WebKitGTK 6.0) | ✅ | Linux only, in a build with `--enable-gtk4-webkit`: the view, its settings, context, network session, user content, find controller, downloads, policy decisions, permission requests and JavaScriptCore's `JSCContext`/`JSCValue` (`evaluate_javascript()` answers with one). No Windows counterpart yet (WebView2 is the plan). |
| `GtkWebView` | 0 | — | 🧩 | php-gtk3 shim. |
| `GtkSourceView`, `GtkSourceBuffer`, `GtkSourceLanguage`, `GtkSourceLanguageManager` | 48 | GtkSourceView 5 | 🧩 | Separate library; not planned for the first milestones. |
| `GladeApp`, `GladeDesignView`, `GladeEditor`, `GladePalette`, `GladeProject`, `GladeWidget` | 33 | — | 🧩 | libgladeui has no GTK 4 release; drop. |
| `WnckScreen`, `WnckWindow`, `WnckClassGroup` | 20 | — | ⛔ | libwnck is X11-only and not part of the GTK 4 story. |
| `GtkosxApplication` | 19 | — | ⛔ | macOS integration; Linux is the primary target (docs/DESIGN.md). |
| `Cef` | 0 | — | ⛔ | Empty in php-gtk3. |

---

## Recommended port order

This order was the wave plan (gen/README.md): each wave is an allow-list for the
generator, reviewed as a draft, hand-finished through overrides/promotion, merged with CI green.

1. **Layout containers** — `GtkBox` ✅ and `GtkWidget::set_hexpand`/`set_vexpand` ✅ are done (they
   are what turned `examples/demo.php` into an application); `GtkScrolledWindow` is next and is what
   the demo's sidebar needs, then `GtkGrid`, `GtkPaned`, `GtkFrame` and the remaining `GtkWidget`
   layout methods (`set_margin_*`).
2. **Controls** — `GtkEntry`/`GtkEditable`, `GtkCheckButton`, `GtkToggleButton`, `GtkSpinButton`,
   `GtkScale`, `GtkProgressBar`, `GtkImage`, `GtkSpinner`.
3. **Event controllers** — `GtkEventControllerKey`, `GtkGestureClick`,
   `GtkEventControllerMotion`. This is the replacement for the whole `GdkEvent*` family and is the
   single biggest behavioural gap versus php-gtk3.
4. **Menus/actions** — `GMenu`/`GMenuItem`, `GtkPopoverMenu`, `GtkPopoverMenuBar`, `GtkMenuButton`,
   `GtkHeaderBar`, `GtkApplication::set_accels_for_action`.
5. **Dialogs** — `GtkAlertDialog`, `GtkFileDialog`, `GtkAboutDialog` (async API, no `run()`).
6. **Text** — `GtkTextView` + `GtkTextBuffer` + `GtkTextIter` (boxed).
7. **List models** — `GListModel`, `GListStore`, `GtkStringList`, `GtkSingleSelection`,
   `GtkListView`, `GtkColumnView`, `GtkSignalListItemFactory`. Do **not** port `GtkTreeView`.
8. **Styling / builder** — `GtkCssProvider`, `GtkBuilder`.
9. Optional/later: printing, WebKitGTK 6, GtkSourceView 5. (`GdkClipboard` landed with wave 8,
   its typed payloads with wave 3b.)

Each entry follows the four-part definition of done in CLAUDE.md: implementation + registration,
tests, stub + regenerated arginfo/IDE stub, and its own `examples/<Class>.php`.
