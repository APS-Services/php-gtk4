<?php

/**
 * What the generator reads and what it considers in scope.
 *
 * Part of gen/gir.php, the GObject-Introspection generator (docs/DESIGN.md);
 * gen/README.md describes the flow. Split out of the 3 200-line original on 2026-08-30.
 */

declare(strict_types=1);

namespace PhpGtk4\Gen;

const GIR_DIRS = ['/usr/share/gir-1.0', '/usr/lib/x86_64-linux-gnu/gir-1.0', '/usr/lib64/gir-1.0'];
const GIR_FILES = ['GLib-2.0', 'GObject-2.0', 'Gio-2.0', 'cairo-1.0', 'Pango-1.0', 'Graphene-1.0',
    'GdkPixbuf-2.0', 'Gdk-4.0', 'Gsk-4.0', 'Gtk-4.0', 'Soup-3.0', 'JavaScriptCore-6.0', 'WebKit-6.0'];
const GTK_FLOOR = '4.14';           // API newer than this is skipped in this wave

/**
 * Namespaces that compile only when a configure feature is on: namespace -> the feature's name in
 * Gtk4\FEATURES, its config.h macro and the header its C API lives in. Everything the generator
 * emits for such a namespace is gated on that macro: its arginfo include and its MINIT block sit
 * under `#ifdef`, its .cpp files are what config.m4 / config.w32 leave out of the source glob
 * without the flag (and ci.sh's clang-tidy skips when the headers are absent), and its smoke
 * tests skip themselves when the feature is not built (tests/Features.php names the same
 * namespaces by class prefix). The .gir still has to be installed wherever the generator runs:
 * gir1.2-webkit-6.0 comes with libwebkitgtk-6.0-dev.
 */
const CONDITIONAL_NAMESPACES = [
    'JavaScriptCore' => ['feature' => 'webkit', 'macro' => 'PHPGTK_WITH_WEBKIT', 'include' => '<jsc/jsc.h>'],
    'WebKit' => ['feature' => 'webkit', 'macro' => 'PHPGTK_WITH_WEBKIT', 'include' => '<webkit/webkit.h>'],
    // libsoup is WebKitGTK's HTTP library and reaches PHP only through it (cookies and the
    // headers of a request or response), so it is gated on the same feature - and needs nothing
    // of its own in config.m4: webkitgtk-6.0's pkg-config already carries -lsoup-3.0 and the
    // include path, and libwebkitgtk-6.0-dev depends on libsoup-3.0-dev for the GIR.
    'Soup' => ['feature' => 'webkit', 'macro' => 'PHPGTK_WITH_WEBKIT', 'include' => '<libsoup/soup.h>'],
];
const PHP_NAMESPACE = 'Gtk4';

/**
 * Interfaces whose implementations are backend-private classes below a bound base class:
 * qname -> the base. The generated fallback (`<Iface>Object`) extends that base instead of
 * GObject, and wrap() hands it out for an instance of the base that implements the interface
 * (core/object.cpp refine): a GtkWindow's surface is a GdkX11Toplevel/GdkWaylandToplevel, GIR
 * knows neither, and without this `get_surface()` answered with a bare GdkSurface that could
 * not `minimize()`.
 */
const INTERFACE_FALLBACK_BASE = [
    'Gdk.Toplevel' => 'Gdk.Surface',
    'Gdk.Popup' => 'Gdk.Surface',
];
const INT_TYPES = '/^g(u?int(8|16|32|64)?|size|ssize|u?long|u?short|unichar|u?char)$/';

/**
 * Boxed records whose values point into a GObject: qname -> the C accessor for that owner.
 * The generated registration hands it to core/boxed, and the handle refs the owner for its
 * lifetime - a GtkTextIter whose buffer the script dropped dangled into freed memory.
 */
/**
 * GType / cast macro pairs that do not follow the `<PREFIX>_TYPE_<NAME>` spelling macroParts()
 * derives: cairo-gobject names its boxed GTypes CAIRO_GOBJECT_TYPE_*.
 */
const TYPE_MACROS = [
    'cairo.Surface' => ['CAIRO_GOBJECT_TYPE_SURFACE', 'CAIRO_SURFACE'],
    'cairo.Context' => ['CAIRO_GOBJECT_TYPE_CONTEXT', 'CAIRO_CONTEXT'],
    'Gsk.RoundedRect' => ['PHPGTK_TYPE_GSK_ROUNDED_RECT', 'GSK_ROUNDED_RECT'],
    'Pango.Rectangle' => ['PHPGTK_TYPE_PANGO_RECTANGLE', 'PANGO_RECTANGLE'],
    // "Point3D" splits into POINT3_D; graphene spells it in one piece
    'Graphene.Point3D' => ['GRAPHENE_TYPE_POINT3D', 'GRAPHENE_POINT3D'],
    'GdkPixbuf.PixbufFormat' => ['gdk_pixbuf_format_get_type()', 'GDK_PIXBUF_FORMAT'],  // no macro in gdk-pixbuf-io.h
    // WebKitNetworkProxySettings.h spells its GType macro with the prefix doubled.
    'WebKit.NetworkProxySettings' => ['WEBKIT_TYPE_NETWORK_NETWORK_PROXY_SETTINGS', 'WEBKIT_NETWORK_PROXY_SETTINGS'],
];

/** The header a GType macro is defined in, where it is not one GTK's headers bring (Header). */
const TYPE_MACRO_HEADERS = [
    'cairo.Surface' => '<cairo-gobject.h>',
    'cairo.Context' => '<cairo-gobject.h>',
    'Gsk.RoundedRect' => '"Gsk/GskRoundedRectType.h"',
    'Pango.Rectangle' => '"Pango/PangoRectangleType.h"',
];

/**
 * Boxed records whose GIR lists fields the C header keeps private (an opaque struct): no field
 * properties, no constructor from fields - methods only.
 */
const OPAQUE_RECORDS = ['GdkPixbuf.PixbufFormat'];

/**
 * Records GIR gives no GType (no glib:get-type) that the binding registers a boxed type for by
 * hand, so that generated signatures can take and return them like any boxed record:
 * qualified name => [glib:type-name to assume, the get-type function]. The class itself is
 * hand-written (gen/handwritten.txt); TYPE_MACROS names the macro.
 */
const SYNTHETIC_GTYPES = [
    'Gsk.RoundedRect' => ['GskRoundedRect', 'phpgtk::gsk_rounded_rect_php_type'],
    'Pango.Rectangle' => ['PangoRectangle', 'phpgtk::pango_rectangle_php_type'],
];

const BOXED_OWNERS = [
    'Gtk.TextIter' => 'gtk_text_iter_get_buffer',
];

/**
 * Other slots of the class to take over when PHP overrides this one. GMenu indexes its item array
 * without a bound, so a PHP count above its own needs the bounded thunks of the two slots that read it.
 * GTK reads an item's section from both link slots, so one PHP answers has to be in the other.
 */
const VFUNC_INSTALLED_WITH = [
    'Gio.MenuModel.get_n_items' => ['get_item_attributes', 'get_item_links'],
    'Gio.MenuModel.get_item_link' => ['get_item_links'],
];

/** GMenuModel refuses `new` (gen/skip.txt); its slots are overridden from a subclass of GMenu. */
const MENU_MODEL_SLOT_NOTE = 'GMenuModel itself cannot be subclassed (its constructor is private); '
    . 'override this from a PHP subclass of `GMenu`, which fills the slot natively.';

/**
 * Caveats appended to a generated `vfunc_<name>()` docblock: "Ns.Type.vfunc" -> the sentence.
 * For slots GTK does not always route through the class struct, so that an override which
 * silently never runs is documented rather than discovered.
 */
const VFUNC_NOTES = [
    'Gtk.Widget.size_allocate' => 'gtk_widget_allocate() hands a widget that has one to the '
        . 'layout manager instead of to this slot, so an override on a GtkBox, GtkOverlay or any '
        . 'other subclass whose class_init installs a layout manager never runs. GtkWindow, '
        . 'GtkDrawingArea and a direct GtkWidget subclass have none and do reach it.',
    'Gtk.Widget.measure' => 'A widget that has a layout manager is measured by it and never '
        . 'reaches this slot, exactly as with `vfunc_size_allocate()`.',
    'Gio.MenuModel.get_n_items' => MENU_MODEL_SLOT_NOTE,
    'Gio.MenuModel.is_mutable' => MENU_MODEL_SLOT_NOTE,
    'Gio.MenuModel.get_item_link' => MENU_MODEL_SLOT_NOTE,
    'Gio.MenuModel.get_item_attribute_value' => MENU_MODEL_SLOT_NOTE
        . ' What GTK shows of an item it reads from `vfunc_get_item_attributes()`, not from here.',
];

/** Where the web view settings below are explained together (SECURITY.md). */
const WEB_SECURITY_SEE = 'See "Loading untrusted content in a web view" in php-gtk4\'s SECURITY.md.';

/**
 * Warnings appended to a generated method's docblock, so an IDE shows them where the call is
 * written: "Ns.Type.method" -> the sentence. For calls that switch off a protection GIR's one-line
 * summary does not mention. A method written in gen/overrides carries its warning in its own
 * docblock instead.
 */
const METHOD_NOTES = [
    'WebKit.Settings.set_disable_web_security' => 'Security: `true` turns off the same-origin policy, '
        . 'so every page can read and script every other origin. For debugging only. ' . WEB_SECURITY_SEE,
    'WebKit.Settings.set_allow_universal_access_from_file_urls' => 'Security: `true` lets a page loaded '
        . 'from a `file://` URL read content from any origin. ' . WEB_SECURITY_SEE,
    'WebKit.Settings.set_allow_file_access_from_file_urls' => 'Security: `true` lets a page loaded from a '
        . '`file://` URL read other local files. ' . WEB_SECURITY_SEE,
    'WebKit.Settings.set_enable_developer_extras' => 'Security: `true` gives whoever uses the application '
        . 'the Web Inspector, which runs script in any loaded page and reads its cookies and storage. '
        . 'For development only. ' . WEB_SECURITY_SEE,
    'WebKit.NetworkSession.set_tls_errors_policy' => 'Security: `WebKitTLSErrorsPolicy::Ignore` loads '
        . 'HTTPS pages whose certificate is invalid or forged, which leaves TLS without its point. Keep '
        . '`Fail`, the default. ' . WEB_SECURITY_SEE,
    'WebKit.NetworkSession.allow_tls_certificate_for_host' => 'Security: trusts $certificate for $host '
        . 'whatever is wrong with it; pass only one the user accepted for that host. ' . WEB_SECURITY_SEE,
    'WebKit.WebContext.set_automation_allowed' => 'Security: `true` lets a WebDriver automation session '
        . 'control the web views of this context. For testing only. ' . WEB_SECURITY_SEE,
    'WebKit.WebContext.add_path_to_sandbox' => 'Security: widens the web process sandbox, so web content '
        . '(and an exploit in it) reaches $path; writable unless $read_only is `true`. ' . WEB_SECURITY_SEE,
    'WebKit.Download.set_destination' => 'Security: the path is used as given; a file name taken from '
        . 'the server (the `decide-destination` signal\'s suggestion) is untrusted input. ' . WEB_SECURITY_SEE,
    'WebKit.Download.set_allow_overwrite' => 'Security: `true` lets the download replace an existing '
        . 'file at its destination. ' . WEB_SECURITY_SEE,
    'WebKit.UserContentManager.add_script' => 'Security: the script runs with the full rights of every '
        . 'page it is injected into; never build its source from untrusted data. ' . WEB_SECURITY_SEE,
];


/**
 * Thunks returning a GVariant convert the PHP value against the type the object declares for
 * it, when the interface has a slot that names one: "Ns.Type.vfunc" -> the C expression of that
 * `const GVariantType *` (the thunk's arguments are in scope). A slot not listed here infers
 * the type from the value (core/variant).
 */
const VFUNC_VARIANT_TYPE = [
    'Gio.Action.get_state' => 'g_action_get_state_type(G_ACTION(self))',
    'Gio.ActionGroup.get_action_state' => 'g_action_group_get_action_state_type(G_ACTION_GROUP(self), action_name)',
];

