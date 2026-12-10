<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use ReflectionClass;

/**
 * One live instance per registered class, for the two generic sweeps that need a target to
 * call methods on: {@see RobustnessTest} (hostile arguments) and {@see TypeDeclarationTest}
 * (arg-less getters against their declared return type).
 *
 * Both used to build their own, and both skipped whatever they could not `new`: an abstract
 * base, a handle GTK only ever hands out (`new` throws on it - CLAUDE.md, `core/fundamental`),
 * a constructor with an argument the generic path cannot invent. That is the bulk of the
 * suite's skips, and it skipped exactly the surface no hand-written test reaches either.
 *
 * A named branch here puts a whole class under both sweeps, so keep them cheap and keep them
 * honest: build the handle the way an application would (`$display->get_clipboard()`,
 * `$notebook->get_page($child)`), never by reaching around the binding.
 *
 * What stays unbuildable is listed in {@see UNREACHABLE}; the sweeps still skip those.
 */
final class GtkInstances
{
    /**
     * Classes no test can produce an instance of, with the reason. Not used in code - it is
     * the answer to "why is this still skipped", kept next to the factory that would hold the
     * branch if one existed.
     *
     * @var array<string, string>
     */
    public const UNREACHABLE = [
        // Input events GTK 4 has no public constructor for (GDK 3's gdk_event_new() is gone) and
        // XTEST cannot fake under Xvfb, which has no touch screen, touchpad or tablet pad; a broken
        // grab needs another client to take the pointer; a crossing never reaches a handler. The
        // rest come from captureInput().
        \Gtk4\GdkCrossingEvent::class => 'GTK 4 turns a crossing into enter/leave on the controllers and '
            . 'hands the event to none: get_current_event() is null there, and the legacy controller sees '
            . 'none (under Xvfb with XTEST: plain, and across an implicit grab)',
        \Gtk4\GdkGrabBrokenEvent::class => 'only GDK creates events, from real input',
        \Gtk4\GdkPadEvent::class => 'only GDK creates events, from real input',
        \Gtk4\GdkTouchEvent::class => 'only GDK creates events, from real input',
        \Gtk4\GdkTouchpadEvent::class => 'only GDK creates events, from real input',
        \Gtk4\GdkEventSequence::class => 'identity of a touch sequence, only ever seen in an event',
        // A render node whose constructor takes what the binding does not speak.
        \Gtk4\GskSubsurfaceNode::class => 'needs a GdkSubsurface, a gpointer GDK keeps private',
        // Printing hands this one out after a dialog and nowhere else.
        \Gtk4\GtkPrintSetup::class => 'only GtkPrintDialog::setup_finish() makes one, after a dialog',
        // wrap() only falls back to an interface class when *no* class up the GType chain is
        // registered. Every widget descends from the registered GtkWidget, so the fallbacks
        // for widget interfaces can never be reached - GtkEntry::get_delegate() answers with
        // the bound GtkText, not with GtkEditableObject. They exist for the non-widget case.
        \Gtk4\GtkAccessibleObject::class => 'every GtkAccessible is a widget or a GtkStackPage, so wrap() finds one',
        \Gtk4\GtkActionableObject::class => 'every GtkActionable is a widget, so wrap() finds a class',
        \Gtk4\GtkEditableObject::class => 'every GtkEditable is a widget, so wrap() finds a class',
        \Gtk4\GtkNativeObject::class => 'every GtkNative is a widget, so wrap() finds a class',
        \Gtk4\GtkOrientableObject::class => 'every GtkOrientable is a widget, so wrap() finds a class',
        \Gtk4\GtkRootObject::class => 'every GtkRoot is a widget, so wrap() finds a class',
        // The non-widget fallback that could be reached is not: every GIcon GTK hands out is a
        // GThemedIcon, which is bound, and the others (GFileIcon, GBytesIcon, GEmblemedIcon)
        // are neither bound nor buildable without a GFile.
        \Gtk4\GIconObject::class => 'every GIcon a bound call answers is a GThemedIcon, which wrap() finds',
        \Gtk4\GtkScrollableObject::class => 'every GtkScrollable is a widget, so wrap() finds a class',
        \Gtk4\GtkStyleProviderObject::class => 'the only style providers PHP can reach are bound',
        \Gtk4\GAsyncResultObject::class => 'every GAsyncResult PHP sees is a bound GTask',
        \Gtk4\GActionObject::class => 'every GAction PHP can reach is a bound GSimpleAction',
        \Gtk4\GActionGroupObject::class => 'the action groups PHP can reach are bound',
        \Gtk4\GActionMapObject::class => 'the action maps PHP can reach are bound',
        // WebKit hands these out inside a signal while a page does something, and capture() serves
        // a page that does what a page can without input. What it cannot raise stays here, with
        // why: what WebKitGTK 2.52 did when a page tried (under Xvfb, without input or network),
        // or what the distribution's build leaves out.
        \Gtk4\WebKitAuthenticationRequest::class => 'only a server challenge (HTTP 401 or 407, a TLS client'
            . ' certificate) raises ::authenticate; the suite runs no server',
        \Gtk4\WebKitAutomationSession::class => 'only a WebDriver client raises ::automation-started',
        \Gtk4\WebKitDeviceInfoPermissionRequest::class => 'enumerateDevices() answers without asking',
        \Gtk4\WebKitMediaKeySystemPermissionRequest::class =>
            'Encrypted Media Extensions are not enabled in the distribution\'s WebKitGTK build',
        \Gtk4\WebKitWebsiteDataAccessPermissionRequest::class =>
            'requestStorageAccess() is granted to a first-party page without asking',
        \Gtk4\WebKitXRPermissionRequest::class =>
            'WebXR is not enabled in the distribution\'s WebKitGTK build',
        \Gtk4\WebKitPermissionRequestObject::class => 'every permission request WebKit makes is a bound class',
        \Gtk4\WebKitITPFirstParty::class =>
            'the ITP summary is empty without third-party traffic, which needs the network',
        \Gtk4\WebKitITPThirdParty::class =>
            'the ITP summary is empty without third-party traffic, which needs the network',
    ];

    /** The ENVIRONMENTAL reason of the D-Bus objects ({@see dbusConnection()}). */
    public const NEEDS_SESSION_BUS = 'needs a session bus (tests/run.sh starts one with dbus-run-session)';

    /** The ENVIRONMENTAL reason of what only fake input hands out ({@see canFakeInput()}). */
    public const NEEDS_FAKE_INPUT = 'needs fake input: the X11 backend, ext-ffi and libXtst (tests/XInput.php)';

    /**
     * Classes the factory builds only where the machine has what they need, with what that is.
     * A branch answers null when it is missing, and {@see GtkInstancesTest} skips the class with
     * this reason instead of failing the guard that every other class is swept or excused.
     *
     * @var array<string, string>
     */
    public const ENVIRONMENTAL = [
        // inputEvent() and captureWebKitInput(): real input through XTEST, which needs the X11
        // backend, ext-ffi and libXtst
        \Gtk4\GdkEvent::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkButtonEvent::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkFocusEvent::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkKeyEvent::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkScrollEvent::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkDrag::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GdkDrop::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\GtkDragIcon::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitHitTestResult::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitOptionMenu::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitOptionMenuItem::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitColorChooserRequest::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitFileChooserRequest::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitClipboardPermissionRequest::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitPointerLockPermissionRequest::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitNotificationPermissionRequest::class => self::NEEDS_FAKE_INPUT,
        \Gtk4\WebKitNotification::class => self::NEEDS_FAKE_INPUT,
        // dbusConnection(): a connection of its own to the session bus tests/run.sh starts
        \Gtk4\GDBusConnection::class => self::NEEDS_SESSION_BUS,
        \Gtk4\GDBusProxy::class => self::NEEDS_SESSION_BUS,
        \Gtk4\GDBusMethodInvocation::class => self::NEEDS_SESSION_BUS,
        \Gtk4\GTlsCertificate::class => 'needs a GIO TLS backend (Debian/Ubuntu: glib-networking)',
        \Gtk4\GdkToplevelObject::class => 'its window-manager requests are real off X11 (tests/run.sh forces'
            . ' GDK_BACKEND=x11, where Xvfb has no manager to answer them): on the Windows desktop the'
            . ' sweeps\' invented calls on a standalone toplevel surface left GDK in a state that killed'
            . ' the next window presented (an access violation in VfuncTest, 2026-09-11)',
    ];

    /**
     * Owners of handles that are only valid while the object they came from lives - the
     * notebook behind a page, the layout manager behind a layout child. Held until
     * {@see release()}, which both sweeps call from tearDown().
     *
     * @var list<object>
     */
    private static array $owners = [];

