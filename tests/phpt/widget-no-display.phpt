--TEST--
Without a display, building a widget or opening a dialog is an \Error instead of a crash inside GTK
--EXTENSIONS--
gtk4
--ENV--
GDK_BACKEND=x11
DISPLAY=
WAYLAND_DISPLAY=
--FILE--
<?php
use Gtk4\GdkContentFormats;
use Gtk4\GdkDisplay;
use Gtk4\Gtk;
use Gtk4\GtkAlertDialog;
use Gtk4\GtkBuilder;
use Gtk4\GtkButton;
use Gtk4\GtkFileDialog;
use Gtk4\GtkPrintOperation;
use Gtk4\GtkPrintOperationAction;
use Gtk4\GtkStringList;
use Gtk4\GtkTooltip;
use Gtk4\GtkUriLauncher;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

final class Square extends GtkWidget
{
}

const NO_DISPLAY = ": no display - build widgets once Gtk4\\Gtk::init() returned true, or from a GtkApplication's startup or activate";

function attempt(string $what, callable $call): void
{
    try {
        $call();
        echo "$what: done\n";
    } catch (Error $e) {
        $m = $e->getMessage();
        echo "$what: ", $e::class, ' ', str_ends_with($m, NO_DISPLAY) ? substr($m, 0, -strlen(NO_DISPLAY)) . ': no display' : $m, "\n";
    }
}

try {
    new GtkWindow();
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
attempt('display before init', fn() => GdkDisplay::open(':12345'));
var_dump(Gtk::init());
attempt('constructor', fn() => new GtkWindow());
attempt('static constructor', fn() => GtkButton::new_with_label('x'));
attempt('PHP subclass', fn() => new Square());
attempt('builder', fn() => (new GtkBuilder())->add_from_string('<interface><object class="GtkLabel"/></interface>'));
attempt('builder file', fn() => (new GtkBuilder())->add_from_file(__FILE__));
attempt('alert dialog', fn() => (new GtkAlertDialog())->show(null));
attempt('file dialog', fn() => (new GtkFileDialog())->open(null, null, fn() => null));
attempt('uri launcher', fn() => (new GtkUriLauncher('https://example.org'))->launch(null, null, fn() => null));
attempt('content formats', fn() => (new GdkContentFormats(['text/plain']))->union_serialize_mime_types());
attempt('inspector', fn() => GtkWindow::set_interactive_debugging(true));
attempt('print', fn() => (new GtkPrintOperation())->run(GtkPrintOperationAction::Print, null));
attempt('tooltip', fn() => new GtkTooltip());   // builds its window while it is constructed

// every widget class `new` can build: none may get past the check
$swept = 0;
$missed = [];
foreach ((new ReflectionExtension('gtk4'))->getClassNames() as $class) {
    $r = new ReflectionClass($class);
    $ctor = $r->getConstructor();
    if (!$r->isSubclassOf(GtkWidget::class) || !$r->isInstantiable() || $ctor?->getNumberOfRequiredParameters()) {
        continue;
    }
    $swept++;
    try {
        new $class();
        $missed[] = $class;
    } catch (Error $e) {
        if (!str_ends_with($e->getMessage(), NO_DISPLAY)) {
            $missed[] = "$class: " . $e->getMessage();
        }
    }
}
var_dump($swept > 40, $missed);

// every other class `new` can build: none may crash inside GTK (one that needs the display refuses,
// like the tooltip above, and WebKit's settings and context in a WebKit build). In a WebKit build,
// the first one that starts JavaScriptCore notes on stderr that it takes over a signal handler (%A).
$others = 0;
foreach ((new ReflectionExtension('gtk4'))->getClassNames() as $class) {
    $r = new ReflectionClass($class);
    if (!$r->isInstantiable() || $r->isEnum() || $r->isSubclassOf(GtkWidget::class) || $class === GtkWidget::class
        || $r->getConstructor()?->getNumberOfRequiredParameters()) {
        continue;
    }
    $others++;
    try {
        new $class();
    } catch (Error) {
    }
}
var_dump($others > 100);

// what needs no display still works
echo (new GtkStringList(['a', 'b']))->get_n_items(), "\n";
var_dump(GdkDisplay::open(':12345'));
$pdf = tempnam(sys_get_temp_dir(), 'phpt');
$op = new GtkPrintOperation();
$op->set_n_pages(1);
$op->connect('draw-page', fn() => null);
$op->set_export_filename($pdf);
var_dump($op->run(GtkPrintOperationAction::Export, null), filesize($pdf) > 0);
unlink($pdf);
?>
--EXPECTF--
GtkWindow::__construct(): no display - build widgets once Gtk4\Gtk::init() returned true, or from a GtkApplication's startup or activate
display before init: Error GdkDisplay::open(): GTK is not initialised - call Gtk4\Gtk::init() first
bool(false)
constructor: Error GtkWindow::__construct(): no display
static constructor: Error GtkButton::new_with_label(): no display
PHP subclass: Error GtkWidget::__construct(): no display
builder: Error GtkBuilder::add_from_string(): no display
builder file: Error GtkBuilder::add_from_file(): no display
alert dialog: Error GtkAlertDialog::show(): no display
file dialog: Error GtkFileDialog::open(): no display
uri launcher: Error GtkUriLauncher::launch(): no display
content formats: Error GdkContentFormats::union_serialize_mime_types(): no display
inspector: Error GtkWindow::set_interactive_debugging(): no display
print: Error GtkPrintOperation::run(): no display
tooltip: Error GtkTooltip::__construct(): no display
bool(true)
array(0) {
}
%Abool(true)
2
NULL
enum(Gtk4\GtkPrintOperationResult::Apply)
bool(true)