/**
 * Returns GIR does not mark nullable but that really are: C identifier -> why. The declared
 * return type is a promise the engine never verifies (CLAUDE.md, "The declared type is a
 * promise the engine does not keep"), so a getter that answers NULL under a non-nullable
 * declaration is a lie PHPStan believes. Found by `TypeDeclarationTest`, which calls every
 * arg-less getter and compares.
 */
const NULLABLE_RETURNS = [
    // A GType of 0 (G_TYPE_INVALID) is no type: none in common, no type of that name
    'gdk_content_formats_match_gtype' => 'G_TYPE_INVALID when the two sets have no type in common',
    'gtk_builder_get_type_from_name' => 'G_TYPE_INVALID for a name no type answers to',
    // GLib's own docs say so ("If the identifier cannot be loaded, NULL is returned"), and the
    // Windows job proved it: without an IANA database g_time_zone_new_identifier('Europe/Berlin')
    // is NULL, and the non-nullable declaration made that a fatal on a value GLib documents.
    'g_time_zone_new_identifier' => 'NULL for an identifier the platform cannot resolve',
    // Factories whose NULL is an answer, not a refused precondition (no CRITICAL comes with it):
    // they stay nullable rather than throw the refusal Error the other factories do.
    'jsc_value_new_from_json' => 'NULL for JSON that does not parse (the reason is the context\'s exception)',
    'gtk_paper_size_new_from_gvariant' => 'NULL for a dictionary without the size keys',
    // A context carries a language only once one is set on it; a fresh one answers NULL, which
    // TypeDeclarationTest caught the moment PangoLanguage was bound.
    'pango_context_get_language' => 'NULL until set_language()',
    'gtk_print_dialog_get_page_setup' => 'NULL until set_page_setup()',
    'gtk_print_dialog_get_print_settings' => 'NULL until set_print_settings()',
    'gtk_print_operation_get_default_page_setup' => 'NULL until set_default_page_setup()',
    'gtk_print_operation_get_print_settings' => 'NULL until set_print_settings()',
    // GTK's documentation says "or NULL"; GIR (4.14 to 4.18 at least) misses the nullable
    'gtk_text_view_get_extra_menu' => 'NULL until set_extra_menu()',
    // priv->widget is NULL until gtk_event_controller_set_widget(); a controller that has not
    // been handed to gtk_widget_add_controller() yet answers NULL, and PHP can hold one.
    'gtk_event_controller_get_widget' => 'NULL until the controller is added to a widget',
    // both answer NULL, without a CRITICAL, for a widget that is not a child of the container
    'gtk_stack_get_page' => 'NULL for a widget that is not a child of the stack',
    'gtk_notebook_get_page' => 'NULL for a widget that is not a page of the notebook',
    // WebKit: what only a load fills in.
    'webkit_web_view_get_main_resource' => 'NULL until a load has started',
    'webkit_web_view_get_favicon' => 'NULL until the page has one',
    'webkit_context_menu_first' => 'NULL for an empty menu',
    'webkit_context_menu_last' => 'NULL for an empty menu',
    'webkit_context_menu_get_event' => 'NULL for a menu PHP built (only ::context-menu hands one out with an event)',
    'webkit_context_menu_item_get_submenu' => 'NULL for an item without a submenu',
    'webkit_context_menu_item_get_gaction' => 'NULL for a separator and for a stock action',
    'webkit_print_operation_get_page_setup' => 'NULL until set_page_setup()',
    'webkit_print_operation_get_print_settings' => 'NULL until set_print_settings()',
    'webkit_web_inspector_get_web_view' => 'NULL until the inspector is shown',
    // A request PHP built with new WebKitURIRequest($uri) is not attached to a message yet
    // and has no headers at all; WebKit documents neither the NULL nor a (nullable).
    'webkit_uri_request_get_http_headers' => 'NULL for a request that is not being sent',
    // a credential built from a user name and password carries no certificate
    'webkit_credential_get_certificate' => 'NULL unless the credential was made for a certificate',
    // Found by the sweeps on the objects GtkInstances::capture() keeps (WebKitGTK 2.52).
    'webkit_download_get_response' => 'NULL until the download has a response',
    'webkit_uri_response_get_http_headers' => 'NULL for a response that did not come over HTTP',
    'webkit_uri_scheme_request_get_http_body' => 'NULL for a request without a body',
    'webkit_file_chooser_request_get_mime_types_filter' => 'NULL for a file input without accept',
];

/**
 * Parameters GIR marks nullable that the C function refuses with a `g_return_if_fail()`:
 * "<c identifier>.<param>" -> why. Same problem as {@see NULLABLE_RETURNS} from the other
 * side - a `?callable` in the stub tells the script null is a legal "fire and forget", and
 * these four answer with a CRITICAL and no read. Dropping the `?` makes it an ordinary
 * TypeError at the boundary. Found by `RobustnessTest`, which passes null to every parameter
 * that admits it.
 */
/**
 * `filename` parameters the callee resolves itself, as `<C identifier>.<param>`. Every other
 * filename is made absolute against PHP's own cwd before the C library sees it (php_gtk4.h,
 * absolute_filename) - but g_key_file_load_from_data_dirs() looks the file up *in* the XDG data
 * directories and asserts on an absolute path, so for these the argument goes as it was given.
 */
const CALLEE_RESOLVED_FILENAMES = [
    'g_key_file_load_from_data_dirs.file' => true,
    'g_key_file_load_from_dirs.file' => true,
];

/**
 * The mirror of {@see NON_NULLABLE_PARAMS}: parameters GIR does *not* mark nullable that the C
 * function does take NULL for, as `<C identifier>.<param>` -> why. Without the `?` the binding
 * is stricter than GTK and PHP cannot say "back to the default", which is what NULL means here.
 */
const NULLABLE_PARAMS = [
    // `priv->tabs = tabs ? pango_tab_array_copy (tabs) : NULL;` - NULL restores the default tab
    // stops, exactly as on GtkLabel and GtkEntry, whose annotations GIR does carry
    'gtk_text_view_set_tabs.tabs' => 'NULL restores the default tab stops',
];

const NON_NULLABLE_PARAMS = [
    // GIR says nullable, Pango asserts `desc != NULL` and leaves the context unchanged
    'pango_context_set_font_description.desc' => 'pango_context_set_font_description()'
        . ' asserts on a null description',
    'gdk_pixbuf_get_file_info_async.callback' => 'asserts callback != NULL',
    // GIR says nullable, GIO asserts: an empty body is set_body("")
    'g_notification_set_body.body' => "g_notification_set_body: assertion 'body != NULL'",
    'gdk_clipboard_read_async.callback' => 'gdk_clipboard_read_async: assertion callback != NULL',
    'gdk_clipboard_read_text_async.callback' => 'gdk_clipboard_read_text_async: assertion callback != NULL',
    'gdk_clipboard_read_value_async.callback' => 'gdk_clipboard_read_value_async: assertion callback != NULL',
    // the same g_return_if_fail() in gdkdrop.c (GTK 4.14.5); no test reaches a GdkDrop outside a real drop
    'gdk_drop_read_value_async.callback' => 'gdk_drop_read_value_async: assertion callback != NULL',
    'gdk_clipboard_read_texture_async.callback' => 'gdk_clipboard_read_texture_async: assertion callback != NULL',
    'gdk_clipboard_store_async.callback' => 'gdk_clipboard_store_async: assertion callback != NULL',
    // GIR says nullable, JavaScriptCore dereferences it: a SIGSEGV inside
    // jsc_value_object_define_property_data() (RobustnessTest under gdb, 2026-09-07).
    'jsc_value_object_define_property_data.property_value' => 'a NULL value is a SIGSEGV inside JSC',
    // the filter store's five async calls: assertion 'callback' failed
    'webkit_user_content_filter_store_fetch_identifiers.callback' => "assertion 'callback' failed",
    'webkit_user_content_filter_store_load.callback' => "assertion 'callback' failed",
    'webkit_user_content_filter_store_remove.callback' => "assertion 'callback' failed",
    'webkit_user_content_filter_store_save.callback' => "assertion 'callback' failed",
    'webkit_user_content_filter_store_save_from_file.callback' => "assertion 'callback' failed",
    // gdk_drop_read_async() has the same signature and very likely the same precondition, but a
    // GdkDrop needs a real drag from another client and no test can reach one (DragDropTest,
    // testTheseAreGdksToCreateNotPhps), so there is no evidence for a line here. Every entry in
    // this table is a precondition that was *observed* firing; add it when a drag test can show
    // one, not by symmetry.
];

/**
 * Members whose returned object must not outlive the object it came from: C identifier -> why.
 * The generated method calls `object_hold_owner(return_value, ZEND_THIS)`, so the returned
 * handle keeps `$this`'s handle alive - the object counterpart of {@see BOXED_OWNERS}, and the
 * reason it is held between the handles rather than the GObjects is in src/core/object.h.
 *
 * Each line is a use-after-free the ASan build reproduces without it: the returned object keeps
 * a bare pointer into its owner, so `new GtkStack()->get_pages()` (owner dropped on the same
 * line) reads freed memory - `get_n_items()` answered 497 - and a composite widget's internal
 * child measures through its parent's private struct.
 *
 * Only `$this` can be named as the owner, so the sibling walk cannot be expressed here:
 * `get_next_sibling()`'s result belongs to the shared parent, not to the receiver. That gap was
 * measured rather than assumed - reaching a sibling through the eight composite widgets that
 * have one, dropping everything that holds the parent and then calling every arg-less getter on
 * the orphan (and on its own next sibling) is clean under ASan+UBSan, so nothing needs the
 * owner-expression form BOXED_OWNERS has. Re-measure before adding one.
 */
const RETURNS_HOLD_SELF = [
    'gtk_stack_get_pages' => 'GtkStackPages keeps a bare GtkStack pointer (the stack holds only a weak one back)',
    'gtk_widget_get_first_child' => 'a composite widget hands out private children that measure through its own struct',
    'gtk_widget_get_last_child' => 'a composite widget hands out private children that measure through its own struct',
    'gtk_accessible_get_first_accessible_child' => 'on a widget it is the first child widget: the same private '
        . 'children as gtk_widget_get_first_child()',
];

/**
 * RETURNS_HOLD_SELF for an object `$this` holds a reference on and that keeps only a bare pointer
 * back, read in its dispose: the result outliving its owner ended the process when PHP dropped
 * it. The handle also gives up its toggle reference (object_borrow_from_owner(), core/object.h),
 * which would close a cycle through C that nothing collects before request shutdown. Final
 * classes only.
 */
const RETURNS_OWNED_BY_SELF = [
    'webkit_web_view_get_find_controller' => 'the find controller\'s dispose reads its web view',
    'webkit_network_session_get_cookie_manager' => 'the cookie manager\'s dispose reads its session',
];

/**
 * Widget parameters GTK requires to be in a particular place, as `<C identifier>.<param>` ->
 * the relation: `parent` (a child of `$this`), `page` (a page of this notebook), or
 * `child-of:<param>` (a child of the widget in another parameter). GTK checks each with a
 * g_return_if_fail() - a CRITICAL and the call silently not happening - so the generator emits
 * the check first and raises a LogicException naming the argument (the handle is in the wrong
 * state for the call, CLAUDE.md's vocabulary). Every line retired an entry from
 * tests/robustness-criticals.txt; the message GTK printed is what decided the relation.
 */