    /** Drop the pinned owners. Called from tearDown(), so a sweep never leaks a window or a bus connection. */
    public static function release(): void
    {
        $owners = self::$owners;
        self::$owners = [];
        foreach ($owners as $owner) {
            // GLib's reference on an invocation goes only with an answer, and it keeps its
            // connection alive: answer before the connections close
            if ($owner instanceof \Gtk4\GDBusMethodInvocation) {
                try {
                    $owner->return_dbus_error('org.phpgtk4.Sweep.Released', 'the sweep is over');
                } catch (\LogicException) {
                    // a sweep's return_*() answered it already
                }
            }
        }
        foreach ($owners as $owner) {
            if ($owner instanceof \Gtk4\GtkWindow) {
                $owner->destroy();
            } elseif ($owner instanceof \Gtk4\GDBusConnection) {
                try {
                    $owner->close_sync(null);   // and with it what is exported there and every pending call
                } catch (\Gtk4\GError $e) {
                    if (!$owner->is_closed()) {   // else the sweep closed it, or a close() it started finished
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * Whether $class is the generated fallback of an interface (`Gtk4\GtkEditableObject` for
     * `GtkEditable`) whose code the sweeps run anyway: each of its methods is an
     * `@implementation-alias` that a class nothing excuses carries too, so it is the same C
     * function reached through that class. The sweeps leave such a class out instead of skipping
     * it; GtkInstancesTest::testAFallbackClassOnlyAliasesItsInterface() proves the implementors are
     * built. `GAsyncResultObject` is no such class: GTask declares its own get_source_object().
     *
     * @param class-string $class
     */
    public static function isInterfaceFallback(string $class): bool
    {
        if (
            !isset(self::UNREACHABLE[$class]) || !str_ends_with($class, 'Object')
            || !interface_exists(substr($class, 0, -strlen('Object')))
        ) {
            return false;
        }
        foreach (self::aliasesOf($class) as $alias) {
            if (self::implementorOf($alias) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * A registered class nothing excuses whose method is the same alias, or null. $alias is a
     * `Gtk4\<Interface>::<method>` target; '' (a method with C code of its own) has none.
     *
     * @return class-string|null
     */
    public static function implementorOf(string $alias): ?string
    {
        if ($alias === '') {
            return null;
        }
        $method = substr($alias, strrpos($alias, ':') + 1);
        foreach (new \ReflectionExtension('gtk4')->getClasses() as $rc) {
            $name = $rc->getName();
            $same = (self::aliasesOf($name)[$method] ?? '') === $alias;
            if ($same && !$rc->isInterface() && !isset(self::UNREACHABLE[$name])) {
                return $name;
            }
        }
        return null;
    }

    /** @var array<string, array<string, string>>|null class => method => alias target, from the stubs */
    private static ?array $aliases = null;

    /**
     * The `@implementation-alias` target of each method $class declares, as the stubs write it
     * ('' for a method with C code of its own).
     *
     * @return array<string, string>
     */
    public static function aliasesOf(string $class): array
    {
        if (self::$aliases === null) {
            self::$aliases = [];
            $stubs = [__DIR__ . '/../src/gtk4.stub.php', ...glob(__DIR__ . '/../src/*/*.stub.php') ?: []];
            foreach ($stubs as $file) {
                $text = (string) file_get_contents($file);
                $declaration = '/^(?:final |abstract )?class (\w+)\b[^{]*\{(.*?)^\}/ms';
                preg_match_all($declaration, $text, $classes, PREG_SET_ORDER);
                foreach ($classes as [, $short, $body]) {
                    $method = '/(?:@implementation-alias (\S+)\s*\*\/\s*)?public (?:static )?function (\w+)\(/';
                    preg_match_all($method, $body, $methods, PREG_SET_ORDER);
                    self::$aliases['Gtk4\\' . $short] = [];
                    foreach ($methods as [, $alias, $name]) {
                        self::$aliases['Gtk4\\' . $short][$name] = $alias;
                    }
                }
            }
        }
        return self::$aliases[$class] ?? [];
    }

    /**
     * An instance of $class, or null when nothing can build one.
     *
     * @param class-string $class
     */
    public static function make(string $class): ?object
    {
        $made = self::build($class);
        if ($made instanceof \Gtk4\GtkWindow) {
            self::pin($made);   // GTK keeps a toplevel alive until it is destroyed: release() does
        }
        return $made;
    }

    /**
     * @param class-string $class
     */
    private static function build(string $class): ?object
    {
        return match ($class) {
            \Gtk4\GtkApplication::class => new \Gtk4\GtkApplication(null, 1 << 5),
            \Gtk4\GApplication::class => new \Gtk4\GApplication(null, 1 << 5),
            \Gtk4\GSimpleAction::class => new \Gtk4\GSimpleAction('a', 's'),
            \Gtk4\PhpValue::class => new \Gtk4\PhpValue('v'),
            \Gtk4\GdkTexture::class => \Gtk4\GdkTexture::new_from_bytes(PngFixture::red(2, 1)),
            // GSK: a render node is built from its parts (the base class through a colour node),
            // a renderer through the cairo one, a path through its builder.
            \Gtk4\GskRenderNode::class => self::colorNode(),
            \Gtk4\GskColorNode::class => self::colorNode(),
            \Gtk4\GskOpacityNode::class => new \Gtk4\GskOpacityNode(self::colorNode(), 0.5),
            \Gtk4\GskBlurNode::class => new \Gtk4\GskBlurNode(self::colorNode(), 2.0),
            \Gtk4\GskClipNode::class => new \Gtk4\GskClipNode(self::colorNode(), self::rect()),
            \Gtk4\GskRoundedClipNode::class => new \Gtk4\GskRoundedClipNode(
                self::colorNode(),
                self::rounded(),
            ),
            \Gtk4\GskContainerNode::class => new \Gtk4\GskContainerNode([self::colorNode(), self::colorNode()]),
            \Gtk4\GskTransformNode::class => new \Gtk4\GskTransformNode(self::colorNode(), new \Gtk4\GskTransform()),
            \Gtk4\GskDebugNode::class => new \Gtk4\GskDebugNode(self::colorNode(), 'debug'),
            \Gtk4\GskColorMatrixNode::class => new \Gtk4\GskColorMatrixNode(
                self::colorNode(),
                self::colorMatrix(),
                \Gtk4\GrapheneVec4::zero(),
            ),
            \Gtk4\GskCairoNode::class => new \Gtk4\GskCairoNode(self::rect()),
            // Values with static constructors, or constructor arguments the generic path cannot
            // invent (a time zone, a tab count, a title, an icon name, a certificate).
            \Gtk4\GrapheneMatrix::class => self::colorMatrix(),
            \Gtk4\GrapheneVec2::class => \Gtk4\GrapheneVec2::zero(),
            \Gtk4\GrapheneVec3::class => \Gtk4\GrapheneVec3::zero(),
            \Gtk4\GrapheneVec4::class => \Gtk4\GrapheneVec4::zero(),
            \Gtk4\GTimeZone::class => \Gtk4\GTimeZone::new_utc(),
            \Gtk4\GDateTime::class => \Gtk4\GDateTime::new_from_unix_utc(0),
            \Gtk4\GNotification::class => new \Gtk4\GNotification('title'),
            \Gtk4\GThemedIcon::class => new \Gtk4\GThemedIcon('edit-copy'),
            \Gtk4\GTlsCertificate::class => self::certificate(),
            \Gtk4\GtkAspectFrame::class => new \Gtk4\GtkAspectFrame(0.5, 0.5, 1.0, false),
            // The abstract streams through the memory-backed ones, the way the sweeps build
            // every abstract base: the members the base declares are the ones under test.
            \Gtk4\GInputStream::class => \Gtk4\GMemoryInputStream::new_from_bytes('bytes'),
            \Gtk4\GOutputStream::class => \Gtk4\GMemoryOutputStream::new_resizable(),
            // The seat and its pointer device, which the headless X server does provide.
            \Gtk4\GdkSeat::class => self::display()->get_default_seat(),
            \Gtk4\GdkDevice::class => self::display()->get_default_seat()?->get_pointer(),
            // Pango: a layout the way a widget has one, the interned default language, tab stops.
            \Gtk4\PangoLayout::class => self::pin(new \Gtk4\GtkLabel('x'))->get_layout(),
            \Gtk4\PangoLanguage::class => \Gtk4\PangoLanguage::get_default(),
            \Gtk4\PangoTabArray::class => new \Gtk4\PangoTabArray(2, true),
            \Gtk4\GskTextNode::class => self::textNode(),
            // Pango: the backend owns the font map, fonts, families, faces and font sets; a
            // widget's context is where all of them come from.
            \Gtk4\PangoFontMap::class => self::pangoFont()->get_font_map(),
            \Gtk4\PangoFont::class => self::pangoFont(),
            \Gtk4\PangoFontFace::class => self::pangoFont()->get_face(),
            \Gtk4\PangoFontFamily::class => self::pangoFont()->get_face()->get_family(),
            \Gtk4\PangoFontset::class => self::pangoContext()->load_fontset(
                \Gtk4\PangoFontDescription::from_string('Sans 12'),
                \Gtk4\PangoLanguage::get_default(),
            ),
            \Gtk4\PangoFontMetrics::class => self::pangoFont()->get_metrics(null),
            \Gtk4\GskCrossFadeNode::class => new \Gtk4\GskCrossFadeNode(self::colorNode(), self::colorNode(), 0.5),
            \Gtk4\GskBlendNode::class => new \Gtk4\GskBlendNode(
                self::colorNode(),
                self::colorNode(),
                \Gtk4\GskBlendMode::Multiply,
            ),
            \Gtk4\GskMaskNode::class => new \Gtk4\GskMaskNode(
                self::colorNode(),
                self::colorNode(),
                \Gtk4\GskMaskMode::Alpha,
            ),
            \Gtk4\GskRepeatNode::class => new \Gtk4\GskRepeatNode(self::rect(), self::colorNode()),
            \Gtk4\GskBorderNode::class => new \Gtk4\GskBorderNode(
                self::rounded(),
                [1.0, 1.0, 1.0, 1.0],
                [self::rgba(), self::rgba(), self::rgba(), self::rgba()],
            ),
            \Gtk4\GskInsetShadowNode::class => new \Gtk4\GskInsetShadowNode(
                self::rounded(),
                self::rgba(),
                1.0,
                1.0,
                1.0,
                2.0,
            ),
            \Gtk4\GskOutsetShadowNode::class => new \Gtk4\GskOutsetShadowNode(
                self::rounded(),
                self::rgba(),
                1.0,
                1.0,
                1.0,
                2.0,
            ),
            \Gtk4\GskShadowNode::class => new \Gtk4\GskShadowNode(self::colorNode(), [[self::rgba(), 1.0, 1.0, 2.0]]),
            \Gtk4\GskLinearGradientNode::class => new \Gtk4\GskLinearGradientNode(
                self::rect(),
                new \Gtk4\GraphenePoint(0.0, 0.0),
                new \Gtk4\GraphenePoint(4.0, 4.0),
                self::stops(),
            ),
            \Gtk4\GskRepeatingLinearGradientNode::class => new \Gtk4\GskRepeatingLinearGradientNode(
                self::rect(),
                new \Gtk4\GraphenePoint(0.0, 0.0),
                new \Gtk4\GraphenePoint(4.0, 4.0),
                self::stops(),
            ),
            \Gtk4\GskRadialGradientNode::class => new \Gtk4\GskRadialGradientNode(
                self::rect(),
                new \Gtk4\GraphenePoint(2.0, 2.0),
                2.0,
                2.0,
                0.0,
                1.0,
                self::stops(),
            ),
            \Gtk4\GskRepeatingRadialGradientNode::class => new \Gtk4\GskRepeatingRadialGradientNode(
                self::rect(),
                new \Gtk4\GraphenePoint(2.0, 2.0),
                2.0,
                2.0,
                0.0,
                1.0,
                self::stops(),
            ),
            \Gtk4\GskConicGradientNode::class => new \Gtk4\GskConicGradientNode(
                self::rect(),
                new \Gtk4\GraphenePoint(2.0, 2.0),
                0.0,
                self::stops(),
            ),
            \Gtk4\GskTextureNode::class => new \Gtk4\GskTextureNode(
                \Gtk4\GdkTexture::new_from_bytes(PngFixture::red(2, 1)),
                self::rect(),
            ),
            \Gtk4\GskTextureScaleNode::class => new \Gtk4\GskTextureScaleNode(
                \Gtk4\GdkTexture::new_from_bytes(PngFixture::red(2, 1)),
                self::rect(),
                \Gtk4\GskScalingFilter::Linear,
            ),
            \Gtk4\GskFillNode::class => new \Gtk4\GskFillNode(
                self::colorNode(),
                self::path(),
                \Gtk4\GskFillRule::Winding,
            ),
            \Gtk4\GskStrokeNode::class => new \Gtk4\GskStrokeNode(
                self::colorNode(),
                self::path(),
                new \Gtk4\GskStroke(1.0),
            ),
            \Gtk4\GskRenderer::class => new \Gtk4\GskCairoRenderer(),
            \Gtk4\GskPath::class => self::path(),
            \Gtk4\GskPathMeasure::class => new \Gtk4\GskPathMeasure(self::path()),
            \Gtk4\GskPathPoint::class => self::path()->get_start_point()
                ?? throw new \RuntimeException('a closed path has a start point'),
            \Gtk4\GskStroke::class => new \Gtk4\GskStroke(1.0),
            \Gtk4\GskRoundedRect::class => self::rounded(),
            // GdkPixbuf: a 2x2 RGBA image, its loader, a format from the registry; the texture
            // bridge from the same PNG fixture the GdkTexture branch uses.
            \Gtk4\GdkPixbuf::class => new \Gtk4\GdkPixbuf(\Gtk4\GdkColorspace::Rgb, true, 8, 2, 2),
            \Gtk4\GdkPixbufFormat::class => \Gtk4\GdkPixbuf::get_formats()[0]
                ?? throw new \RuntimeException('gdk-pixbuf ships at least the PNG loader'),
            \Gtk4\GdkPixbufAnimation::class => self::pixbufAnimation(),
            \Gtk4\GdkPixbufAnimationIter::class => self::pixbufAnimation()->get_iter(),
            \Gtk4\GdkMemoryTexture::class => new \Gtk4\GdkMemoryTexture(
                2,
                2,
                \Gtk4\GdkMemoryFormat::R8g8b8a8,
                str_repeat("\xff\x00\x00\xff", 4),
                8,
            ),
            \Gtk4\GdkTextureDownloader::class => new \Gtk4\GdkTextureDownloader(
                \Gtk4\GdkTexture::new_from_bytes(PngFixture::red(2, 1)),
            ),
            // Printing: a named paper size (null is the locale's default), the rest through `new`.
            \Gtk4\GtkPaperSize::class => new \Gtk4\GtkPaperSize(null),
            \Gtk4\GError::class => new \Gtk4\GError('x'),
            \Gtk4\GVariant::class => new \Gtk4\GVariant('(ia{sv}av)', [1, ['label' => 'x'], []]),
            \Gtk4\GListStore::class => new \Gtk4\GListStore(),
            \Gtk4\GtkFilter::class, \Gtk4\GtkCustomFilter::class => new \Gtk4\GtkCustomFilter(fn() => true),
            \Gtk4\GtkSorter::class, \Gtk4\GtkCustomSorter::class => new \Gtk4\GtkCustomSorter(fn() => 0),
            \Gtk4\GtkShortcutTrigger::class, \Gtk4\GtkKeyvalTrigger::class => new \Gtk4\GtkKeyvalTrigger(0x61, 0),
            \Gtk4\GtkShortcutAction::class, \Gtk4\GtkCallbackAction::class => new \Gtk4\GtkCallbackAction(fn() => true),
            \Gtk4\GtkNamedAction::class => new \Gtk4\GtkNamedAction('app.x'),
            \Gtk4\GtkFilterListModel::class, \Gtk4\GtkSortListModel::class,
            \Gtk4\GtkDrawingArea::class => new $class(),
            \Gtk4\GtkWidget::class => new \Gtk4\GtkButton(),   // abstract: exercise through a subclass
            \Gtk4\GParamSpec::class => self::paramSpec(),
            \Gtk4\GObject::class => new \Gtk4\PhpValue('v'),
            \Gtk4\GdkRGBA::class, \Gtk4\GdkRectangle::class, \Gtk4\GMainLoop::class,
            \Gtk4\GtkWindow::class, \Gtk4\GtkButton::class, \Gtk4\GtkLabel::class => new $class(),
            \Gtk4\GtkApplicationWindow::class => new \Gtk4\GtkApplicationWindow(self::registeredApp()),
            \Gtk4\GtkBox::class => new \Gtk4\GtkBox(\Gtk4\GtkOrientation::Horizontal, 0),
            \Gtk4\GtkPaned::class => new \Gtk4\GtkPaned(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GtkScale::class => new \Gtk4\GtkScale(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GtkAdjustment::class => new \Gtk4\GtkAdjustment(0.0, 0.0, 100.0, 1.0, 10.0, 0.0),
            \Gtk4\GtkSpinButton::class => new \Gtk4\GtkSpinButton(null, 1.0, 0),
            \Gtk4\GtkEntryBuffer::class => new \Gtk4\GtkEntryBuffer('abc', -1),
            \Gtk4\GtkBitset::class => \Gtk4\GtkBitset::new_range(0, 4),
            // Concrete classes whose only obstacle is a required argument the generic path
            // cannot invent (an enum case, a content type). One line each is all it takes to
            // put their whole method surface under the sweeps.
            \Gtk4\GtkSeparator::class => new \Gtk4\GtkSeparator(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GtkBoxLayout::class => new \Gtk4\GtkBoxLayout(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GtkGesturePan::class => new \Gtk4\GtkGesturePan(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GtkSizeGroup::class => new \Gtk4\GtkSizeGroup(\Gtk4\GtkSizeGroupMode::Both),
            \Gtk4\GtkStringObject::class => new \Gtk4\GtkStringObject('x'),
            \Gtk4\GtkTextMark::class => new \Gtk4\GtkTextMark('m', false),
            \Gtk4\GtkDropTarget::class => new \Gtk4\GtkDropTarget('string', 1 << 0),
            \Gtk4\GtkDropTargetAsync::class => new \Gtk4\GtkDropTargetAsync(null, 1 << 0),
            \Gtk4\GtkEventControllerScroll::class => new \Gtk4\GtkEventControllerScroll(1 << 0),
            // Abstract bases, exercised through the plainest concrete subclass.
            \Gtk4\GtkGesture::class => new \Gtk4\GtkGestureClick(),
            \Gtk4\GtkEventController::class => new \Gtk4\GtkEventControllerKey(),
            \Gtk4\GtkLayoutManager::class => new \Gtk4\GtkBoxLayout(\Gtk4\GtkOrientation::Horizontal),
            \Gtk4\GMenuModel::class => new \Gtk4\GMenu(),
            \Gtk4\GdkSnapshot::class => new \Gtk4\GtkSnapshot(),
            // Handles GTK hands out but never lets PHP build - they come from their owner,
            // and the handle is what keeps that owner alive (BOXED_OWNERS for the iter, a
            // plain reference for the page).
            \Gtk4\GtkTextIter::class => new \Gtk4\GtkTextBuffer()->get_start_iter(),
            \Gtk4\GtkPrintContext::class => self::printContext(),
            \Gtk4\GtkStackPage::class => self::pin(new \Gtk4\GtkStack())->add_child(new \Gtk4\GtkButton()),
            \Gtk4\GdkDisplay::class => \Gtk4\GdkDisplay::get_default(),
            \Gtk4\GtkTreeListModel::class => self::treeListModel(),
            \Gtk4\GtkTreeListRow::class => self::treeListModel()->get_child_row(0),
            // The display's own handles: no constructor, one owner that outlives every test.
            \Gtk4\GdkClipboard::class => self::display()->get_clipboard(),
            \Gtk4\GdkSurface::class => \Gtk4\GdkSurface::new_toplevel(self::display()),
            // A toplevel surface is a backend-private GdkSurface subclass; wrap() refines it
            // to the interface's fallback (INTERFACE_FALLBACK_BASE), so the same call builds it.
            \Gtk4\GdkToplevelObject::class => self::toplevelSurface(),
            // never up(): a GTestDBus is bypassed inside this suite (CLAUDE.md "Tests"), but its
            // flags/address getters and add_service_dir() are a surface like any other
            \Gtk4\GTestDBus::class => new \Gtk4\GTestDBus(\Gtk4\GTestDBusFlags::NONE),
            // D-Bus on a connection of the sweep's own, never the process singleton (exit-on-close):
            // the bus daemon answers every call at once, so the garbage reaches no blocking wait
            \Gtk4\GDBusConnection::class => self::dbusConnection(),
            \Gtk4\GDBusProxy::class => self::dbusProxy(),
            \Gtk4\GDBusMethodInvocation::class => self::dbusInvocation(),
            // D-Bus introspection: a node parsed from XML, and what hangs off it
            \Gtk4\GDBusNodeInfo::class => self::dbusNode(),
            \Gtk4\GDBusInterfaceInfo::class => self::dbusNode()->interfaces[0],
            \Gtk4\GDBusMethodInfo::class => self::dbusNode()->interfaces[0]->methods[0],
            \Gtk4\GDBusSignalInfo::class => self::dbusNode()->interfaces[0]->signals[0],
            \Gtk4\GDBusPropertyInfo::class => self::dbusNode()->interfaces[0]->properties[0],
            \Gtk4\GDBusArgInfo::class => self::dbusNode()->interfaces[0]->methods[0]->in_args[0],
            \Gtk4\GdkMonitor::class => self::display()->get_monitors()->get_item(0),
            \Gtk4\GtkIconPaintable::class => \Gtk4\GtkIconTheme::get_for_display(self::display())
                ->lookup_icon('list-add', null, 16, 1, \Gtk4\GtkTextDirection::None, 0),
            \Gtk4\GrapheneRect::class => self::bounds(),
            \Gtk4\CairoSurface::class => \Gtk4\GdkTexture::new_from_bytes(PngFixture::red(2, 1))->download(),
            \Gtk4\CairoContext::class => self::pin(new \Gtk4\GtkSnapshot())->append_cairo(self::bounds()),
            \Gtk4\GdkPaintableObject::class => self::pin(new \Gtk4\GtkSnapshot())->to_paintable(null),
            \Gtk4\GtkNotebookPage::class => self::notebookPage(),
            \Gtk4\GtkLayoutChild::class, \Gtk4\GtkGridLayoutChild::class => self::layoutChild(
                new \Gtk4\GtkGridLayout(),
            ),
            \Gtk4\GtkFixedLayoutChild::class => self::layoutChild(new \Gtk4\GtkFixedLayout()),
            \Gtk4\GtkOverlayLayoutChild::class => self::layoutChild(new \Gtk4\GtkOverlayLayout()),
            \Gtk4\GtkSelectionModelObject::class => self::pin(new \Gtk4\GtkStack())->get_pages(),
            \Gtk4\GListModelObject::class => self::pin(new \Gtk4\GtkBox(\Gtk4\GtkOrientation::Horizontal, 0))
                ->observe_children(),
            \Gtk4\GtkBuilderScopeObject::class => self::pin(new \Gtk4\GtkBuilder())->get_scope(),
            \Gtk4\GtkCssSection::class => self::cssSection(),
            \Gtk4\GtkListItem::class => self::listItem(),
            \Gtk4\GtkListHeader::class => self::listHeader(),
            \Gtk4\GtkColumnViewRow::class => self::columnViewPart('row'),
            \Gtk4\GtkColumnViewCell::class => self::columnViewPart('cell'),
            // WebKit (--enable-gtk4-webkit): one web view for the whole run - each one starts a
            // web process - and what an application reaches through it; the records with
            // constructor arguments the generic path cannot invent (an enum case, a script).
            \Gtk4\WebKitWebView::class, \Gtk4\WebKitWebViewBase::class => self::webView(),
            \Gtk4\WebKitBackForwardList::class => self::webView()->get_back_forward_list(),
            \Gtk4\WebKitFindController::class => self::webView()->get_find_controller(),
            \Gtk4\WebKitWebInspector::class => self::webView()->get_inspector(),
            \Gtk4\WebKitEditorState::class => self::webView()->get_editor_state(),
            \Gtk4\WebKitWindowProperties::class => self::webView()->get_window_properties(),
            \Gtk4\WebKitWebViewSessionState::class => self::webView()->get_session_state(),
            \Gtk4\WebKitNetworkSession::class => self::webView()->get_network_session(),
            \Gtk4\WebKitCookieManager::class => self::webView()->get_network_session()->get_cookie_manager(),
            \Gtk4\WebKitWebsiteDataManager::class => self::webView()->get_network_session()->get_website_data_manager(),
            \Gtk4\WebKitFaviconDatabase::class => self::faviconDatabase(),
            // The abstract input-method context has no bound concrete subclass; a PHP one is the
            // plainest there is. A scheme response is a stream with a length.
            \Gtk4\WebKitInputMethodContext::class => self::inputMethodContext(),
            \Gtk4\WebKitURISchemeResponse::class => new \Gtk4\WebKitURISchemeResponse(
                \Gtk4\GMemoryInputStream::new_from_bytes('<p>hi</p>'),
                -1,
            ),
            \Gtk4\SoupCookie::class => new \Gtk4\SoupCookie('name', 'value', 'example.test', '/', -1),
            \Gtk4\SoupMessageHeaders::class => new \Gtk4\SoupMessageHeaders(\Gtk4\SoupMessageHeadersType::Request),
            \Gtk4\GdkEvent::class, \Gtk4\GdkButtonEvent::class, \Gtk4\GdkFocusEvent::class,
            \Gtk4\GdkKeyEvent::class, \Gtk4\GdkScrollEvent::class,
            \Gtk4\GdkDrag::class, \Gtk4\GdkDrop::class, \Gtk4\GtkDragIcon::class => self::inputEvent($class),
            \Gtk4\WebKitHitTestResult::class, \Gtk4\WebKitOptionMenu::class, \Gtk4\WebKitOptionMenuItem::class,
            \Gtk4\WebKitColorChooserRequest::class, \Gtk4\WebKitFileChooserRequest::class,
            \Gtk4\WebKitClipboardPermissionRequest::class, \Gtk4\WebKitPointerLockPermissionRequest::class,
            \Gtk4\WebKitNotificationPermissionRequest::class, \Gtk4\WebKitNotification::class => self::captured($class),
            \Gtk4\WebKitPolicyDecision::class => self::captured(\Gtk4\WebKitNavigationPolicyDecision::class),
            \Gtk4\WebKitURISchemeRequest::class,
            \Gtk4\WebKitFormSubmissionRequest::class,
            \Gtk4\WebKitScriptDialog::class,
            \Gtk4\WebKitScriptMessageReply::class,
            \Gtk4\WebKitNavigationAction::class,
            \Gtk4\WebKitNavigationPolicyDecision::class,
            \Gtk4\WebKitResponsePolicyDecision::class,
            \Gtk4\WebKitPermissionStateQuery::class,
            \Gtk4\WebKitGeolocationPermissionRequest::class,
            \Gtk4\WebKitUserMediaPermissionRequest::class,
            \Gtk4\WebKitBackForwardListItem::class,
            \Gtk4\WebKitWebResource::class,
            \Gtk4\WebKitURIResponse::class,
            \Gtk4\WebKitWebsiteData::class,
            \Gtk4\WebKitUserContentFilter::class,
            \Gtk4\WebKitDownload::class => self::captured($class),
            \Gtk4\WebKitSecurityManager::class => self::webView()->get_context()->get_security_manager(),
            \Gtk4\WebKitGeolocationManager::class => self::webView()->get_context()->get_geolocation_manager(),
            \Gtk4\WebKitPrintOperation::class => new \Gtk4\WebKitPrintOperation(self::webView()),
            \Gtk4\WebKitContextMenuItem::class => \Gtk4\WebKitContextMenuItem::new_separator(),
            \Gtk4\WebKitCredential::class => new \Gtk4\WebKitCredential(
                'user',
                'secret',
                \Gtk4\WebKitCredentialPersistence::None,
            ),
            \Gtk4\WebKitFeatureList::class => \Gtk4\WebKitSettings::get_all_features(),
            \Gtk4\WebKitFeature::class => \Gtk4\WebKitSettings::get_all_features()->get(0),
            \Gtk4\WebKitGeolocationPosition::class => new \Gtk4\WebKitGeolocationPosition(52.5, 13.4, 10.0),
            \Gtk4\WebKitInputMethodUnderline::class => new \Gtk4\WebKitInputMethodUnderline(0, 1),
            \Gtk4\WebKitSecurityOrigin::class => new \Gtk4\WebKitSecurityOrigin('https', 'example.org', 443),
            \Gtk4\WebKitURIRequest::class => new \Gtk4\WebKitURIRequest('about:blank'),
            \Gtk4\WebKitUserContentFilterStore::class => new \Gtk4\WebKitUserContentFilterStore(
                sys_get_temp_dir() . '/php-gtk4-filters-' . getmypid(),
            ),
            \Gtk4\WebKitUserMessage::class => new \Gtk4\WebKitUserMessage('ping'),
            \Gtk4\WebKitUserScript::class => new \Gtk4\WebKitUserScript(
                'window.phpgtk = 1;',
                \Gtk4\WebKitUserContentInjectedFrames::AllFrames,
                \Gtk4\WebKitUserScriptInjectionTime::Start,
            ),
            \Gtk4\WebKitUserStyleSheet::class => new \Gtk4\WebKitUserStyleSheet(
                'body { color: red; }',
                \Gtk4\WebKitUserContentInjectedFrames::AllFrames,
                \Gtk4\WebKitUserStyleLevel::User,
            ),
            \Gtk4\JSCValue::class => \Gtk4\JSCValue::new_number(self::jsContext(), 1.0),
            \Gtk4\JSCException::class => new \Gtk4\JSCException(self::jsContext(), 'x'),
            default => self::plain($class),
        };
    }

    private static ?\Gtk4\WebKitWebView $webView = null;

    /** Start the next WebKit branch on a new web view: a sweep has navigated this one. */
    public static function forgetWebView(): void
    {
        self::$webView = null;
    }

    /**
     * The shared web view of the run, for the WebKit branches above ({@see capture()} keeps its
     * own). A web view starts a web process and a network process; one is plenty for sweeping
     * getters and argument checks, and it is not destroyed, like {@see display()}'s handles -
     * only dropped by {@see forgetWebView()}. It runs on an ephemeral network session, so what the
     * sweeps do to its cookies, website data and favicons (clear(), remove(), ...) stays in memory
     * instead of reaching the profile in ~/.local/share/webkitgtk/.
     *
     * It is usually the run's first web view, made in RobustnessTest's data providers, before any
     * test's handler is installed: WebKit's once-per-process GL notice landed in PHPUnit's own
     * handler there, which counts it as a warning and fails the run (PHPUnit 13; 12 let it go to
     * stderr). So the same environmental messages GtkTestCase drops are dropped here, and
     * everything else goes on to the handler that was installed.
     */
    private static function webView(): \Gtk4\WebKitWebView
    {
        return self::$webView ??= self::quietly(
            static fn(): \Gtk4\WebKitWebView => new \Gtk4\WebKitWebView(\Gtk4\WebKitNetworkSession::new_ephemeral()),
        );
    }

    /**
     * Run $make with the environmental messages GtkTestCase ignores filtered out here too, see
     * {@see webView()}; everything else goes on to the handler that was installed.
     *
     * @template T
     * @param callable(): T $make
     * @return T
     */
    private static function quietly(callable $make): mixed
    {
        $previous = set_error_handler(
            static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
                foreach (GtkTestCase::ENVIRONMENTAL as $substring) {
                    if (str_contains($message, $substring)) {
                        return true;
                    }
                }
                return $previous !== null && (bool) $previous($severity, $message, $file, $line);
            },
        );
        try {
            return $make();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The page {@see capture()} serves from its URI scheme: an alert, then a message that wants a
     * reply, then a form submission, each after the last was answered.
     */
    private const CAPTURE_PAGE = <<<'HTML'
        <!doctype html><title>sweep</title>
        <form id="f" action="phpgtk-sweep://sweep/done"><input name="q" value="x"></form>
        <script>
        alert('sweep');
        window.webkit.messageHandlers.sweep.postMessage('sweep').catch(() => null)
            .then(() => document.getElementById('f').submit());
        </script>
        HTML;

    /**
     * The page {@see capture()} loads at http://localhost/ afterwards: WebKit asks for neither the
     * location nor a microphone from a custom scheme (both promises just hang), and keeps no
     * website data for one. Its title says when every request was answered; the local storage it
     * writes stays in capture()'s own session directory.
     */
    private const PERMISSION_PAGE = <<<'HTML'
        <!doctype html><title>asking</title>
        <script>
        localStorage.setItem('php-gtk4-capture', '1');   // for capture()'s WebKitWebsiteData
        const ask = (request) => (async () => request())();   // a synchronous throw rejects too
        Promise.allSettled([
            ask(() => new Promise((ok, no) => navigator.geolocation.getCurrentPosition(ok, no))),
            ask(() => navigator.mediaDevices.getUserMedia({audio: true})),
            ask(() => navigator.permissions.query({name: 'geolocation'})),
        ]).then(() => { document.title = 'answered'; });
        </script>
        HTML;

    /**
     * The page {@see captureWebKitInput()} clicks through, one control per 60 px row from the top
     * of the view: what WebKit only answers to real input (a chooser, a menu, a user gesture).
     */
    private const INPUT_PAGE = <<<'HTML'
        <!doctype html><title>input</title>
        <style>body { margin: 0 } .row { position: absolute; left: 0; width: 200px; height: 40px }</style>
        <select class="row" style="top: 0"><option>one</option><option>two</option></select>
        <input class="row" style="top: 60px" type="color">
        <input class="row" style="top: 120px" type="file">
        <button class="row" style="top: 180px" onclick="navigator.clipboard.readText().catch(() => null);
            document.body.requestPointerLock();
            Notification.requestPermission().then((p) => p === 'granted' && new Notification('sweep'));">ask</button>
        HTML;

    /**
     * The objects WebKit hands out for real input, into $got: a hit test result as the pointer
     * moves, the option menu of a clicked <select> (and its first item), the color and file
     * choosers, the permission requests a click's user gesture allows (clipboard, pointer lock,
     * notifications - capture() allows only the last), and the notification that permission lets
     * the page show, handled here so it never reaches the desktop. Every chooser is cancelled and
     * the menu closed. Needs the view on screen at the top left of the display and fake input
     * (tests/XInput.php); without it the classes stay unbuilt, which ENVIRONMENTAL excuses.
     *
     * @param array<class-string, object> $got
     */
    private static function captureWebKitInput(\Gtk4\WebKitWebView $view, array &$got): void
    {
        if (!self::canFakeInput()) {
            return;
        }
        $keep = static function (?object $object) use (&$got): void {
            if ($object !== null) {
                $got[$object::class] ??= $object;
            }
        };
        $view->connect('mouse-target-changed', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitHitTestResult $hit,
        ) use ($keep): void {
            $keep($hit);
        });
        $view->connect('show-option-menu', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitOptionMenu $menu,
        ) use ($keep): bool {
            $keep($menu);
            $keep($menu->get_item(0));
            $menu->close();
            return true;
        });
        $view->connect('run-color-chooser', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitColorChooserRequest $request,
        ) use ($keep): bool {
            $keep($request);
            $request->cancel();
            return true;
        });
        $view->connect('show-notification', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitNotification $notification,
        ) use ($keep): bool {
            $keep($notification);
            return true;
        });
        $view->connect('run-file-chooser', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitFileChooserRequest $request,
        ) use ($keep): bool {
            $keep($request);
            $request->cancel();
            return true;
        });
        $view->load_html(self::INPUT_PAGE, 'http://localhost/');
        self::pumpUntil('the input page', static fn(): bool => $view->get_title() === 'input' && !$view->is_loading());
        $rows = [   // what a click on each row raises
            [\Gtk4\WebKitOptionMenu::class],
            [\Gtk4\WebKitColorChooserRequest::class],
            [\Gtk4\WebKitFileChooserRequest::class],
            [
                \Gtk4\WebKitClipboardPermissionRequest::class,
                \Gtk4\WebKitPointerLockPermissionRequest::class,
                \Gtk4\WebKitNotificationPermissionRequest::class,
                \Gtk4\WebKitNotification::class,
            ],
        ];
        foreach ($rows as $row => $classes) {
            XInput::move(50, 20 + 60 * $row);
            XInput::click(1);
            $raised = 'a click to raise ' . implode(', ', $classes);
            self::pumpUntil($raised, static function () use (&$got, $classes): bool {
                return array_diff($classes, array_keys($got)) === [];
            });
        }
    }

    /** @var array<class-string, object>|null */
    private static ?array $captured = null;

    /** @var list<string> */
    private static array $captureProblems = [];

    /**
     * An object WebKit only hands out while a page runs or once it loaded, from {@see capture()};
     * null where it handed none out, which GtkInstancesTest fails, with {@see captureProblems()},
     * until the class is excused in UNREACHABLE or ENVIRONMENTAL. capture() runs once per process,
     * also when it throws: a second run would only fail on the scheme the first one registered.
     *
     * @param class-string $class
     */
    private static function captured(string $class): ?object
    {
        if (self::$captured === null) {
            self::$captured = [];
            try {
                self::$captured = self::quietly(self::capture(...));
            } catch (\Throwable $e) {
                self::$captureProblems[] = 'capture() threw ' . $e::class . ': ' . $e->getMessage();
            }
        }
        return self::$captured[$class] ?? null;
    }

    /**
     * What went wrong while {@see capture()} ran (a wait that timed out, a registration WebKit
     * refused, an exception), so a class it failed to capture says why instead of just missing.
     *
     * @return list<string>
     */
    public static function captureProblems(): array
    {
        return self::$captureProblems;
    }

    /**
     * Load {@see CAPTURE_PAGE} and {@see PERMISSION_PAGE} once per process, the first from a URI
     * scheme answered in PHP, and keep what every signal handed out on the way, plus what the
     * finished loads and the web view give.
     * Every permission request but the notifications' is denied and the microphone is one of
     * WebKit's mock capture devices, so nothing real is ever opened, and every machine offers the
     * same device (WebKit denies a request no device fits without asking). The view is kept with
     * the objects, which belong to it.
     *
     * The view runs on a network session of its own whose data and cache live in a temporary
     * directory, removed at exit: the local storage the permission page writes, and whatever else
     * a page leaves, never reaches the profile in ~/.local/share/webkitgtk/. Not an ephemeral
     * session, as {@see webView()} has: WebKit 2.52 denies Notification.requestPermission() on one
     * without asking, and WebKitNotificationPermissionRequest would never be handed out.
     *
     * @return array<class-string, object>
     */
    private static function capture(): array
    {
        $got = [];
        $keep = static function (?object $object) use (&$got): void {
            if ($object !== null) {
                $got[$object::class] ??= $object;
            }
        };
        $context = \Gtk4\WebKitWebContext::get_default();
        $context->register_uri_scheme('phpgtk-sweep', static function (
            \Gtk4\WebKitURISchemeRequest $request,
        ) use ($keep): void {
            $keep($request);
            $body = $request->get_path() === '/page' ? self::CAPTURE_PAGE : '<title>done</title>';
            $request->finish(\Gtk4\GMemoryInputStream::new_from_bytes($body), strlen($body), 'text/html');
        });
        // a fresh private directory: mkdir() fails on anything already there, a symlink included
        $profile = sys_get_temp_dir() . '/php-gtk4-capture-' . bin2hex(random_bytes(8));
        if (!@mkdir($profile, 0o700)) {
            throw new \RuntimeException("cannot create the session directory $profile");
        }
        register_shutdown_function(static function () use ($profile): void {
            exec('rm -rf ' . escapeshellarg($profile));
        });
        $view = new \Gtk4\WebKitWebView(new \Gtk4\WebKitNetworkSession("$profile/data", "$profile/cache"));
        $got[\Gtk4\WebKitWebView::class] = $view;
        $view->get_settings()->set_enable_media_stream(true);
        $view->get_settings()->set_enable_mock_capture_devices(true);
        $content = $view->get_user_content_manager();
        if (!$content->register_script_message_handler_with_reply('sweep', null)) {
            self::$captureProblems[] = 'the script message handler "sweep" was refused';
        }
        $content->connect('script-message-with-reply-received', static function (
            \Gtk4\WebKitUserContentManager $manager,
            \Gtk4\JSCValue $value,
            \Gtk4\WebKitScriptMessageReply $reply,
        ) use ($keep): bool {
            $keep($reply);
            $reply->return_error_message('sweep');
            return true;
        });
        $view->connect('decide-policy', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitPolicyDecision $decision,
        ) use ($keep): bool {
            $keep($decision);
            if ($decision instanceof \Gtk4\WebKitNavigationPolicyDecision) {
                $keep($decision->get_navigation_action());
            }
            return false;
        });
        $view->connect('permission-request', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitPermissionRequest $request,
        ) use ($keep): bool {
            $keep($request);
            if ($request instanceof \Gtk4\WebKitNotificationPermissionRequest) {
                $request->allow();   // for the notification captureWebKitInput() keeps
            } else {
                $request->deny();
            }
            return true;
        });
        $view->connect('query-permission-state', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitPermissionStateQuery $query,
        ) use ($keep): bool {
            $keep($query);
            $query->finish(\Gtk4\WebKitPermissionState::Prompt);
            return true;
        });
        $view->connect('script-dialog', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitScriptDialog $dialog,
        ) use ($keep): bool {
            $keep($dialog);
            $dialog->close();
            return true;
        });
        $view->connect('submit-form', static function (
            \Gtk4\WebKitWebView $view,
            \Gtk4\WebKitFormSubmissionRequest $request,
        ) use ($keep): void {
            $keep($request);
            $request->submit();
        });
        $view->load_uri('phpgtk-sweep://sweep/page');
        self::pumpUntil('the scheme page to submit its form', static fn(): bool
            => str_starts_with($view->get_uri(), 'phpgtk-sweep://sweep/done') && !$view->is_loading());

        $resource = $view->get_main_resource();
        $keep($resource);
        $keep($resource?->get_response());
        $keep($view->get_back_forward_list()->get_current_item());

        // A page asks for the location or a microphone only while it is on screen.
        $window = new \Gtk4\GtkWindow();
        $window->set_default_size(300, 300);   // room for every row of INPUT_PAGE
        $window->set_child($view);
        $window->present();
        $view->load_html(self::PERMISSION_PAGE, 'http://localhost/');
        self::pumpUntil('the permission page\'s requests', static fn(): bool => $view->get_title() === 'answered');
        self::captureWebKitInput($view, $got);
        $window->set_child(null);
        $window->destroy();

        $data = null;
        $view->get_network_session()->get_website_data_manager()->fetch(
            \Gtk4\WebKitWebsiteDataTypes::LOCAL_STORAGE,
            null,
            static function (
                \Gtk4\WebKitWebsiteDataManager $manager,
                \Gtk4\GAsyncResult $result,
            ) use (&$data): void {
                $data = $manager->fetch_finish($result);
            },
        );
        self::pumpUntil('fetch() of the local storage', static function () use (&$data): bool {
            return $data !== null;
        });
        $keep($data[0] ?? null);   // the session's only site: localhost

        $directory = sys_get_temp_dir() . '/php-gtk4-filters-' . getmypid();
        register_shutdown_function(static function () use ($directory): void {
            array_map(unlink(...), array_filter(glob($directory . '/*') ?: [], is_file(...)));
            @rmdir($directory);
        });
        $filter = null;
        new \Gtk4\WebKitUserContentFilterStore($directory)->save(
            'sweep',
            '[{"trigger": {"url-filter": "nothing"}, "action": {"type": "block"}}]',
            null,
            static function (
                \Gtk4\WebKitUserContentFilterStore $store,
                \Gtk4\GAsyncResult $result,
            ) use (&$filter): void {
                $filter = $store->save_finish($result);
            },
        );
        self::pumpUntil('save() of a content filter', static function () use (&$filter): bool {
            return $filter !== null;
        });
        $keep($filter);

        $download = $view->download_uri('about:blank');
        $download->cancel();   // in the same turn, before WebKit picks a destination: nothing is written
        $keep($download);
        return $got;
    }

    /** @var array<class-string, object>|null */
    private static ?array $inputEvents = null;

    /**
     * Whether this machine has what an ENVIRONMENTAL $reason names, where that can be told: a
     * class excused with it on a machine that has it is a capture that failed, not a missing
     * capability. False for the reasons nothing here can check.
     */
    public static function provides(string $reason): bool
    {
        return match ($reason) {
            self::NEEDS_FAKE_INPUT => self::canFakeInput(),
            self::NEEDS_SESSION_BUS => is_string(getenv('DBUS_SESSION_BUS_ADDRESS'))
                && getenv('DBUS_SESSION_BUS_ADDRESS') !== '',
            default => false,
        };
    }

    /** Whether XTEST input reaches GTK here: the X11 backend, ext-ffi and libXtst (tests/XInput.php). */
    public static function canFakeInput(): bool
    {
        return getenv('GDK_BACKEND') === 'x11' && XInput::available();
    }

    /**
     * What real input hands out - an event of $class, a drag, a drop, a drag icon - from
     * {@see captureInput()}; null where input cannot be faked.
     *
     * @param class-string $class
     */
    private static function inputEvent(string $class): ?object
    {
        self::$inputEvents ??= self::quietly(self::captureInput(...));
        return self::$inputEvents[$class] ?? null;
    }

    /**
     * Once per process: a presented window with a legacy controller, which sees the events GTK
     * propagates, a drag source on its left half and a drop target on its right, and XTEST input
     * into it (tests/XInput.php). The window taking the focus is a focus event; the pointer moves
     * (a plain GdkEvent: motion has no class of its own), clicks, turns the wheel (scroll), a key
     * goes in, and a press-move-release from one half to the other is a drag and a drop. Each
     * step is retried until its class came. One object of each class is kept, and the window is
     * destroyed again: an event keeps its surface alive.
     *
     * @return array<class-string, object>
     */
    private static function captureInput(): array
    {
        if (!self::canFakeInput()) {
            return [];
        }
        $got = [];
        $keep = static function (?object $object) use (&$got): void {
            if ($object !== null) {
                $got[$object::class] ??= $object;
            }
        };
        $from = new \Gtk4\GtkLabel('from');
        $from->set_size_request(150, 200);
        $to = new \Gtk4\GtkLabel('to');
        $to->set_size_request(150, 200);
        $box = new \Gtk4\GtkBox(\Gtk4\GtkOrientation::Horizontal, 0);
        $box->append($from);
        $box->append($to);
        $window = new \Gtk4\GtkWindow();
        $window->set_child($box);

        $legacy = new \Gtk4\GtkEventControllerLegacy();
        $legacy->connect('event', static function (
            \Gtk4\GtkEventControllerLegacy $controller,
            \Gtk4\GdkEvent $event,
        ) use ($keep): bool {
            $keep($event);
            return false;
        });
        $window->add_controller($legacy);

        $source = new \Gtk4\GtkDragSource();
        $source->connect('prepare', static fn(): \Gtk4\GdkContentProvider
            => \Gtk4\GdkContentProvider::new_for_value('dragged'));
        $source->connect('drag-begin', static function (
            \Gtk4\GtkDragSource $source,
            \Gtk4\GdkDrag $drag,
        ) use ($keep): void {
            $keep($drag);
            $keep(\Gtk4\GtkDragIcon::get_for_drag($drag));
        });
        $from->add_controller($source);
        $target = new \Gtk4\GtkDropTarget('string', \Gtk4\GdkDragAction::COPY);
        $target->connect('drop', static function (\Gtk4\GtkDropTarget $target) use ($keep): bool {
            $keep($target->get_current_drop());
            return true;
        });
        $to->add_controller($target);

        $window->present();
        $pause = static function (float $seconds): void {
            $deadline = microtime(true) + $seconds;
            while (microtime(true) < $deadline) {
                \Gtk4\GLib::main_context_iteration(false);
                usleep(2000);
            }
        };
        // Each step is input and the class it should hand out, tried until that class came: a
        // fixed pause after present() was sometimes too short for the window to be mapped.
        $step = static function (callable $input, string $class) use (&$got): void {
            for ($try = 0; $try < 3 && !isset($got[$class]); $try++) {
                $input();
                $deadline = microtime(true) + 1.0;
                while (!isset($got[$class]) && microtime(true) < $deadline) {
                    \Gtk4\GLib::main_context_iteration(false);
                    usleep(2000);
                }
            }
        };
        $step(static fn(): bool => true, \Gtk4\GdkFocusEvent::class);   // the window taking the focus
        $step(static fn() => XInput::move(60, 50), \Gtk4\GdkEvent::class);   // motion has no class of its own
        $step(static fn() => XInput::click(1), \Gtk4\GdkButtonEvent::class);
        $step(static fn() => XInput::click(4), \Gtk4\GdkScrollEvent::class);   // X's wheel-up button
        $step(static fn() => XInput::key(0x61), \Gtk4\GdkKeyEvent::class);   // GDK_KEY_a
        // drag from the left half to the right one
        $step(static function () use ($pause): void {
            XInput::move(50, 60);
            XInput::press(1);
            foreach ([60, 80, 120, 160, 200, 220] as $x) {
                XInput::move($x, 60);
                $pause(0.1);
            }
            XInput::release(1);
        }, \Gtk4\GdkDrop::class);
        $window->destroy();
        return $got;
    }

    /**
     * Pump the main loop until $until() holds, at most 20 s (a web process has to start); a wait
     * that runs out is recorded in {@see captureProblems()} as waiting for $what.
     */
    private static function pumpUntil(string $what, callable $until): void
    {
        $deadline = microtime(true) + 20.0;
        while (!$until()) {
            if (microtime(true) >= $deadline) {
                self::$captureProblems[] = "timed out waiting for $what";
                return;
            }
            \Gtk4\GLib::main_context_iteration(false);
            usleep(1000);
        }
    }

    private static ?\Gtk4\JSCContext $jsContext = null;

    /** The one JavaScript context of the run, for values and exceptions. */
    private static function jsContext(): \Gtk4\JSCContext
    {
        return self::$jsContext ??= new \Gtk4\JSCContext();
    }

    /**
     * Everything the table does not name: any class that takes no required constructor
     * argument is built plainly, so a newly bound class is covered the day it lands.
     *
     * @param class-string $class
     */
    public static function plain(string $class): ?object
    {
        $rc = new ReflectionClass($class);
        $ctor = $rc->getConstructor();
        if (!$rc->isInstantiable() || ($ctor !== null && $ctor->getNumberOfRequiredParameters() > 0)) {
            return null;
        }

        try {
            return $rc->newInstance();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Keep $owner alive until release(): the handles below are only meaningful while the
     * object that produced them exists.
     *
     * @template T of object
     * @param T $owner
     * @return T
     */
    private static function pin(object $owner): object
    {
        self::$owners[] = $owner;
        return $owner;
    }

    /** A still image as an animation: gdk_pixbuf_animation_new_from_file() on the PNG fixture. */
    private static function pixbufAnimation(): \Gtk4\GdkPixbufAnimation
    {
        $file = sys_get_temp_dir() . '/php-gtk4-instances-' . getmypid() . '.png';
        file_put_contents($file, PngFixture::red(2, 1));
        try {
            return \Gtk4\GdkPixbufAnimation::new_from_file($file);
        } finally {
            unlink($file);
        }
    }

    /** A 4x4 rectangle at the origin, the bounds every GSK sample node uses. */
    private static function rect(): \Gtk4\GrapheneRect
    {
        return \Gtk4\GrapheneRect::alloc()->init(0.0, 0.0, 4.0, 4.0);
    }

    private static function rounded(): \Gtk4\GskRoundedRect
    {
        return new \Gtk4\GskRoundedRect(self::rect(), 1.0, 1.0, 1.0, 1.0);
    }

    private static function rgba(): \Gtk4\GdkRGBA
    {
        return new \Gtk4\GdkRGBA('red');
    }

    /** The identity colour matrix: a colour-matrix node that changes nothing. */
    private static function colorMatrix(): \Gtk4\GrapheneMatrix
    {
        $matrix = \Gtk4\GrapheneMatrix::alloc();
        $matrix->init_identity();
        return $matrix;
    }

    /** A widget's Pango context, the one with a font map behind it; the widget stays pinned. */
    private static function pangoContext(): \Gtk4\PangoContext
    {
        return self::pin(new \Gtk4\GtkLabel('x'))->get_pango_context();
    }

    /**
     * The context a print job hands its draw-page handler: a one-page export to a PDF, which
     * needs no printer and no dialog. The job's nested main loop is where a task WebKit had
     * queued met a freed GtkLabel that still held the primary selection (issue 96).
     */
    private static function printContext(): \Gtk4\GtkPrintContext
    {
        $file = tempnam(sys_get_temp_dir(), 'php-gtk4-print-');
        \assert($file !== false);
        $operation = new \Gtk4\GtkPrintOperation();
        $operation->set_n_pages(1);
        $operation->set_export_filename($file);
        $context = null;
        $operation->connect('draw-page', static function (
            \Gtk4\GtkPrintOperation $o,
            \Gtk4\GtkPrintContext $c,
        ) use (&$context): void {
            $context = $c;
        });
        $operation->run(\Gtk4\GtkPrintOperationAction::Export, null);
        unlink($file);
        \assert($context instanceof \Gtk4\GtkPrintContext, 'an export draws its one page');
        self::pin($operation);
        return $context;
    }

    /** The font the backend loads for "Sans 12". */
    private static function pangoFont(): \Gtk4\PangoFont
    {
        $font = self::pangoContext()->load_font(\Gtk4\PangoFontDescription::from_string('Sans 12'));
        \assert($font !== null, 'Sans is an alias family every font map lists');
        return $font;
    }

    /**
     * A text node the way GTK makes them: GtkSnapshot::append_layout() shapes a label's layout
     * into one - the only shaping this binding has, since pango_shape() and PangoItem are not
     * bound - and answers it as the snapshot's root when there is nothing else in it.
     */
    private static function textNode(): \Gtk4\GskTextNode
    {
        $snapshot = new \Gtk4\GtkSnapshot();
        $snapshot->append_layout(self::pin(new \Gtk4\GtkLabel('Hamburgefonstiv'))->get_layout(), self::rgba());
        $node = $snapshot->to_node();
        \assert($node instanceof \Gtk4\GskTextNode, 'one layout, one line, no decoration: a bare text node');
        return $node;
    }

    /**
     * The certificate GTlsCertificateTest parses, or null where GIO has no TLS backend to parse
     * it with ({@see ENVIRONMENTAL}).
     */
    private static function certificate(): ?\Gtk4\GTlsCertificate
    {
        try {
            return \Gtk4\GTlsCertificate::new_from_pem(GTlsCertificateTest::pem(), -1);
        } catch (\Gtk4\GError $e) {
            if (str_contains($e->getMessage(), 'TLS support is not available')) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * A standalone toplevel surface for the sweeps, on X11 only (ENVIRONMENTAL says why): the
     * sweeps call GdkToplevel's window-manager requests with invented arguments, which reach
     * nobody under Xvfb and a real desktop otherwise. On the Windows runner the first window
     * presented after them died with an access violation (VfuncTest::testDrawingArea,
     * 2026-09-11); the suite with only this class's sweeps excluded ran clean, and the cell that
     * kept begin_resize()/begin_move() but dropped focus(), set_decorated(), set_deletable(),
     * set_icon_list(), set_title(), set_startup_id() and inhibit_system_shortcuts() passed too,
     * so it is one of those acting on a surface GTK never mapped - not isolated further, since
     * each round costs the Windows matrix.
     */
    private static function toplevelSurface(): ?\Gtk4\GdkToplevelObject
    {
        if (getenv('GDK_BACKEND') !== 'x11') {
            return null;
        }
        $surface = \Gtk4\GdkSurface::new_toplevel(self::display());

        return $surface instanceof \Gtk4\GdkToplevelObject ? $surface : null;
    }

    /** A PHP subclass: the plainest concrete input-method context there is. */
    private static function inputMethodContext(): \Gtk4\WebKitInputMethodContext
    {
        return new class extends \Gtk4\WebKitInputMethodContext {
            // nothing overridden: the sweep wants the base class's own members
        };
    }

    /** The favicon database exists once favicons are switched on for the data manager. */
    private static function faviconDatabase(): ?\Gtk4\WebKitFaviconDatabase
    {
        $manager = self::webView()->get_network_session()->get_website_data_manager();
        $manager->set_favicons_enabled(true);
        return $manager->get_favicon_database();
    }

    /** The plainest render node: a red square. */
    private static function colorNode(): \Gtk4\GskColorNode
    {
        return new \Gtk4\GskColorNode(self::rgba(), self::rect());
    }

    /** @return list<array{float, \Gtk4\GdkRGBA}> two colour stops, red to blue */
    private static function stops(): array
    {
        return [[0.0, self::rgba()], [1.0, new \Gtk4\GdkRGBA('blue')]];
    }

    /** A closed triangle. */
    private static function path(): \Gtk4\GskPath
    {
        $builder = new \Gtk4\GskPathBuilder();
        $builder->move_to(0.0, 0.0);
        $builder->line_to(4.0, 0.0);
        $builder->line_to(4.0, 4.0);
        $builder->close();
        return $builder->to_path();
    }

    /**
     * A fresh application past `startup`. GTK refuses to take an application window before then
     * ("New application windows must be added after the GApplication::startup signal has been
     * emitted"), and register() is what emits it without entering run().
     *
     * The id has to be unique per instance, and cannot be the `null` every other application in
     * this file uses: registering exports the application on the session bus, an anonymous one
     * at /org/gtk/Application/anonymous, and a second anonymous registration in the same process
     * fails with "An object is already exported for the interface org.gtk.Application". A
     * per-instance id keeps every sweep row on its own application instead of sharing one.
     */
    private static function registeredApp(): \Gtk4\GtkApplication
    {
        /** @var int $n */
        static $n = 0;
        $app = self::pin(new \Gtk4\GtkApplication(
            sprintf('org.phpgtk4.tests.p%d.n%d', getmypid(), $n++),
            1 << 5,
        ));
        $app->register(null);
        return $app;
    }

    private static function display(): \Gtk4\GdkDisplay
    {
        $display = \Gtk4\GdkDisplay::get_default();
        assert($display instanceof \Gtk4\GdkDisplay);
        return $display;
    }

    /** A rectangle the way a widget produces one, for the snapshot APIs that need bounds. */
    private static function bounds(): \Gtk4\GrapheneRect
    {
        $button = new \Gtk4\GtkButton();
        $rect = $button->compute_bounds($button);
        assert($rect instanceof \Gtk4\GrapheneRect);
        return $rect;
    }

    private static function notebookPage(): \Gtk4\GtkNotebookPage
    {
        $notebook = self::pin(new \Gtk4\GtkNotebook());
        $child = new \Gtk4\GtkButton();
        $notebook->append_page($child, null);
        $page = $notebook->get_page($child);
        assert($page !== null);  // null only for a widget that is not a page of the notebook
        return $page;
    }

    /** The per-child state a layout manager keeps - one concrete class per manager. */
    private static function layoutChild(\Gtk4\GtkLayoutManager $manager): \Gtk4\GtkLayoutChild
    {
        $box = self::pin(new \Gtk4\GtkBox(\Gtk4\GtkOrientation::Horizontal, 0));
        $box->set_layout_manager($manager);
        $child = new \Gtk4\GtkButton();
        $box->append($child);
        return $manager->get_layout_child($child);
    }

    /** The section a stylesheet's `parsing-error` points at - CSS is the only way to get one. */
    private static function cssSection(): ?\Gtk4\GtkCssSection
    {
        $provider = self::pin(new \Gtk4\GtkCssProvider());
        $section = null;
        $provider->connect(
            'parsing-error',
            function (\Gtk4\GtkCssProvider $p, \Gtk4\GtkCssSection $s) use (&$section): void {
                $section ??= $s;
            },
        );
        $provider->load_from_string('button { color: ; }');
        return $section;
    }

    /** A list item, as the factory of a live GtkListView is handed one. */
    private static function listItem(): ?\Gtk4\GtkListItem
    {
        $item = null;
        $factory = new \Gtk4\GtkSignalListItemFactory();
        $factory->connect('setup', function (\Gtk4\GtkListItemFactory $f, \Gtk4\GtkListItem $i) use (&$item): void {
            $item ??= $i;
        });
        $view = new \Gtk4\GtkListView(new \Gtk4\GtkSingleSelection(new \Gtk4\GtkStringList(['a'])), $factory);
        $window = self::pin(new \Gtk4\GtkWindow());
        $window->set_child($view);
        $window->present();
        return $item;
    }

    /** A section header, as the header factory of a live GtkListView over a sectioned model gets one. */
    private static function listHeader(): ?\Gtk4\GtkListHeader
    {
        $header = null;
        $headers = new \Gtk4\GtkSignalListItemFactory();
        $headers->connect('setup', function (\Gtk4\GtkListItemFactory $f, \Gtk4\GtkListHeader $h) use (&$header): void {
            $header ??= $h;
        });
        $model = new \Gtk4\GtkSortListModel(new \Gtk4\GtkStringList(['a', 'b']));
        $model->set_section_sorter(new \Gtk4\GtkCustomSorter(static fn(): int => 0));
        $view = new \Gtk4\GtkListView(new \Gtk4\GtkSingleSelection($model), new \Gtk4\GtkSignalListItemFactory());
        $view->set_header_factory($headers);
        $window = self::pin(new \Gtk4\GtkWindow());
        $window->set_child($view);
        $window->present();
        return $header;
    }

    /** A row (row factory) or a cell (a column's factory) of a live GtkColumnView. */
    private static function columnViewPart(string $which): ?\Gtk4\GObject
    {
        $part = null;
        $factory = new \Gtk4\GtkSignalListItemFactory();
        $factory->connect('setup', function (\Gtk4\GtkListItemFactory $f, \Gtk4\GObject $o) use (&$part): void {
            $part ??= $o;
        });
        $view = new \Gtk4\GtkColumnView(new \Gtk4\GtkSingleSelection(new \Gtk4\GtkStringList(['a'])));
        if ($which === 'row') {
            $view->set_row_factory($factory);
            $view->append_column(new \Gtk4\GtkColumnViewColumn('a', new \Gtk4\GtkSignalListItemFactory()));
        } else {
            $view->append_column(new \Gtk4\GtkColumnViewColumn('a', $factory));
        }
        $window = self::pin(new \Gtk4\GtkWindow());
        $window->set_child($view);
        $window->present();
        return $part;
    }

    private static function treeListModel(): \Gtk4\GtkTreeListModel
    {
        return new \Gtk4\GtkTreeListModel(
            new \Gtk4\GtkStringList(['a', 'b']),
            false,
            false,
            static fn(): ?\Gtk4\GListModel => null,
        );
    }

    private static function paramSpec(): \Gtk4\GParamSpec
    {
        $w = new \Gtk4\GtkWindow();
        $spec = null;
        $w->connect('notify::title', function (\Gtk4\GObject $o, \Gtk4\GParamSpec $p) use (&$spec): void {
            $spec ??= $p;
        });
        $w->set_title('x');
        $w->destroy();
        assert($spec instanceof \Gtk4\GParamSpec);
        return $spec;
    }

    /**
     * A connection of its own to the session bus, or null without one. Not bus_get_sync()'s
     * singleton, which exits the process when it is closed; release() closes this one.
     */
    private static function dbusConnection(): ?\Gtk4\GDBusConnection
    {
        $address = getenv('DBUS_SESSION_BUS_ADDRESS');
        if (!is_string($address) || $address === '') {
            return null;
        }
        $flags = \Gtk4\GDBusConnectionFlags::AUTHENTICATION_CLIENT | \Gtk4\GDBusConnectionFlags::MESSAGE_BUS_CONNECTION;
        return self::pin(\Gtk4\GDBusConnection::new_for_address_sync($address, $flags));
    }

    /** A proxy for the bus daemon itself: the peer that is always there and answers at once. */
    private static function dbusProxy(): ?\Gtk4\GDBusProxy
    {
        $connection = self::dbusConnection();
        $flags = \Gtk4\GDBusProxyFlags::DO_NOT_LOAD_PROPERTIES | \Gtk4\GDBusProxyFlags::DO_NOT_CONNECT_SIGNALS;
        return $connection === null ? null : \Gtk4\GDBusProxy::new_sync(
            $connection,
            $flags,
            null,
            'org.freedesktop.DBus',
            '/org/freedesktop/DBus',
            'org.freedesktop.DBus',
        );
    }

    /**
     * An invocation not answered yet: dbusNode()'s Echo exported on one connection and called
     * asynchronously from a second, kept by the handler. Its caller waits until release() closes
     * both; the sweep's first acceptable return_*() is the answer, every later one is refused.
     */
    private static function dbusInvocation(): ?\Gtk4\GDBusMethodInvocation
    {
        $server = self::dbusConnection();
        $client = self::dbusConnection();
        if ($server === null || $client === null) {
            return null;
        }
        $info = self::dbusNode()->interfaces[0];
        $kept = null;
        $server->register_object('/org/phpgtk4/Sweep', $info, static function (
            \Gtk4\GDBusConnection $c,
            string $sender,
            string $path,
            string $interface,
            string $method,
            array $parameters,
            \Gtk4\GDBusMethodInvocation $invocation,
        ) use (&$kept): void {
            $kept = self::pin($invocation);   // release() answers it if no sweep did
        });
        $name = (string) $server->get_unique_name();
        $failed = null;
        $path = '/org/phpgtk4/Sweep';
        $client->call($name, $path, 'org.example.Sweep', 'Echo', ['sweep'], null, 0, -1, null, static function (
            ?object $source,
            \Gtk4\GAsyncResult $res,
        ) use (
            $client,
            &$failed
        ): void {
            try {
                $client->call_finish($res);
            } catch (\Gtk4\GError $e) {
                $failed ??= $e->getMessage();   // after release() too: the close ends the call
            }
        });
        self::pumpUntil("the sweep's Echo invocation", static function () use (&$kept, &$failed): bool {
            return $kept !== null || $failed !== null;   // by reference: an arrow fn copies them at null
        });
        if ($kept === null && $failed !== null) {
            self::$captureProblems[] = "the sweep's Echo call failed: $failed";
        }
        // the exported handler keeps $kept by reference, and the invocation keeps the connection
        // that keeps the handler: drop that edge (the owners list pins the invocation)
        $invocation = $kept;
        $kept = null;
        return $invocation;
    }

    /** One introspected interface with a method, a signal and a property, for the record sweeps. */
    private static function dbusNode(): \Gtk4\GDBusNodeInfo
    {
        return \Gtk4\GDBusNodeInfo::new_for_xml(
            '<node><interface name="org.example.Sweep">'
            . '<method name="Echo"><arg type="s" name="text" direction="in"/>'
            . '<arg type="s" name="out" direction="out"/></method>'
            . '<signal name="Ping"><arg type="s" name="what"/></signal>'
            . '<property name="Name" type="s" access="readwrite"/>'
            . '</interface></node>',
        );
    }
}