const CHILD_PARAMS = [
    'gtk_box_reorder_child_after.child' => 'parent',
    'gtk_box_reorder_child_after.sibling' => 'parent',
    'gtk_box_insert_child_after.sibling' => 'parent',
    'gtk_fixed_move.widget' => 'parent',
    'gtk_fixed_set_child_transform.widget' => 'parent',
    'gtk_fixed_get_child_position.widget' => 'parent',
    'gtk_fixed_get_child_transform.widget' => 'parent',
    'gtk_overlay_set_clip_overlay.widget' => 'parent',
    'gtk_overlay_set_measure_overlay.widget' => 'parent',
    'gtk_overlay_get_clip_overlay.widget' => 'parent',
    'gtk_overlay_get_measure_overlay.widget' => 'parent',
    'gtk_grid_attach_next_to.sibling' => 'parent',
    'gtk_grid_insert_next_to.sibling' => 'parent',
    'gtk_grid_query_child.child' => 'parent',
    'gtk_notebook_reorder_child.child' => 'page',
    'gtk_notebook_set_tab_label.child' => 'page',
    'gtk_notebook_set_tab_label_text.child' => 'page',
    'gtk_notebook_set_menu_label.child' => 'page',
    'gtk_notebook_set_menu_label_text.child' => 'page',
    'gtk_notebook_set_tab_reorderable.child' => 'page',
    'gtk_notebook_set_tab_detachable.child' => 'page',
    'gtk_notebook_get_menu_label.child' => 'page',
    'gtk_notebook_get_menu_label_text.child' => 'page',
    'gtk_notebook_get_tab_reorderable.child' => 'page',
    'gtk_notebook_get_tab_detachable.child' => 'page',
    'gtk_text_view_move_overlay.child' => 'grandchild',  // overlays sit in the view's centre child
    'gtk_widget_insert_after.previous_sibling' => 'child-of:parent',
    'gtk_widget_insert_before.next_sibling' => 'child-of:parent',
    'gtk_widget_set_focus_child.child' => 'parent',
    'gtk_widget_snapshot_child.child' => 'parent',
];

/**
 * The buffer a GtkTextIter argument has to be an iterator of, per class whose methods take one:
 * the C expression over `self`, and the ValueError's words for it. GTK only CRITICALs on another
 * buffer's iterator (and answers NULL where the result is not nullable), or works on that buffer
 * instead (insert_range_interactive(), the view's display lines); a class handler reached through
 * a native `vfunc_*()` crashed on it. An iterator made before the buffer's last change is refused
 * too. ITER_PARAMS holds the parameters that differ.
 */
const ITER_BUFFERS = [
    'Gtk.TextBuffer' => ['self', 'this GtkTextBuffer'],
    'Gtk.TextIter' => ['phpgtk::text_iter_buffer(self)', 'the same buffer as this one'],
    'Gtk.TextView' => ['gtk_text_view_get_buffer(self)', "this view's buffer"],
];

/**
 * The Gtk.TextIter methods a stale `$this` does no harm in: they take over or compare the struct.
 * Every other one refuses it (phpgtk::check_text_iter_self()) before it looks at an argument: GTK
 * complained about it or, wherever it asks Pango for the line's attributes, read NULL (a SIGSEGV).
 */
const ITER_STALE_SELF = ['gtk_text_iter_assign', 'gtk_text_iter_equal'];

/** The end of a range: an iterator of the buffer its start is in. */
const ITER_OF_START = ['phpgtk::text_iter_buffer(static_cast<GtkTextIter *>(start_b))', 'the buffer $start is in'];

/** `<C identifier>.<param>` -> what replaces the class's ITER_BUFFERS entry; null: any iterator will do. */
const ITER_PARAMS = [
    'gtk_text_iter_assign.other' => null,  // takes over the other one's buffer
    'gtk_text_iter_equal.rhs' => null,     // another buffer's is just not equal
    // text comes from any buffer with the same tag table (ARG_PRECONDITIONS)
    'gtk_text_buffer_insert_range.start' => ['nullptr', 'a buffer'],
    'gtk_text_buffer_insert_range.end' => ITER_OF_START,
    'gtk_text_buffer_insert_range_interactive.start' => ['nullptr', 'a buffer'],
    'gtk_text_buffer_insert_range_interactive.end' => ITER_OF_START,
    // the handler fills these in (VFUNC_FILLED_IN)
    'klass->extend_selection.start' => null,
    'klass->extend_selection.end' => null,
];

/**
 * The iterators a vfunc is to fill in, and the one they start as: GTK leaves them uninitialised, and
 * wrapping such a one follows a random pointer (closure_marshal() does the same for the signal).
 */
const VFUNC_FILLED_IN = ['Gtk.TextView.extend_selection' => ['start' => 'location', 'end' => 'location']];

/**
 * Widget parameters of a widget's method that may be `$this` or one of its ancestors, as
 * `<C identifier>.<param>` -> why. Every other widget parameter of a widget class's method is refused
 * with a LogicException when it is: most of them put the widget inside `$this` (append(),
 * set_child(), pack_start(), attach(), a notebook's tab label, ...), and GTK walks the widget tree
 * without a cycle check - `$box->append($box)` hung, `$window->set_child($window)` ended the
 * process - and the rest want a child of `$this`, which neither is. So a parameter that only names
 * a widget somewhere else is listed here, or the generated check refuses a legitimate call.
 * Every parameter checked so is also refused when it is a window (any GtkRoot), which GTK aborted
 * on once shown (TypeMap::cycleCheck()); one listed here is spared that too.
 * The property side is narrower: phpgtk::property_places_widget() (src/php_gtk4.h) refuses only
 * the properties that place the widget.
 */
const NOT_PLACED_PARAMS = [
    'gtk_widget_compute_bounds.target' => 'coordinates relative to any widget, an ancestor typically',
    'gtk_widget_compute_point.target' => 'coordinates relative to any widget, an ancestor typically',
    'gtk_widget_compute_transform.target' => 'coordinates relative to any widget, an ancestor typically',
    'gtk_widget_is_ancestor.ancestor' => 'the question itself',
    // CHILD_PARAMS keeps the sibling a child of the parent given, where `$this` either already is or is
    // not yet: so it is never an ancestor, and `$this` itself is GTK's no-op
    'gtk_widget_insert_after.previous_sibling' => 'a sibling under the parent given, `$this` a no-op',
    'gtk_widget_insert_before.next_sibling' => 'a sibling under the parent given, `$this` a no-op',
    'gtk_widget_add_mnemonic_label.label' => 'a label elsewhere that activates the widget',
    'gtk_widget_remove_mnemonic_label.label' => 'a label elsewhere that activates the widget',
    'gtk_label_set_mnemonic_widget.widget' => 'the widget it activates, often the button it sits in',
    'gtk_window_set_focus.focus' => 'the window itself may have the focus',
    'gtk_window_set_default_widget.default_widget' => 'a widget the window activates',
    'gtk_popover_set_default_widget.widget' => 'a widget the popover activates',
    'gtk_window_set_transient_for.parent' => 'another window, which GTK checks itself',
    'gtk_check_button_set_group.group' => 'a radio group, not a container',
    'gtk_toggle_button_set_group.group' => 'a radio group, not a container',
    'gtk_stack_switcher_set_stack.stack' => 'the stack it switches, which may hold the switcher',
    'gtk_stack_sidebar_set_stack.stack' => 'the stack it switches, which may hold the sidebar',
    'gtk_search_bar_set_key_capture_widget.widget' => 'the widget whose keys it takes, the window typically',
    'gtk_search_entry_set_key_capture_widget.widget' => 'the widget whose keys it takes, the window typically',
    // lookups whose answer for a widget that is not a child is part of their contract
    'gtk_stack_get_page.child' => 'NULL for a widget that is not a child of the stack',
    'gtk_notebook_get_page.child' => 'NULL for a widget that is not a page of the notebook',
    'gtk_notebook_page_num.child' => '-1 for a widget that is not a page of the notebook',
    'gtk_popover_menu_remove_child.child' => 'FALSE for a widget the menu does not hold',
    'gtk_popover_menu_bar_remove_child.child' => 'FALSE for a widget the menu bar does not hold',
];

/**
 * Widget methods that put `$this` inside the widget in a parameter, C identifier -> that
 * parameter: refused when it is `$this` or one of its descendants (NOT_PLACED_PARAMS' check the
 * other way round).
 */
const SELF_PLACED_UNDER = [
    'gtk_widget_set_parent' => 'parent',
    'gtk_widget_insert_after' => 'parent',
    'gtk_widget_insert_before' => 'parent',
];

/**
 * Predicates several string parameters share, each [the C predicate over `%s` (the `const char *`),
 * the ValueError's wording], for PARAM_VALIDATOR_RULES and PARAM_VALIDATORS.
 */
const VALIDATE_DETAILED_ACTION = ['phpgtk::is_detailed_action(%s)',
    'must be a detailed action: name, name::target or name(value)'];
const VALIDATE_MENU_ATTRIBUTE_NAME = ['phpgtk::valid_menu_attribute_name(%s)',
    'must be a letter followed by letters, digits and dashes'];

/**
 * String parameters GLib validates with a predicate of its own, by rule: `<C identifier>.<param>`
 * glob (fnmatch()) -> predicate, for a parameter that means the same in every function it appears
 * in. GLib asserts them with g_return_if_fail() - a CRITICAL and nothing done - so the generator
 * emits the predicate after check_utf8(). PARAM_VALIDATORS holds the one-off parameters and wins
 * over a rule.
 */
const PARAM_VALIDATOR_RULES = [
    // D-Bus: GLib g_return_if_fail()s on a malformed object path or interface name wherever it
    // takes one, and on a malformed bus name in a proxy's constructors (the same predicates guard
    // the hand-written GDBusConnection calls, gen/overrides)
    'g_dbus_*.object_path' => ['g_variant_is_object_path(%s)', 'must be a D-Bus object path'],
    'g_dbus_*.interface_name' => ['g_dbus_is_interface_name(%s)', 'must be a D-Bus interface name'],
    'g_dbus_proxy_new*.name' => ['g_dbus_is_name(%s)', 'must be a D-Bus name'],
    // g_action_parse_detailed_name() refusing it is a g_error() there, the end of the process; the
    // accel map CRITICALs and GNotification warns on one, and neither keeps it
    '*.detailed_action' => VALIDATE_DETAILED_ACTION,
    '*.detailed_action_name' => VALIDATE_DETAILED_ACTION,
];

/**
 * String parameters GLib validates with a predicate of its own that no rule covers, as
 * `<C identifier>.<param>` -> [the C predicate over `%s`, the ValueError's wording] (see
 * PARAM_VALIDATOR_RULES). Every line retired an entry from tests/robustness-criticals.txt.
 */
const PARAM_VALIDATORS = [
    // WebKit: "Path ... must be created before adding it to the sandbox" / an invalid proxy URI
    'webkit_web_context_add_path_to_sandbox.path' => ['g_file_test(%s, G_FILE_TEST_EXISTS)',
        'must be an existing path'],
    'webkit_network_proxy_settings_add_proxy_for_scheme.proxy_uri' => ['g_uri_is_valid(%s, G_URI_FLAGS_NONE, nullptr)',
        'must be a valid URI'],
    'g_menu_item_get_link.link' => VALIDATE_MENU_ATTRIBUTE_NAME,
    'g_menu_item_set_link.link' => VALIDATE_MENU_ATTRIBUTE_NAME,
    'g_menu_item_set_attribute_value.attribute' => VALIDATE_MENU_ATTRIBUTE_NAME,
    'gtk_application_get_actions_for_accel.accel' => ['gtk_accelerator_parse(%s, nullptr, nullptr)',
        'must be a valid accelerator string (like <Control>q)'],
    'g_application_set_application_id.application_id' => ['g_application_id_is_valid(%s)',
        'must be a valid application id (reverse-DNS, org.example.App)'],
    // WebKit's download writes to a path, which it g_return_if_fail()s absolute
    'webkit_download_set_destination.destination' => ['g_path_is_absolute(%s)', 'must be an absolute path'],
    'g_application_set_resource_base_path.resource_path' => ["%s[0] == '/'",  // not g_str_has_prefix(): a macro here
        'must be an absolute resource path'],
];

const MENU_SHOWS_FEWER = 'vfunc_get_n_items() showed GTK fewer items than the menu stores, and not the one at this'
    . ' position - announce them with items_changed() first';
/**
 * GTK's menu widgets crash on a change to a menu in two shapes (issue 172, GTK bugs: menu_twice_in_bar() and
 * menu_removes_own_page(), core/model): asked of every change a GMenu makes, and of an announced one.
 */
const MENU_TWICE_IN_BAR = ['!menu_twice_in_bar(G_MENU_MODEL(self))', 'the menu is a section twice in a'
    . ' GtkPopoverMenuBar, which GTK crashes on when it changes - use a second menu with the same items for one'];
const MENU_OWN_PAGE = 'the item is a submenu labelled like the submenu it sits in, which a sliding GtkPopoverMenu'
    . ' crashes on when it is removed - give it another label, or show the menu with GtkPopoverMenuFlags::NESTED';
/** SELF_PRECONDITIONS of a GMenu method that changes its end, or an item at `position`. */
const MENU_END_ANNOUNCED = [['stored_change_announced(self, -1, 0)', MENU_SHOWS_FEWER], MENU_TWICE_IN_BAR];
const MENU_POSITION_ANNOUNCED = [['stored_change_announced(self, position, 0)', MENU_SHOWS_FEWER], MENU_TWICE_IN_BAR];

/**
 * Methods whose object must be in a state GLib asserts with g_return_if_fail(): `<C identifier>`
 * -> a list of [the C predicate over `self` that has to hold, the LogicException's wording], asked in
 * order. The handle is in the wrong state for the call (CLAUDE.md's vocabulary).
 */
const SELF_PRECONDITIONS = [
    // On a destroyed X11 surface both reach the server with its gone window: GDK's X error handler
    // then ended the process (SequenceSweepTest, `GdkSurface::request_layout#after-destroy` and
    // `GdkToplevelObject::lower#after-destroy`). Every other GdkSurface/GdkToplevel method survives it.
    'gdk_surface_request_layout' => [['gdk_surface_is_destroyed(self) == FALSE', 'the surface is destroyed']],
    'gdk_toplevel_lower' => [['gdk_surface_is_destroyed(GDK_SURFACE(self)) == FALSE', 'the surface is destroyed']],
    // GLib asserts that the dbus-daemon it spawns started (SequenceSweepTest, `GTestDBus::up#twice`
    // on Windows, which has none)
    'g_test_dbus_up' => [['phpgtk::test_dbus_daemon_found()',
        'there is no dbus-daemon to start - put one on PATH or name it in G_TEST_DBUS_DAEMON']],
    // the stream has to be closed before its buffer can be taken away from it
    'g_memory_output_stream_steal_as_bytes' => [['g_output_stream_is_closed(G_OUTPUT_STREAM(self)) == TRUE',
        'the stream is still open - close() it before taking its bytes']],
    'gtk_paper_size_set_size' => [['gtk_paper_size_is_custom(self)',
        'only a custom paper size (GtkPaperSize::new_custom()) can be resized']],
    'g_application_send_notification' => [['g_application_get_is_registered(self) == TRUE',
        'the application is not registered yet - notifications exist from `startup` on']],
    'g_application_withdraw_notification' => [['g_application_get_is_registered(self) == TRUE',
        'the application is not registered yet - notifications exist from `startup` on']],
    'gtk_application_set_menubar' => [['g_application_get_is_registered(G_APPLICATION(self)) == TRUE',
        'the application is not registered yet - the menubar exists from `startup` on']],
    // GTK reads the announced items again, and with them what an override answers by now
    // shortcut: the items a PHP menu announces as removed are asked as it answers now, after its change; a submenu
    // it removed already is missed. Upgrade when the count memory (model_counted()) keeps the labels too.
    'g_menu_model_items_changed' => [['!menu_is_endless(self)',
        'the menu contains itself or nests more than 1000 deep, through its own links or those of a menu in it'],
        ['!menu_twice_in_bar(self)', MENU_TWICE_IN_BAR[1]],
        ['!menu_removes_own_page(self, position, removed)', MENU_OWN_PAGE]],
    // GMenu announces a change to what it stores itself, at a position GTK may not have when an
    // override of get_n_items() showed it fewer items: a SIGSEGV in its menu tracker. (Prepending
    // is always at a position it has.)
    'g_menu_append' => MENU_END_ANNOUNCED,
    'g_menu_append_item' => MENU_END_ANNOUNCED,
    'g_menu_append_section' => MENU_END_ANNOUNCED,
    'g_menu_append_submenu' => MENU_END_ANNOUNCED,
    'g_menu_remove_all' => [...MENU_END_ANNOUNCED, ['!menu_removes_own_page(G_MENU_MODEL(self), 0, G_MAXINT)',
        MENU_OWN_PAGE]],
    'g_menu_insert' => MENU_POSITION_ANNOUNCED,
    'g_menu_insert_item' => MENU_POSITION_ANNOUNCED,
    'g_menu_insert_section' => MENU_POSITION_ANNOUNCED,
    'g_menu_insert_submenu' => MENU_POSITION_ANNOUNCED,
    'g_menu_remove' => [['stored_change_announced(self, position, 1)', MENU_SHOWS_FEWER], MENU_TWICE_IN_BAR,
        ['!menu_removes_own_page(G_MENU_MODEL(self), position, 1)', MENU_OWN_PAGE]],
    'g_menu_prepend' => [MENU_TWICE_IN_BAR],
    'g_menu_prepend_item' => [MENU_TWICE_IN_BAR],
    'g_menu_prepend_section' => [MENU_TWICE_IN_BAR],
    'g_menu_prepend_submenu' => [MENU_TWICE_IN_BAR],
    // `new PangoContext()` has no font map, so there is nothing to load a font from; Pango asserts
    // `context->font_map != NULL` on the loaders, and get_metrics() walks on to build metrics
    // over a NULL fontset (three more assertions and a g_object_unref(NULL)). A widget's context
    // (GtkWidget::get_pango_context()) or PangoFontMap::create_context() comes with one.
    'pango_context_load_font' => [['pango_context_get_font_map(self) != nullptr',
        'the context has no font map - use a widget\'s context or set_font_map() first']],
    'pango_context_load_fontset' => [['pango_context_get_font_map(self) != nullptr',
        'the context has no font map - use a widget\'s context or set_font_map() first']],
    'pango_context_get_metrics' => [['pango_context_get_font_map(self) != nullptr',
        'the context has no font map - use a widget\'s context or set_font_map() first']],
    // A script dialog's answer, and its default text, have to fit its kind: confirm() takes a
    // yes/no, prompt() a text.
    'webkit_script_dialog_confirm_set_confirmed' => [[
        'webkit_script_dialog_get_dialog_type(self) == WEBKIT_SCRIPT_DIALOG_CONFIRM'
        . ' || webkit_script_dialog_get_dialog_type(self) == WEBKIT_SCRIPT_DIALOG_BEFORE_UNLOAD_CONFIRM',
        'only a confirm() or beforeunload dialog takes a confirmation']],
    'webkit_script_dialog_prompt_set_text' => [[
        'webkit_script_dialog_get_dialog_type(self) == WEBKIT_SCRIPT_DIALOG_PROMPT',
        'only a prompt() dialog takes a text']],
    'webkit_script_dialog_prompt_get_default_text' => [[
        'webkit_script_dialog_get_dialog_type(self) == WEBKIT_SCRIPT_DIALOG_PROMPT',
        'only a prompt() dialog has a default text']],
    // An ephemeral session keeps no ITP statistics, and WebKit's network process asserts that in
    // release builds too (WebResourceLoadStatisticsStore::postTask(), RELEASE_ASSERT(!isEphemeral()))
    // once ITP is enabled: it aborts, and every ephemeral session of the application loses its
    // cookies and storage with it, with nothing reported to PHP (issue 106).
    'webkit_network_session_get_itp_summary' => [['webkit_network_session_is_ephemeral(self) == FALSE',
        'an ephemeral session keeps no ITP statistics']],
    'webkit_website_data_manager_get_itp_summary' => [['webkit_website_data_manager_is_ephemeral(self) == FALSE',
        'the data manager of an ephemeral session keeps no ITP statistics']],
];

/**
 * Handles whose GObject is in a state GTK asserts on and cannot be asked about, so the binding
 * books it itself, as `<Ns>.<Type>` -> hand-written hooks: `self` runs before the C call of every
 * method of the class (`self` and the method's PHP name; false with an exception pending), `arg`
 * checks a parameter of the type wherever one is taken (`<name>_o` and its position), and `loan` is
 * an RAII class held for a parameter of the type: by a vfunc thunk around the PHP call, and by a
 * method around its C call, which may run PHP (a draw func) while GTK draws into it. An override of
 * a method of the class calls `self`'s hook itself. GtkSnapshot: a pop()/restore() without its
 * push_*()/save(), or any call after to_node()/to_paintable(), empties GTK's state stack and GTK
 * aborts on it (src/Gtk/GtkSnapshotStack.h).
 */
const STATEFUL_HANDLES = [
    'Gtk.Snapshot' => ['self' => 'snapshot_step', 'arg' => 'snapshot_arg_usable', 'loan' => 'SnapshotLoan'],
    'Gdk.Snapshot' => ['arg' => 'snapshot_arg_usable', 'loan' => 'SnapshotLoan'],
];

/**
 * The objects GTK iterates while a sort, filter, create or foreach callback runs - the object the
 * callback belongs to (a GtkListBox, a GtkCustomSorter) and the list models under it, and a menu
 * while it answers for one of its items (ITERATING_VFUNCS) - as
 * `<Ns>.<Type>`. Every method the class, a subclass or an implementer declares that may change it
 * (all but the readers, ITERATION_READERS) first asks callback_allows_change()
 * (src/core/callback.cpp), a LogicException while such a callback runs: changing them from inside
 * it ended the process (a SIGSEGV, GTK's timsort aborting on its own assertion). A property write asks the same in
 * core/action. A callback a method of the class takes marks `$this` busy while its trampoline runs
 * (a BusyRun). An override of a changing method asks itself (the generator fails when it does not),
 * passes the object to callback_new() for an iterating callback (callback_install() does) and holds a
 * BusyRun in its trampoline.
 */
const ITERATED_BY_CALLBACKS = [
    // the callbacks' own objects
    'Gtk.ListBox', 'Gtk.FlowBox', 'Gtk.Filter', 'Gtk.CustomFilter', 'Gtk.Sorter', 'Gtk.CustomSorter',
    // the list models they iterate (GListModel::items_changed() is how a PHP model changes); also
    // refused while a PHP handler of their items-changed runs ahead of a view connected after it,
    // which would hear of the change first (issue 171)
    'Gio.ListModel', 'Gio.ListStore', 'Gtk.StringList', 'Gtk.FilterListModel', 'Gtk.SortListModel',
    'Gtk.TreeListModel', 'Gtk.SingleSelection', 'Gtk.MultiSelection', 'Gtk.NoSelection',
    // expanding or collapsing a row adds or removes its tree's items
    'Gtk.TreeListRow',
    // GTK's menu tracker counts a menu, asks for its items and only then listens: a change made while
    // the menu, or a section or submenu of it, answers for an item went unheard, and removing it later
    // crashed (issue 170)
    'Gio.MenuModel',
];

/**
 * The vfuncs GTK calls on a PHP subclass in the middle of an iteration, as `<Ns>.<Type>.<vfunc>`:
 * the PHP filter's or sorter's own answer, a menu's answer for one of its items. Their thunks mark
 * `$this` busy (a BusyRun) for the call, as the trampolines of ITERATED_BY_CALLBACKS' callbacks do;
 * so does answered_table() (gen/overrides/Gio.MenuModel.cpp) for a menu's two table slots.
 */
const ITERATING_VFUNCS = ['Gtk.Filter.match', 'Gtk.Sorter.compare', 'Gio.MenuModel.get_item_link',
    'Gio.MenuModel.get_item_attribute_value'];

/** The vfuncs GTK counts a model's items with: their thunks note the answer (model_counted(), core/model). */
const COUNTING_VFUNCS = ['Gio.ListModel.get_n_items', 'Gio.MenuModel.get_n_items'];

/** The vfuncs whose answer GTK follows to another menu: an endless one is refused (link_ends(), core/model). */
const LINKING_VFUNCS = ['Gio.MenuModel.get_item_link'];

/**
 * The methods of ITERATED_BY_CALLBACKS that only read: getters, lookups, iterators, a filter's or
 * sorter's own question.
 */
const ITERATION_READERS = '/^(get|is|has|find|match|compare|vfunc|to|load|reload|create|iterate)(_|$)/';

/**
 * The static factory a generated smoke test builds its subject with instead of `new`, as
 * `<Ns>.<Type>` -> method: where the constructor's default instance writes into the user's real
 * data (a persistent network session on the default WebKit profile, whose ITP round trip wrote
 * `itp/` there on every run).
 */
const SMOKE_FACTORIES = [
    'WebKit.NetworkSession' => 'new_ephemeral',
];

/**
 * Functions that need GTK's default display without being a constructor of a GtkWidget
 * descendant or a method of a GTK dialog object that takes its parent window (both get the check
 * anyway, emit-class.php), `<C identifier>`s: they build widgets, or ask GDK whether to go through
 * a portal, and without a display GTK dereferences a NULL GtkSettings or aborts. The generator
 * starts them with check_display() (src/php_gtk4.h), right after argument parsing. Hand-written
 * ones call it themselves: GtkBuilder::add_from_string() / add_objects_from_string(),
 * GtkPrintOperation::run() (but for an export). Found by calling every
 * method of every non-widget class with no display.
 */
const NEEDS_DISPLAY = [
    // a .ui document builds whatever it names. Refused whole, also one without widgets: GTK's
    // contract is gtk_init() before any GTK call, and a finer check would have to sit inside
    // GTK's type lookup, where PHP cannot throw (and a scope set with set_scope() bypasses it).
    'gtk_builder_add_from_file',
    'gtk_builder_add_from_resource',
    'gtk_builder_add_objects_from_file',
    'gtk_builder_add_objects_from_resource',
    // gdk_display_should_use_portal() asserts a display
    'gtk_uri_launcher_launch',
    'gdk_content_formats_union_serialize_gtypes',
    'gdk_content_formats_union_serialize_mime_types',
    // opens the inspector window
    'gtk_window_set_interactive_debugging',
    // Non-widget classes that build something on the display while being constructed: a
    // tooltip its window, WebKit's settings and context the display's settings. GtkTooltip's
    // constructor is the generator's own (GIR has none), named `<Ns>.<Type>.__construct`.
    'Gtk.Tooltip.__construct',
    'webkit_settings_new',
    'webkit_web_context_new',
];

/**
 * The ARG_PRECONDITIONS entry of a wrapping list model's set_model(): its own source, directly or
 * through the models it wraps, is a cycle GTK follows without a check - it hung
 * (SequenceSweepTest, `<class>::set_model#self`). The `model` property write is refused the same
 * way (core/action, property_write_allowed()).
 */
const MODEL_WITHOUT_CYCLE = [[1, 'model_o == nullptr || !phpgtk::model_reaches(model_o, G_OBJECT(self))',
    'must not be this model or a model built on it']];

/** The child of a list's row, cell or header. */
const NO_WINDOW_CHILD = [[1, 'child_o == nullptr || !phpgtk::holds_window(GTK_WIDGET(child_o))',
    'must not be a window or hold one']];

/** A gutter lies in one of the text view's border windows. */
const BORDER_WINDOW = [[1, 'win_v >= GTK_TEXT_WINDOW_LEFT && win_v <= GTK_TEXT_WINDOW_BOTTOM',
    'must be one of the four border windows (Left, Right, Top, Bottom)']];

/** insert_range*(): GTK copies the tags with the text, so both buffers need the same table. */
const RANGE_SHARES_TAGS = [[2, 'gtk_text_buffer_get_tag_table('
    . 'phpgtk::text_iter_buffer(static_cast<GtkTextIter *>(start_b))) == gtk_text_buffer_get_tag_table(self)',
    'must be an iterator of this GtkTextBuffer or of one sharing its tag table']];

/** What GtkEntryBuffer is told about `$chars`: it copies `$n_chars` characters without looking for the end. */
const CHARS_IN_TEXT = ['phpgtk::char_count_fits(chars, n_chars)',
    'must be -1 (all of $chars) or at most the number of characters in $chars'];
/** The same where the count is unsigned: -1 is out of its range. */
const CHARS_IN_TEXT_UNSIGNED = [CHARS_IN_TEXT[0], 'must be at most the number of characters in $chars'];

/**
 * What the generator adds to every method that hands a GMenuModel to something that shows or exports
 * it (all but the ones of GMenu and its items, which only store it): `%s` is the parameter. The
 * property writes and GtkBuilder's `menu-model` ask the same (core/action, gen/overrides/Gtk.Builder.cpp).
 */
const MENU_WITHOUT_CYCLE = ['%1$s_o == nullptr || !menu_is_endless(G_MENU_MODEL(%1$s_o))',
    'must not contain itself or nest more than 1000 deep, through its own links or those of a menu in it'];

/**
 * Preconditions over the *arguments* GLib asserts with g_return_if_fail() after the type check -
 * a position past the end, a minimum above the maximum, a name nothing answers to - as
 * `<C identifier>` (or `klass-><slot>` for the native `vfunc_<slot>()` of a class-struct slot, which
 * every class struct with that slot gets, or `<Ns>.<Type>.vfunc_<slot>` for one class's alone, which
 * wins: GtkTextBuffer and GtkEntryBuffer both have an `insert_text` slot) -> a list of [argument
 * number, the C predicate that has to hold, the ValueError's wording]. The predicate sees every parsed parameter by its name (a
 * `zend_long`, a `double`, a `zend_string *` - use ZSTR_VAL(), an unwrapped object as `<name>_o`)
 * and `self`, in a native vfunc also `klass` (the native class struct). Most lines retired an entry
 * from tests/robustness-criticals.txt and mirror GTK's own assertion, which the pin report
 * (GTK4_PIN_REPORT) prints; the rest guard what GLib does not check at all and say so.
 */
/** The ARG_PRECONDITIONS wording of a GListStore item of another type. */
const STORE_ITEM_TYPE = "must be an instance of the store's item type (get_item_type())";
const ARG_PRECONDITIONS = [
    // GTK 4.14 asserts `next_sibling == NULL || GTK_IS_ACCESSIBLE (parent)`: a sibling without a
    // parent is a CRITICAL and sets nothing.
    // An accessible parent that is the object itself hung GTK, which walks the parents without a
    // cycle check (SequenceSweepTest, `GtkStackPage::set_accessible_parent#self`); one of its
    // accessible descendants closes the same cycle a step later. A child whose accessible parent was
    // set elsewhere is one still: it falls back to its container when that is cleared or finalized.
    'gtk_accessible_set_accessible_parent' => [
        [1, 'parent_o == nullptr || phpgtk::accessible_parent_allowed(self, GTK_ACCESSIBLE(parent_o))',
            'must not be this object or one of its accessible descendants'],
        [2, 'next_sibling_o == nullptr || parent_o != nullptr', 'must be null when argument #1 ($parent) is null'],
    ],
    // GTK builds the new date from the calendar's own and asserts `date != NULL`: February on the 31st,
    // so a call that works on most days did nothing on a month's last ones (RobustnessTest, 2026-12-29).
    // PARAM_DOMAINS has already bounded the argument itself.
    'gtk_calendar_set_day' => [[1, 'g_date_valid_dmy(static_cast<GDateDay>(day), '
        . 'static_cast<GDateMonth>(gtk_calendar_get_month(self) + 1), '
        . 'static_cast<GDateYear>(gtk_calendar_get_year(self)))',
        'must give a date that exists: the calendar keeps the rest of its date']],
    'gtk_calendar_set_month' => [[1, 'g_date_valid_dmy(static_cast<GDateDay>(gtk_calendar_get_day(self)), '
        . 'static_cast<GDateMonth>(month + 1), static_cast<GDateYear>(gtk_calendar_get_year(self)))',
        'must give a date that exists: the calendar keeps the rest of its date']],
    'gtk_calendar_set_year' => [[1, 'g_date_valid_dmy(static_cast<GDateDay>(gtk_calendar_get_day(self)), '
        . 'static_cast<GDateMonth>(gtk_calendar_get_month(self) + 1), static_cast<GDateYear>(year))',
        'must give a date that exists: the calendar keeps the rest of its date']],
    // gtk_named_action_constructed() asserts a non-empty name with g_assert(): a Gtk-ERROR that
    // ends the process, not a CRITICAL.
    'gtk_named_action_new' => [[1, 'ZSTR_LEN(name) > 0', 'must not be empty']],
    // A byte index into the layout's text. Pango asserts `index >= 0 && index <= layout->length`
    // on get_cursor_pos() and returns; get_caret_pos() calls it, then walks on with the index
    // regardless - and a negative one finds no line, so pango_layout_line_get_run(NULL, ...)
    // is a SIGSEGV (RobustnessTest, 2026-09-10). The same bound on both, and on the two other
    // calls that assert it.
    'pango_layout_get_cursor_pos' => [[1,
        'index >= 0 && static_cast<size_t>(index) <= strlen(pango_layout_get_text(self))',
        'must be a byte index into the text, from 0 to its length']],
    'pango_layout_get_caret_pos' => [[1,
        'index >= 0 && static_cast<size_t>(index) <= strlen(pango_layout_get_text(self))',
        'must be a byte index into the text, from 0 to its length']],
    'pango_layout_index_to_line_x' => [[1,
        'index >= 0 && static_cast<size_t>(index) <= strlen(pango_layout_get_text(self))',
        'must be a byte index into the text, from 0 to its length']],
    'pango_layout_move_cursor_visually' => [
        [2, 'old_index >= 0 && static_cast<size_t>(old_index) <= strlen(pango_layout_get_text(self))',
            'must be a byte index into the text, from 0 to its length'],
        [3, 'old_trailing >= 0 && (old_trailing == 0 '
            . '|| static_cast<size_t>(old_index) < strlen(pango_layout_get_text(self)))',
            'must not be negative, and must be 0 at the end of the text'],
    ],
    // index_to_pos() only refuses a negative index; past the end is the last position
    'pango_layout_index_to_pos' => [[1, 'index >= 0', 'must not be negative']],
    // GIO warns "action 'x' does not start with 'app.'. This is unlikely to work properly" and
    // keeps the name anyway: a notification's actions are the application's, by contract
    'g_notification_add_button' => [[2, 'g_str_has_prefix(ZSTR_VAL(detailed_action), "app.")',
        'must name an application action (app.<name>)']],
    'g_notification_add_button_with_target_value' => [[2, 'g_str_has_prefix(ZSTR_VAL(action), "app.")',
        'must name an application action (app.<name>)']],
    'g_notification_set_default_action' => [[1, 'g_str_has_prefix(ZSTR_VAL(detailed_action), "app.")',
        'must name an application action (app.<name>)']],
    'g_notification_set_default_action_and_target_value' => [[1, 'g_str_has_prefix(ZSTR_VAL(action), "app.")',
        'must name an application action (app.<name>)']],
    // libsoup asserts `(expectations & ~SOUP_EXPECTATION_CONTINUE) == 0`: Continue is the one
    // expectation HTTP has
    'soup_message_headers_set_expectations' => [[1, '(expectations & ~SOUP_EXPECTATION_CONTINUE) == 0',
        'must be 0 or SoupExpectation::CONTINUE']],
    // GDK asserts `mime_types[0] != NULL` and never calls the callback, so an empty list - what an
    // unfiltered array_filter() leaves behind - is a read that silently never finishes
    'gdk_clipboard_read_async' => [[1,
        'zend_hash_num_elements(Z_ARRVAL_P(mime_types)) > 0', 'must name at least one mime type']],
    'gdk_drop_read_async' => [[1,
        'zend_hash_num_elements(Z_ARRVAL_P(mime_types)) > 0', 'must name at least one mime type']],
    // an icon with no names, and a localised list with no items, are both assertions
    'g_themed_icon_new_from_names' => [[1,
        'zend_hash_num_elements(Z_ARRVAL_P(iconnames)) > 0', 'must name at least one icon']],
    'g_key_file_set_locale_string_list' => [[4,
        'zend_hash_num_elements(Z_ARRVAL_P(list)) > 0', 'must not be empty']],
    // gtk_builder_add_objects_from_*() asserts `object_ids[0] != NULL`: building "only
    // these objects" needs at least one of them named
    'gtk_builder_add_objects_from_file' => [[2,
        'zend_hash_num_elements(Z_ARRVAL_P(object_ids)) > 0', 'must name at least one object']],
    'gtk_builder_add_objects_from_resource' => [[2,
        'zend_hash_num_elements(Z_ARRVAL_P(object_ids)) > 0', 'must name at least one object']],
    'gtk_builder_add_objects_from_string' => [[2,
        'zend_hash_num_elements(Z_ARRVAL_P(object_ids)) > 0', 'must name at least one object']],
    // the file is looked up *in* the data directories, so an absolute path is a mistake
    'g_key_file_load_from_data_dirs' => [[1, '!g_path_is_absolute(ZSTR_VAL(file))',
        'must be a relative path: it is looked up in the data directories']],
    // one character, not one byte: GTK counts with g_utf8_strlen()
    'gtk_text_child_anchor_new_with_replacement' => [[1,
        'g_utf8_strlen(ZSTR_VAL(character), -1) == 1', 'must be exactly one character']],
    // WebKit's own g_return_if_fail()s, each copied from the assertion RobustnessTest printed.
    'webkit_feature_list_get' => [
        [1, 'static_cast<gsize>(index) < webkit_feature_list_get_length(self)',
            'must be below the number of features (get_length())'],
    ],
    'webkit_context_menu_item_new_from_stock_action' => [
        [1, 'action_v > WEBKIT_CONTEXT_MENU_ACTION_NO_ACTION && action_v < WEBKIT_CONTEXT_MENU_ACTION_CUSTOM',
            'must be a stock action (neither NoAction nor Custom)'],
    ],
    'webkit_context_menu_item_new_from_stock_action_with_label' => [
        [1, 'action_v > WEBKIT_CONTEXT_MENU_ACTION_NO_ACTION && action_v < WEBKIT_CONTEXT_MENU_ACTION_CUSTOM',
            'must be a stock action (neither NoAction nor Custom)'],
    ],
    'webkit_memory_pressure_settings_set_conservative_threshold' => [
        [1, 'value > 0 && value < 1', 'must be between 0 and 1, both exclusive'],
    ],
    'webkit_memory_pressure_settings_set_strict_threshold' => [
        [1, 'value > 0 && value < 1', 'must be between 0 and 1, both exclusive'],
    ],
    // A script with an explicit byte length: JavaScriptCore reads `length` bytes of `code` and
    // aborts (WTF::StringImpl::create) on a length past the string's end; -1 means the whole
    // NUL-terminated string. The WebKit pair hands the same pair to the web process.
    'jsc_context_evaluate' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(code))',
            'must be -1 or at most the length of the code'],
    ],
    'jsc_context_evaluate_with_source_uri' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(code))',
            'must be -1 or at most the length of the code'],
    ],
    'webkit_web_view_evaluate_javascript' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(script))',
            'must be -1 or at most the length of the script'],
    ],
    'webkit_web_view_call_async_javascript_function' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(body))',
            'must be -1 or at most the length of the body'],
    ],
    // The same shape, and the reason the sweep found it: g_key_file_load_from_data() reads
    // `length` bytes of `data` with no bound of its own, so load_from_data('', 10594, 0) was a
    // 10 KB read past a 32-byte allocation (AddressSanitizer, the release run of 2026-09-09).
    // Its length is a gsize, so -1 is not the "nul-terminated" shorthand it is elsewhere -
    // check_range<gsize>() already refuses a negative one.
    'g_key_file_load_from_data' => [
        [2, 'length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(data)',
            'must be at most the length of the data'],
    ],
    // g_tls_certificate_new_from_pem() reads `length` bytes of `data` the same way; here -1 is
    // GLib's "the string is nul-terminated".
    'g_tls_certificate_new_from_pem' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(data))',
            'must be -1 or at most the length of the data'],
    ],
    // GMarkup parses `length` bytes, what follows the string in memory included
    'pango_layout_set_markup' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(markup))',
            'must be -1 or at most the length of the markup'],
    ],
    'pango_layout_set_markup_with_accel' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(markup))',
            'must be -1 or at most the length of the markup'],
    ],
    'webkit_input_method_context_notify_surrounding' => [
        [2, 'length == -1 || (length >= 0 && static_cast<gsize>(length) <= ZSTR_LEN(text))',
            'must be -1 or at most the length of the text'],
    ],
    'klass->notify_surrounding' => [
        [2, 'static_cast<gsize>(length) <= ZSTR_LEN(text)', 'must be at most the length of the text'],
    ],
    // characters, not bytes: GTK walked past the end of `$chars` (a SIGSEGV for a large count) and
    // kept what it found there as the buffer's text
    'gtk_entry_buffer_insert_text' => [[3, ...CHARS_IN_TEXT]],
    'gtk_entry_buffer_set_text' => [[2, ...CHARS_IN_TEXT]],
    'gtk_entry_buffer_emit_inserted_text' => [[3, ...CHARS_IN_TEXT_UNSIGNED]],
    'klass->inserted_text' => [[3, ...CHARS_IN_TEXT_UNSIGNED]],
    // The window the list is in, as the child or inside it, put the list into itself: that hung or
    // ended the process. The factory's `setup` runs before the row has a parent, so no walk up from
    // it finds the list (would_contain_itself()); but no window belongs in a row, so all are refused.
    // The `child` property write is refused the same way (core/action, property_write_allowed()).
    // GTK puts the custom widget into the tooltip's own window: a window there aborted GTK
    // (gtk_css_node_validate()). A GtkTooltip is no widget, so cycleCheck() does not see it.
    'gtk_tooltip_set_custom' => [[1, 'custom_widget_o == nullptr || !GTK_IS_ROOT(custom_widget_o)',
        'must not be a window']],
    'gtk_list_item_set_child' => NO_WINDOW_CHILD,
    'gtk_list_header_set_child' => NO_WINDOW_CHILD,
    'gtk_column_view_cell_set_child' => NO_WINDOW_CHILD,
    // gdk_memory_texture_new() asserts that the bytes cover the image (a short buffer would be
    // read past its end); bytes_per_pixel() is the prelude's table (gen/overrides/Gdk.MemoryTexture.cpp)
    'gdk_memory_texture_new' => [
        [5, 'static_cast<gsize>(stride) >= static_cast<gsize>(width)'
            . ' * bytes_per_pixel(static_cast<GdkMemoryFormat>(format_v))',
            'must be at least the width times the bytes per pixel of the format'],
        [4, 'g_bytes_get_size(bytes_b) >= static_cast<gsize>(stride) * static_cast<gsize>(height - 1)'
            . ' + static_cast<gsize>(width) * bytes_per_pixel(static_cast<GdkMemoryFormat>(format_v))',
            'must hold every row of the image (stride * (height - 1) + width * bytes per pixel)'],
    ],
    'gdk_pixbuf_new_subpixbuf' => [
        [1, 'src_x + width <= gdk_pixbuf_get_width(self)', 'plus the width must not pass the right edge'],
        [2, 'src_y + height <= gdk_pixbuf_get_height(self)', 'plus the height must not pass the bottom edge'],
    ],
    // GLib asserts what a store takes is of its item type; a splice() of another left the store
    // "in an undefined state" (ListStoreTest)
    'g_list_store_append' => [[1, 'phpgtk::store_takes(self, item_o)', STORE_ITEM_TYPE]],
    'g_list_store_insert' => [[1, 'position <= g_list_model_get_n_items(G_LIST_MODEL(self))',
        'must not be past the end of the store'], [2, 'phpgtk::store_takes(self, item_o)', STORE_ITEM_TYPE]],
    'g_list_store_find' => [[1, 'phpgtk::store_takes(self, item_o)', STORE_ITEM_TYPE]],
    // newer GTKs assert it (the Windows build's); 4.14.5 checks only the widget and answered NULL
    'gtk_widget_get_ancestor' => [[1,
        'G_TYPE_IS_INTERFACE(widget_type_t) || g_type_is_a(widget_type_t, GTK_TYPE_WIDGET)',
        'must name a widget class or an interface']],
    'g_list_store_splice' => [[1, 'position <= g_list_model_get_n_items(G_LIST_MODEL(self))',
        'must not be past the end of the store'],
        [2, 'position + n_removals <= g_list_model_get_n_items(G_LIST_MODEL(self))',
            'must not remove past the end of the store'],
        [3, 'phpgtk::store_takes_all(self, additions_v, additions_n)',
            "must hold only instances of the store's item type (get_item_type())"]],
    'g_list_store_remove' => [[1, 'position < g_list_model_get_n_items(G_LIST_MODEL(self))',
        'must be the position of an item']],
    // GMenu's own count: a PHP override of get_n_items() may claim more (GLib's CRITICAL then).
    'g_menu_remove' => [[1, 'position >= 0 && position < G_MENU_MODEL_CLASS(subtype_native_class(G_OBJECT(self)))'
        . '->get_n_items(G_MENU_MODEL(self))', 'must be the position of an item']],
    // GMenu's own slots index its array with whatever they are given
    'g_menu_item_new_from_model' => [[2, 'item_index >= 0 && item_index < model_count(model_o)',
        'must be the position of an item']],
    // A menu that contains itself, directly or through other menus: a GtkPopoverMenu showing it
    // recursed until SIGSEGV, or aborted in GTK's menu tracker. menu_is_endless() (core/model)
    // walks the links, the ones a PHP subclass answers included. A GMenuItem is copied into the
    // menu, so the insertion is where a loop of stored links closes; an override that answers with
    // its own menu needs none, and is asked where GTK takes the menu (MENU_WITHOUT_CYCLE).
    'g_menu_append_submenu' => [[2, '!menu_is_endless(G_MENU_MODEL(submenu_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_append_section' => [[2, '!menu_is_endless(G_MENU_MODEL(section_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_prepend_submenu' => [[2, '!menu_is_endless(G_MENU_MODEL(submenu_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_prepend_section' => [[2, '!menu_is_endless(G_MENU_MODEL(section_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_insert_submenu' => [[3, '!menu_is_endless(G_MENU_MODEL(submenu_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_insert_section' => [[3, '!menu_is_endless(G_MENU_MODEL(section_o), G_MENU_MODEL(self))',
        'must not be this menu, contain it or itself, or nest more than 1000 deep']],
    'g_menu_append_item' => [[1, '!menu_item_is_endless(G_MENU_ITEM(item_o), G_MENU_MODEL(self))',
        'must not link to this menu or a menu containing it or itself']],
    'g_menu_prepend_item' => [[1, '!menu_item_is_endless(G_MENU_ITEM(item_o), G_MENU_MODEL(self))',
        'must not link to this menu or a menu containing it or itself']],
    'g_menu_insert_item' => [[2, '!menu_item_is_endless(G_MENU_ITEM(item_o), G_MENU_MODEL(self))',
        'must not link to this menu or a menu containing it or itself']],
    // items-changed has to describe the model as it is now: a GtkListView or a menu tracker trusts
    // the counts, and a range the model does not have was a SIGSEGV or an abort there. Only native
    // models have the method (a PHP class implementing GListModel emits the signal, which
    // items_change_fits() in core/gsignal checks the same way and more), and a native model announces its
    // own changes: a script can only re-announce an unchanged range.
    'g_list_model_items_changed' => [
        [1, 'position <= g_list_model_get_n_items(self)', 'must not be past the end of the model (get_n_items())'],
        [3, 'position + added <= g_list_model_get_n_items(self)',
            'plus $position must not pass the end of the model (get_n_items())'],
        [2, 'removed == added',
            'must equal $added: this model announces its own changes, only an unchanged range can be re-announced'],
    ],
    // Its counts are gint, so check_range() lets a negative one through: each is refused here. A PHP
    // subclass of GMenu that answers get_n_items() itself (vfunc_get_n_items()) announces its own
    // changes like a model PHP implements, but no more items gone than GTK was told of
    // (model_announced(), core/model): its menu tracker walked past the end, a SIGSEGV. If that
    // answer threw, the call is refused and throws that exception.
    'g_menu_model_items_changed' => [
        [1, 'position >= 0 && position <= model_count(self) && EG(exception) == nullptr',
            'must be a position in the menu, from 0 to get_n_items()'],
        [3, 'added >= 0 && position + added <= model_count(self) && EG(exception) == nullptr',
            'must not be negative, and $position plus it must not pass the end of the menu (get_n_items())'],
        [2, 'removed >= 0', 'must not be negative'],
        [2, 'removed == added || phpgtk::php_counts_menu(G_OBJECT(self))',
            'must equal $added: this menu announces its own changes, only an unchanged range can be re-announced'],
        [2, 'model_announced(self, position, removed)',
            'plus $position must not pass the end of the menu as last announced'],
    ],
    // The native query slots below a PHP subclass of GMenu (parent::vfunc_get_item_link() from an
    // override) index GMenu's item array without a bound: asking for an item GMenu does not store
    // (an override of get_n_items() may claim more) reads past it - a SIGSEGV, or the abort of
    // g_menu_model_real_*'s g_assert_not_reached(). Keyed by the native method's slot, which only
    // GMenuModelClass has.
    'klass->get_item_link' => [[1, 'item_index >= 0 && item_index < klass->get_n_items(self)',
        'must be the position of an item the menu stores (parent::vfunc_get_n_items())']],
    'klass->get_item_attribute_value' => [[1, 'item_index >= 0 && item_index < klass->get_n_items(self)',
        'must be the position of an item the menu stores (parent::vfunc_get_n_items())']],
    'g_cancellable_disconnect' => [[1, 'handler_id == 0 || g_signal_handler_is_connected(G_OBJECT(self), '
        . 'static_cast<gulong>(handler_id))', 'is not a connected handler id']],
    'g_application_bind_busy_property' => [[2, 'phpgtk::has_boolean_property(object_o, ZSTR_VAL(property))',
        'must name a boolean property of the object']],
    'g_application_add_main_option' => [[2, 'short_name == 0 || g_ascii_isalnum(static_cast<gchar>(short_name))',
        'must be 0 or a letter or digit']],
    'gtk_column_view_insert_column' => [[1,
        'position <= g_list_model_get_n_items(gtk_column_view_get_columns(self))',
        'must not be past the last column']],
    'gtk_column_view_scroll_to' => [[1, 'gtk_column_view_get_model(self) != nullptr && '
        . 'pos < g_list_model_get_n_items(G_LIST_MODEL(gtk_column_view_get_model(self)))',
        'must be the position of an item']],
    'gtk_grid_view_scroll_to' => [[1, 'gtk_grid_view_get_model(self) != nullptr && '
        . 'pos < g_list_model_get_n_items(G_LIST_MODEL(gtk_grid_view_get_model(self)))',
        'must be the position of an item']],
    'gtk_list_view_scroll_to' => [[1, 'gtk_list_view_get_model(self) != nullptr && '
        . 'pos < g_list_model_get_n_items(G_LIST_MODEL(gtk_list_view_get_model(self)))',
        'must be the position of an item']],
    // A wrapping list model as its own source, directly or through the models it wraps.
    'gtk_filter_list_model_set_model' => MODEL_WITHOUT_CYCLE,
    'gtk_sort_list_model_set_model' => MODEL_WITHOUT_CYCLE,
    'gtk_single_selection_set_model' => MODEL_WITHOUT_CYCLE,
    'gtk_multi_selection_set_model' => MODEL_WITHOUT_CYCLE,
    'gtk_no_selection_set_model' => MODEL_WITHOUT_CYCLE,
    'gtk_string_list_remove' => [[1, 'position < g_list_model_get_n_items(G_LIST_MODEL(self))',
        'must be the position of a string']],
    'gtk_string_list_splice' => [[2, 'position + n_removals <= g_list_model_get_n_items(G_LIST_MODEL(self))',
        'must not remove past the end of the list']],
    // GTK 4.22 refuses an adjustment whose page does not fit between its bounds
    // (`g_return_if_fail (lower + page_size <= upper)` in gtk_adjustment_configure, which
    // gtk_spin_button_set_range() reaches through with the adjustment's current page size).
    // GTK 4.14 takes it silently; refusing here is the same answer on both.
    'gtk_adjustment_configure' => [[3, 'lower + page_size <= upper',
        'must not be below $lower plus $page_size']],
    'gtk_spin_button_set_range' => [[2,
        'min + gtk_adjustment_get_page_size(gtk_spin_button_get_adjustment(self)) <= max',
        'must not be below $min plus the page size of the adjustment']],
    'gtk_range_set_range' => [[2, 'min <= max', 'must not be below $min']],
    'gtk_scale_new_with_range' => [[3, 'min < max', 'must be above $min']],
    'gtk_spin_button_new_with_range' => [[2, 'min <= max', 'must not be below $min']],
    'gtk_stack_set_visible_child_name' => [[1, 'gtk_stack_get_child_by_name(self, ZSTR_VAL(name)) != nullptr',
        'is not the name of a child of this stack']],
    'gtk_stack_set_visible_child_full' => [[1, 'gtk_stack_get_child_by_name(self, ZSTR_VAL(name)) != nullptr',
        'is not the name of a child of this stack']],
    'gtk_stack_add_titled' => [[2, 'name == nullptr || gtk_stack_get_child_by_name(self, ZSTR_VAL(name)) == nullptr',
        'is already the name of a child of this stack']],
    // A mark or child anchor in no buffer (never added, or deleted since): GTK refuses it with a
    // CRITICAL and leaves the iterator unset, and wrapping that zero iterator was a SIGSEGV;
    // add_child_at_anchor() crashes in GTK on a never-inserted anchor. One of another buffer gives
    // an iterator that edits that buffer. A mark names its buffer; anchor_in_buffer() (php_gtk4.h)
    // finds an anchor's.
    'gtk_text_buffer_get_iter_at_mark' => [[1, 'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == self',
        'is not a mark in this buffer']],
    // GTK checks neither a moved nor a deleted mark's buffer: it unlinks the mark from this
    // buffer's tree while the other one still counts it, and freeing that one ends the process
    // (gtktextbtree.c: `g_hash_table_size (tree->mark_table) == 0`). The view's two scroll calls
    // only CRITICAL on it; move_mark_onscreen() moves it like move_mark().
    'gtk_text_buffer_delete_mark' => [[1, 'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == self',
        'is not a mark in this buffer']],
    'gtk_text_buffer_move_mark' => [[1, 'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == self',
        'is not a mark in this buffer']],
    'gtk_text_view_move_mark_onscreen' => [[1,
        'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == gtk_text_view_get_buffer(self)',
        'is not a mark in this view\'s buffer']],
    'gtk_text_view_scroll_mark_onscreen' => [[1,
        'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == gtk_text_view_get_buffer(self)',
        'is not a mark in this view\'s buffer']],
    'gtk_text_view_scroll_to_mark' => [[1,
        'gtk_text_mark_get_buffer(GTK_TEXT_MARK(mark_o)) == gtk_text_view_get_buffer(self)',
        'is not a mark in this view\'s buffer']],
    'gtk_text_buffer_get_iter_at_child_anchor' => [[1, 'anchor_in_buffer(GTK_TEXT_CHILD_ANCHOR(anchor_o), self)',
        'is not an anchor in this buffer']],
    'gtk_text_view_add_child_at_anchor' => [[2,
        'anchor_in_buffer(GTK_TEXT_CHILD_ANCHOR(anchor_o), gtk_text_view_get_buffer(self))',
        'is not an anchor in this view\'s buffer']],
    'gtk_text_buffer_delete_mark_by_name' => [[1, 'gtk_text_buffer_get_mark(self, ZSTR_VAL(name)) != nullptr',
        'is not the name of a mark in this buffer']],
    'gtk_text_buffer_insert_range' => RANGE_SHARES_TAGS,
    'gtk_text_buffer_insert_range_interactive' => RANGE_SHARES_TAGS,
    'gtk_text_view_get_gutter' => BORDER_WINDOW,
    'gtk_text_view_set_gutter' => BORDER_WINDOW,
    // the class handler reads the bytes unchecked, as the methods would (check_text_len(),
    // gen/overrides/Gtk.TextBuffer.cpp)
    'Gtk.TextBuffer.vfunc_insert_text' => [[3, 'new_text_length == -1 || (new_text_length >= 0'
        . ' && static_cast<gsize>(new_text_length) <= ZSTR_LEN(new_text)'
        . ' && g_utf8_validate(ZSTR_VAL(new_text), new_text_length, nullptr) == TRUE)',
        'must be -1 or a byte length of the text that cuts no UTF-8 character in half']],
    // gtk_entry_buffer_insert_text() clamps the position to the length; the native slot inserted
    // at a position past the end of its text (SIGSEGV)
    'Gtk.EntryBuffer.vfunc_insert_text' => [[1,
        'klass->get_length != nullptr && position <= klass->get_length(self)',
        'must be a position in the text, from 0 to its length'], [3, ...CHARS_IN_TEXT_UNSIGNED]],
];

/**
 * Methods that reparent `$this`: it must have no parent yet, or the one in the named parameter -
 * GTK otherwise warns "Can't set new parent" and does nothing. `<C identifier>` -> the parameter.
 */
const SELF_UNPARENTED_OR = [
    'gtk_widget_insert_after' => 'parent',
    'gtk_widget_insert_before' => 'parent',
];

/**
 * Parameters whose C function accepts a narrower domain than their type, as
 * `<C identifier>.<param>` -> `[min, max]` (`null` for an open end; a float bound makes it a
 * float check). GTK states these as `g_return_if_fail()`, so out of domain means a CRITICAL and
 * the call silently not happening - `$calendar->set_month(12)` left the month where it was and
 * told PHP nothing. The generator emits `check_domain()` (src/php_gtk4.h) after the type's own
 * `check_range<T>()`, which turns each into a `ValueError` naming the argument.
 *
 * Every bound here is copied from the assertion GTK itself printed under `RobustnessTest`; each
 * line retired one or more entries from tests/robustness-criticals.txt. Do not add a bound from
 * documentation alone - the pin file is what proves GTK enforces it.
 */
const PARAM_DOMAINS = [
    // read_bytes() allocates the whole count before reading, so a count no machine can hold is
    // a GLib-ERROR abort on the allocation ("failed to allocate 9223372036854775807 bytes",
    // RobustnessTest, 2026-09-10) - not an error PHP sees. One read never yields more than
    // G_MAXINT anyway: the kernel caps a single read() at 0x7ffff000 bytes, and every backend
    // reads once. Not a GTK assertion but a process-ending value, which the same rule covers.
    'g_input_stream_read_bytes.count' => [0, 2147483647],
    'g_input_stream_read_bytes_async.count' => [0, 2147483647],
    // g_dbus_proxy_set_default_timeout(): `timeout_msec == -1 || timeout_msec >= 0` (-1 is GLib's
    // default); the call overrides (gen/overrides/Gio.DBus*.call*.cpp) bound theirs the same way
    'g_dbus_proxy_set_default_timeout.timeout_msec' => [-1, null],
    // pango_tab_array_*: `tab_index >= 0`, and a tab stop's `location >= 0`; an index past the
    // end grows the array (set) or answers 0 (get), so only the sign is asserted
    'pango_tab_array_get_tab.tab_index' => [0, null],
    'pango_tab_array_get_decimal_point.tab_index' => [0, null],
    'pango_tab_array_set_tab.tab_index' => [0, null],
    'pango_tab_array_set_tab.location' => [0, null],
    'pango_tab_array_set_decimal_point.tab_index' => [0, null],
    'webkit_memory_pressure_settings_set_kill_threshold.value' => [0.0, null],
    'webkit_memory_pressure_settings_set_poll_interval.value' => [0.0, null, 'open'],
    'gtk_calendar_set_day.day' => [1, 31],
    'gtk_calendar_set_month.month' => [0, 11],
    'gtk_calendar_set_year.year' => [1, 9999],
    'gtk_drawing_area_set_content_width.width' => [0, null],
    'gtk_drawing_area_set_content_height.height' => [0, null],
    'gtk_editable_get_chars.start_pos' => [0, null],
    'gtk_editable_delete_text.start_pos' => [0, null],
    'gtk_grid_attach.width' => [1, null],
    'gtk_grid_attach.height' => [1, null],
    'gtk_gesture_long_press_set_delay_factor.delay_factor' => [0.5, 2.0],
    'gtk_icon_theme_lookup_icon.scale' => [1, null],
    // GTK 4.22 builds the paintable with g_object_new(); both properties are
    // g_param_spec_int(0, G_MAXINT), so -1 is out of range there and silent on 4.14.
    'gtk_icon_paintable_new_for_file.size' => [0, null],
    'gtk_icon_paintable_new_for_file.scale' => [0, null],
    'pango_font_description_set_size.size' => [0, null],
    // Pango counts in bytes from the start of the text: every offset and length is >= 0
    'pango_attr_list_splice.pos' => [0, null],
    'pango_attr_list_splice.len' => [0, null],
    'pango_attr_list_update.pos' => [0, null],
    'pango_attr_list_update.remove' => [0, null],
    'pango_attr_list_update.add' => [0, null],
    'gtk_spin_button_set_climb_rate.climb_rate' => [0.0, null],
    'pango_font_description_set_absolute_size.size' => [0.0, null],
    // GSK's path builder asserts on its geometry: a third element `open` makes the lower bound
    // exclusive (`weight > 0`), which check_domain_above() reports as "must be greater than".
    'gsk_path_builder_add_circle.radius' => [0.0, null],
    'gsk_path_builder_conic_to.weight' => [0.0, null, 'open'],
    'gsk_path_builder_rel_conic_to.weight' => [0.0, null, 'open'],
    'gsk_path_builder_html_arc_to.radius' => [0.0, null, 'open'],
    'gsk_path_builder_rel_html_arc_to.radius' => [0.0, null, 'open'],
    'gsk_path_get_closest_point.threshold' => [0.0, null],
    'gtk_print_operation_set_n_pages.n_pages' => [1, null],
    'gtk_print_operation_set_current_page.current_page' => [0, null],
    // GdkPixbuf: 8 bits per sample is the only depth it implements; sizes must be positive
    'gdk_pixbuf_new_from_bytes.bits_per_sample' => [8, 8],
    'gdk_pixbuf_new_from_bytes.width' => [1, null],
    'gdk_pixbuf_new_from_bytes.height' => [1, null],
    'gdk_pixbuf_new_from_bytes.rowstride' => [1, null],
    'gdk_pixbuf_calculate_rowstride.bits_per_sample' => [8, 8],
    'gdk_pixbuf_calculate_rowstride.width' => [1, null],
    'gdk_pixbuf_calculate_rowstride.height' => [1, null],
    'gdk_pixbuf_composite_color_simple.dest_width' => [1, null],
    'gdk_pixbuf_composite_color_simple.dest_height' => [1, null],
    'gdk_pixbuf_composite_color_simple.overall_alpha' => [0, 255],
    'gdk_pixbuf_composite_color_simple.check_size' => [0, null],
    'gdk_pixbuf_scale_simple.dest_width' => [1, null],
    'gdk_pixbuf_scale_simple.dest_height' => [1, null],
    'gdk_pixbuf_new_subpixbuf.src_x' => [0, null],
    'gdk_pixbuf_new_subpixbuf.src_y' => [0, null],
    'gdk_pixbuf_new_subpixbuf.width' => [1, null],
    'gdk_pixbuf_new_subpixbuf.height' => [1, null],
    'gdk_pixbuf_loader_set_size.width' => [0, null],
    'gdk_pixbuf_loader_set_size.height' => [0, null],
    'gsk_stroke_new.line_width' => [0.0, null, 'open'],
    'gsk_stroke_set_line_width.line_width' => [0.0, null, 'open'],
    'gsk_stroke_set_miter_limit.limit' => [0.0, null],
    'gtk_entry_set_alignment.xalign' => [0.0, 1.0],
    'gtk_editable_set_alignment.xalign' => [0.0, 1.0],  // GtkText, GtkPasswordEntry, GtkSpinButton
    'gtk_password_entry_set_alignment.xalign' => [0.0, 1.0],
    'gtk_spin_button_set_alignment.xalign' => [0.0, 1.0],
    'gtk_text_set_alignment.xalign' => [0.0, 1.0],

];

/**
 * Signals `emit()` refuses, or whose arguments it checks, before GTK sees them: their class
 * handlers crash, abort or complain when a script emits them as it likes (RobustnessTest's signal
 * sweep found them). `<owner GType>::<signal>` -> a list of rules, where the owner is the type that
 * defines the signal (a subclass's signal of the same name is not caught). The generator writes
 * them to src/gen_emit_guards.h, which src/core/gsignal.cpp runs; each rule is one of
 *
 * - `['run-by', 'GTK'|'WebKit', <what runs it>]`: never emitted by hand - GTK emits it itself while
 *   it changes the state the handler then asserts, which the methods named do. A LogicException
 *   "<owner>::<signal> is run by GTK (<what runs it>), not emitted", also from `activate()`.
 * - `['needs', <C predicate over `obj`>, <wording>]`: the state the handler needs the widget in.
 *   A LogicException "<owner>::<signal> needs the widget <wording>", also from `activate()`.
 * - `[<emit()'s argument number> | list of them, <C predicate over `obj` and `arg`>, <wording>]`:
 *   an argument the handler trusts its emitter with, where GTK's own emitters only ever pass what
 *   fits. `arg` is the converted `const GValue *` (#2 is the signal's first parameter); a ValueError
 *   numbered as emit()'s argument, `%s` in the wording is the instance's class. A signal's argument
 *   rules run in argument order, a rule with several numbers once per argument.
 */
const EMIT_ITER_CURRENT = ['g_value_get_boxed(arg) == nullptr || text_iter_buffer(arg) != nullptr',
    'must be an iterator made since the buffer\'s text last changed (that makes every iterator stale)'];
const EMIT_ITER_OF_BUFFER = ['text_iter_buffer(arg) == GTK_TEXT_BUFFER(obj)',
    'must be an iterator of this GtkTextBuffer'];
const EMIT_REALIZED = ['needs', 'gtk_widget_get_realized(GTK_WIDGET(obj)) != FALSE', 'realized (in a shown window)'];
const EMIT_TRACKED_SEQUENCE = [2,
    'gtk_gesture_handles_sequence(GTK_GESTURE(obj), static_cast<GdkEventSequence *>(g_value_get_boxed(arg))) != FALSE',
    'must be a sequence this %s tracks (only input starts one)'];
const EMIT_GUARDS = [
    // map on an unrealized widget and unrealize on a mapped one aborted; unrealize on a window,
    // show on a popover, window-added or startup on an application never started crashed
    'GtkWidget::realize' => [['run-by', 'GTK', 'realize()']],
    'GtkWidget::unrealize' => [['run-by', 'GTK', 'unrealize()']],
    'GtkWidget::map' => [['run-by', 'GTK', 'set_visible() in a shown window']],
    'GtkWidget::unmap' => [['run-by', 'GTK', 'set_visible() in a shown window']],
    'GtkWidget::show' => [['run-by', 'GTK', 'set_visible()']],
    'GtkWidget::hide' => [['run-by', 'GTK', 'set_visible()']],
    'GtkApplication::window-added' => [['run-by', 'GTK', 'add_window()']],
    'GtkApplication::window-removed' => [['run-by', 'GTK', 'remove_window()']],
    'GApplication::startup' => [['run-by', 'GTK', 'register(), run()']],
    'GApplication::shutdown' => [['run-by', 'GTK', 'run()']],
    // a preview is a state of the running operation: GTK's `preview` handler takes over the print
    // context and stays connected to `ready` and `got-page-size` with data it frees at the end
    'GtkPrintOperation::preview' => [['run-by', 'GTK', 'run()']],
    'GtkPrintOperationPreview::ready' => [['run-by', 'GTK', 'run()']],
    'GtkPrintOperationPreview::got-page-size' => [['run-by', 'GTK', 'run(), render_page()']],
    // WebKit's handler ends the chooser and drops its reference to the request: a second
    // finished, after the page's chooser has gone, unrefs what is no longer an object
    'WebKitColorChooserRequest::finished' => [['run-by', 'WebKit', 'finish(), cancel()']],
    // keybinding signals: move-focus forwards to get_root(); GtkPopover passes the window's focus
    // widget on unchecked; GtkPaned finds no realized panes otherwise (an abort), and the emoji
    // chooser of GtkText and GtkTextView crashed on an unrealized widget
    'GtkWidget::move-focus' => [['needs', 'gtk_widget_get_root(GTK_WIDGET(obj)) != nullptr', 'in a window']],
    'GtkPopover::activate-default' => [['needs',
        'GTK_IS_WINDOW(gtk_widget_get_root(GTK_WIDGET(obj))) != FALSE'
        . ' && gtk_window_get_focus(GTK_WINDOW(gtk_widget_get_root(GTK_WIDGET(obj)))) != nullptr',
        'in a window that has a focused widget']],
    'GtkPaned::cycle-handle-focus' => [EMIT_REALIZED],
    'GtkText::insert-emoji' => [EMIT_REALIZED],
    'GtkTextView::insert-emoji' => [EMIT_REALIZED],
    // GtkTextBuffer's handlers edit through their iterators: another buffer's was a SIGSEGV
    // (delete-range edited that buffer), a stale one a GTK warning
    'GtkTextBuffer::insert-text' => [[2, ...EMIT_ITER_CURRENT], [2, ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::insert-paintable' => [[2, ...EMIT_ITER_CURRENT], [2, ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::insert-child-anchor' => [[2, ...EMIT_ITER_CURRENT], [2, ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::delete-range' => [[[2, 3], ...EMIT_ITER_CURRENT], [[2, 3], ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::mark-set' => [[2, ...EMIT_ITER_CURRENT], [2, ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::apply-tag' => [[[3, 4], ...EMIT_ITER_CURRENT], [[3, 4], ...EMIT_ITER_OF_BUFFER]],
    'GtkTextBuffer::remove-tag' => [[[3, 4], ...EMIT_ITER_CURRENT], [[3, 4], ...EMIT_ITER_OF_BUFFER]],
    // a subclass's vfunc_extend_selection() starts both ends from the location (VFUNC_FILLED_IN):
    // a null one of the three was written through or read from (SIGSEGV)
    'GtkTextView::extend-selection' => [[[3, 4, 5], 'g_value_get_boxed(arg) != nullptr',
        'must be a GtkTextIter, not null']],
    // switch-page looked the child up and used the miss (SIGSEGV)
    'GtkNotebook::switch-page' => [[2, 'g_value_get_object(arg) != nullptr'
        . ' && gtk_notebook_page_num(GTK_NOTEBOOK(obj), GTK_WIDGET(g_value_get_object(arg))) != -1',
        'must be a page of this GtkNotebook']],
    // any other step is "code should not be reached", an abort
    'GtkFlowBox::move-cursor' => [[2, 'g_value_get_enum(arg) == GTK_MOVEMENT_VISUAL_POSITIONS'
        . ' || g_value_get_enum(arg) == GTK_MOVEMENT_DISPLAY_LINES || g_value_get_enum(arg) == GTK_MOVEMENT_PAGES'
        . ' || g_value_get_enum(arg) == GTK_MOVEMENT_BUFFER_ENDS',
        'must be a step GtkFlowBox handles (VISUAL_POSITIONS, DISPLAY_LINES, PAGES or BUFFER_ENDS)']],
    // GTK emits a gesture's sequence signals only for a sequence it tracks:
    // GtkGestureLongPress::update read the point of an untracked one uninitialised
    'GtkGesture::begin' => [EMIT_TRACKED_SEQUENCE],
    'GtkGesture::update' => [EMIT_TRACKED_SEQUENCE],
    'GtkGesture::end' => [EMIT_TRACKED_SEQUENCE],
    'GtkGesture::cancel' => [EMIT_TRACKED_SEQUENCE],
    'GtkGesture::sequence-state-changed' => [EMIT_TRACKED_SEQUENCE],
];

const NS_GIR = 'http://www.gtk.org/introspection/core/1.0';
const NS_C = 'http://www.gtk.org/introspection/c/1.0';
const NS_GLIB = 'http://www.gtk.org/introspection/glib/1.0';
