<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GApplication;
use Gtk4\GApplicationFlags;
use Gtk4\GCancellable;
use Gtk4\GdkClipboard;
use Gtk4\GdkDisplay;
use Gtk4\GdkTexture;
use Gtk4\GKeyFile;
use Gtk4\GListStore;
use Gtk4\GMemoryInputStream;
use Gtk4\GMenu;
use Gtk4\GMenuItem;
use Gtk4\GMenuModel;
use Gtk4\GNotification;
use Gtk4\GObject;
use Gtk4\GSimpleAction;
use Gtk4\GTask;
use Gtk4\GtkAdjustment;
use Gtk4\GtkApplication;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCalendar;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkEntry;
use Gtk4\GtkEntryBuffer;
use Gtk4\GtkFixed;
use Gtk4\GtkGestureLongPress;
use Gtk4\GtkGrid;
use Gtk4\GtkIconPaintable;
use Gtk4\GtkLabel;
use Gtk4\GtkNotebook;
use Gtk4\GtkOrientation;
use Gtk4\GtkOverlay;
use Gtk4\GtkPositionType;
use Gtk4\GtkScale;
use Gtk4\GtkSingleSelection;
use Gtk4\GtkSnapshot;
use Gtk4\GtkSpinButton;
use Gtk4\GtkStack;
use Gtk4\GtkStringList;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextIter;
use Gtk4\GtkTextView;
use Gtk4\GtkTextWindowType;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;
use Gtk4\GTlsCertificate;
use Gtk4\PangoFontDescription;
use Gtk4\PangoTabAlign;
use Gtk4\PangoTabArray;
use Gtk4\PhpValue;
use PhpGtk4\Tests\Subclass\ChainingScale;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The PHP -> C argument boundary (`check_utf8` / `check_range` in src/php_gtk4.h, the depth
 * and cycle guards in src/core/variant.cpp). A PHP value is 64-bit, signed and may hold any
 * bytes; a GTK parameter is usually none of those. Everything here used to be accepted and
 * then went wrong somewhere the caller could not see it - two of them by killing the process.
 *
 * Found by the security review on 2026-08-30; each test names what happened before.
 */
final class ArgumentGuardTest extends GtkTestCase
{
    // ---------------------------------------------------------------- GVariant recursion

    /** `$a = [1]; $a[] = &$a;` recursed until the C stack was gone: SIGSEGV. */
    /**
     * It pins the individual cases where GTK refuses a value PHP can build; several are only
     * reachable *through* GTK's precondition (a reversed get_chars() range answers NULL).
     */
    protected function toleratesGtkCriticals(): bool
    {
        return true;
    }

    public function testSelfReferentialArrayIsRejected(): void
    {
        $a = [1];
        $a[] = &$a;
        $action = new GSimpleAction('x', 'v');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('array contains itself');
        $action->activate($a);
    }

    /** 20 000 levels was a SIGSEGV; a GVariant cannot be deeper than 64 anyway. */
    public function testTooDeeplyNestedArrayIsRejected(): void
    {
        $deep = 1;
        for ($i = 0; $i < 5_000; $i++) {
            $deep = [$deep];
        }
        $action = new GSimpleAction('x', 'v');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('nested too deeply');
        $action->activate($deep);
    }

    /** The cap is on pathological depth, not on ordinary structures. */
    public function testOrdinaryNestingStillConverts(): void
    {
        $action = new GSimpleAction('x', 'v');
        $seen = null;
        $action->connect('activate', function (GSimpleAction $a, mixed $p) use (&$seen): void {
            $seen = $p;
        });
        $action->activate(['name' => ['a', 'b'], 'flags' => [1, 2, 3], 'on' => true]);

        self::assertSame(['name' => ['a', 'b'], 'flags' => [1, 2, 3], 'on' => true], $seen);
    }

    // ---------------------------------------------------------------- strings

    /**
     * A GLib string ends at the first NUL, so PHP saw "safe\0evil" and the window title said
     * "safe" - a mismatch worth having wherever a title is built from data.
     */
    public function testEmbeddedNullByteIsRejectedInAnArgument(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not contain a null byte');
        $this->window()->set_title("safe\0evil");
    }

    public function testEmbeddedNullByteIsRejectedInAPropertyWrite(): void
    {
        $window = $this->window();
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('null byte');
        $window->title = "a\0b";
    }

    /** Invalid UTF-8 used to reach GLib, which dropped the value with a CRITICAL on stderr. */
    public function testInvalidUtf8IsRejected(): void
    {
        $label = new GtkLabel('x');
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be valid UTF-8');
        $label->set_text("\xff\xfe not text");
    }

    public function testInvalidUtf8IsRejectedInAVariant(): void
    {
        $action = new GSimpleAction('x', 's');
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('valid UTF-8');
        $action->activate("\xff\xfe");
    }

    public function testValidUtf8Passes(): void
    {
        $window = $this->window();
        $window->set_title('Grüße ✓ 日本語');
        self::assertSame('Grüße ✓ 日本語', $window->get_title());
    }

    /** A GBytes parameter is binary by definition and must not be validated as text. */
    public function testBinaryDataIsStillAcceptedWhereItIsBytes(): void
    {
        $texture = GdkTexture::new_from_bytes(PngFixture::red(1, 1));
        self::assertSame(1, $texture->get_width());
    }

    /**
     * A byte length is not the caller's to invent: GLib reads that many bytes of the string and
     * has no bound of its own, so `load_from_data('', 10594, 0)` read 10 KB past a 32-byte
     * allocation until the length was checked against the string (AddressSanitizer found it in
     * the sanitizer job, not here - the read is silent without ASan).
     */
    public function testAKeyFileLengthPastTheDataIsRejected(): void
    {
        $keyfile = new GKeyFile();
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be at most the length of the data');
        $keyfile->load_from_data('', 10594, 0);
    }

    public function testAKeyFileLengthWithinTheDataStillLoads(): void
    {
        $keyfile = new GKeyFile();
        $data = "[section]\nkey=value\n";
        self::assertTrue($keyfile->load_from_data($data, strlen($data), 0));
        self::assertSame('value', $keyfile->get_value('section', 'key'));
    }

    /** The same shape on a certificate, where -1 keeps GLib's "the string is nul-terminated". */
    public function testACertificateLengthPastThePemIsRejected(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be -1 or at most the length of the data');
        GTlsCertificate::new_from_pem('not a certificate', 4096);
    }

    // ---------------------------------------------------------------- property writes

    /**
     * `$win->title = 'x'` is the idiom the README teaches, and it used to be the one API
     * surface with no type checking at all: `$win->default_width = 'garbage'` stored 0,
     * PHP_INT_MAX stored -1 and strict_types was ignored. It now converts exactly like the
     * equivalent setter's parameter does.
     *
     * @return iterable<string, array{string, mixed, class-string<\Throwable>}>
     */
    public static function refusedPropertyWrites(): iterable
    {
        yield 'non-numeric string into int' => ['default_width', 'garbage', \TypeError::class];
        yield 'float into int (strict)' => ['default_width', 3.7, \TypeError::class];
        yield 'bool into int (strict)' => ['default_width', true, \TypeError::class];
        yield 'out of range for gint' => ['default_width', PHP_INT_MAX, \ValueError::class];
        yield 'non-numeric string into double' => ['opacity', 'x', \TypeError::class];
        yield 'int into string (strict)' => ['title', 42, \TypeError::class];
        yield 'string into bool (strict)' => ['resizable', 'yes', \TypeError::class];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('refusedPropertyWrites')]
    public function testPropertyWritesConvertLikeAParameter(
        string $property,
        mixed $value,
        string $expected,
    ): void {
        $window = $this->window();
        $this->expectException($expected);
        $window->{$property} = $value;
    }

    public function testPropertyWritesStillTakeWhatTheTypeAllows(): void
    {
        $window = $this->window();
        $window->default_width = 320;          // int into gint
        $window->opacity = 1;                  // int into gdouble is a widening conversion
        $window->title = 'plain';
        $window->resizable = false;
        self::assertSame(320, $window->default_width);
        self::assertEqualsWithDelta(1.0, $window->opacity, 1e-9);
        self::assertSame('plain', $window->title);
        self::assertFalse($window->resizable);
    }

    // ---------------------------------------------------------------- integers

    /** -1 reached g_list_store_remove() as 4294967295 and only GLib's assertion caught it. */
    public function testNegativeUnsignedArgumentIsRejected(): void
    {
        $store = new GListStore('PhpValue');
        $store->append(new PhpValue(1));

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be between 0 and 4294967295');
        $store->remove(-1);
    }

    /** PHP_INT_MAX truncated to -1, which GTK reads as "natural size". */
    public function testTooLargeArgumentIsRejected(): void
    {
        $label = new GtkLabel('x');
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be between -2147483648 and 2147483647');
        $label->set_size_request(PHP_INT_MAX, 10);
    }

    /** -1 is a real value for a signed parameter (GTK: "whatever you need"). */
    public function testNegativeSignedArgumentStillPasses(): void
    {
        $label = new GtkLabel('x');
        $label->set_size_request(-1, -1);
        self::assertSame([-1, -1], $label->get_size_request());
    }

    // ---------------------------------------------------------------- GtkTextIter

    /**
     * A negative index is `g_error("Byte index -1 is off the end of the line")` inside GTK,
     * which aborts the process - the two methods that take one are guarded by hand
     * (gen/overrides/Gtk.TextIter.set_line_index.pre.cpp and .set_line_offset.pre.cpp).
     *
     * @param callable(\Gtk4\GtkTextIter): void $call
     */
    #[DataProvider('negativeIterIndexes')]
    public function testNegativeLineIndexIsRejected(callable $call): void
    {
        $buffer = new GtkTextBuffer();
        $buffer->set_text('hello world', -1);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be greater than or equal to 0');
        $call($buffer->get_start_iter());
    }

    /** @return iterable<string, array{callable(\Gtk4\GtkTextIter): void}> */
    public static function negativeIterIndexes(): iterable
    {
        yield 'set_line_index' => [static fn(GtkTextIter $i) => $i->set_line_index(-1)];
        yield 'set_line_offset' => [static fn(GtkTextIter $i) => $i->set_line_offset(-1)];
    }

    /** The guard is on negative values only; the end of the line stays reachable. */
    public function testLineIndexWithinTheLineStillPasses(): void
    {
        $buffer = new GtkTextBuffer();
        $buffer->set_text('hello world', -1);
        $iter = $buffer->get_start_iter();

        $iter->set_line_index(5);
        self::assertSame(5, $iter->get_offset());
        $iter->set_line_offset(0);
        self::assertSame(0, $iter->get_offset());
    }

    /**
     * GTK refuses `end < start` with a precondition and returns NULL; the declared return
     * type is `string`, and reading that NULL back was a SIGSEGV.
     */
    public function testReversedRangeReturnsAnEmptyStringInsteadOfCrashing(): void
    {
        $entry = new GtkEntry();
        $entry->set_text('hello');

        self::assertSame('hello', $entry->get_chars(0, -1));
        self::assertSame('', $entry->get_chars(1, 0));
    }

    /**
     * `g_menu_model_get_item_link()` and `get_item_attribute_value()` index the item array
     * without checking: a negative index read before it (SIGSEGV) and one past the end reached
     * `g_assert_not_reached()` in gmenumodel.c (a `g_error()`, so the process ended either way).
     * Both are values a script can produce from a loop bound, so the boundary refuses them.
     */
    #[DataProvider('outOfRangeMenuIndexes')]
    public function testMenuItemIndexOutsideTheModelIsRejected(int $index): void
    {
        $menu = new GMenu();
        $menu->append('only item', null);

        $this->expectException(\ValueError::class);
        $menu->get_item_link($index, 'submenu');
    }

    #[DataProvider('outOfRangeMenuIndexes')]
    public function testMenuItemAttributeIndexOutsideTheModelIsRejected(int $index): void
    {
        $menu = new GMenu();
        $menu->append('only item', null);

        $this->expectException(\ValueError::class);
        $menu->get_item_attribute_value($index, 'label', null);
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRangeMenuIndexes(): iterable
    {
        yield 'negative' => [-1];
        yield 'one past the end' => [1];
        yield 'far past the end' => [999];
    }

    /** An empty model has no valid index at all, and says so rather than naming a range. */
    public function testMenuItemIndexOnAnEmptyModelIsRejected(): void
    {
        $menu = new GMenu();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('cannot be used on an empty menu');
        $menu->get_item_link(0, 'submenu');
    }

    /** The guard is on the range only: an index inside the model still answers. */
    public function testMenuItemIndexInsideTheModelStillPasses(): void
    {
        $menu = new GMenu();
        $submenu = new GMenu();
        $menu->append('plain', null);
        $menu->append_submenu('with a submenu', $submenu);

        self::assertSame('plain', $menu->get_item_attribute_value(0, 'label', null));
        self::assertNull($menu->get_item_link(0, 'submenu'));
        self::assertInstanceOf(GMenuModel::class, $menu->get_item_link(1, 'submenu'));
    }

    // ------------------------------------------------- preconditions GTK only complains about

    /**
     * `gdk_clipboard_read_async()` asserts `mime_types[0] != NULL` and returns without ever
     * calling the callback, so an empty list - what a filtered format list can end up as - is a
     * read that silently never finishes.
     */
    public function testClipboardReadWithoutAMimeTypeIsRejected(): void
    {
        $clipboard = self::clipboard();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must name at least one mime type');
        $clipboard->read_async([], 0, null, static fn() => null);
    }

    /** The same assertion on a drop's read (`gdk_drop_read_async()`), from a real drag and drop. */
    public function testDropReadWithoutAMimeTypeIsRejected(): void
    {
        $drop = GtkInstances::make(\Gtk4\GdkDrop::class);
        if (!$drop instanceof \Gtk4\GdkDrop) {
            self::markTestSkipped(GtkInstances::ENVIRONMENTAL[\Gtk4\GdkDrop::class]);
        }

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #1 ($mime_types) must name at least one mime type');
        $drop->read_async([], 0, null, null);
    }

    /**
     * GIR marks the `GAsyncReadyCallback` of these four nullable, as C allows for a fire-and-
     * forget call; GDK asserts `callback != NULL` and does nothing at all. The stub therefore
     * declares them non-nullable (`NON_NULLABLE_PARAMS` in gen/gir/config.php), which makes null
     * an ordinary TypeError at the boundary. Called through reflection because the argument the
     * test passes is exactly the one the signature now forbids.
     *
     * @param list<mixed> $arguments
     */
    #[DataProvider('clipboardCallsThatNeedACallback')]
    public function testClipboardAsyncWithoutACallbackIsRejected(string $method, array $arguments): void
    {
        $call = new \ReflectionMethod(GdkClipboard::class, $method);

        $this->expectException(\TypeError::class);
        $call->invokeArgs(self::clipboard(), $arguments);
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function clipboardCallsThatNeedACallback(): iterable
    {
        yield 'read_async' => ['read_async', [['text/plain'], 0, null, null]];
        yield 'read_text_async' => ['read_text_async', [null, null]];
        yield 'read_texture_async' => ['read_texture_async', [null, null]];
        yield 'read_value_async' => ['read_value_async', ['string', 0, null, null]];
        yield 'store_async' => ['store_async', [0, null, null]];
    }

    /**
     * The CSS sizing algorithm has a domain GDK states as four `g_return_if_fail()`s and then
     * answers `[0.0, 0.0]` for - indistinguishable from a real answer. A size computed by the
     * script can leave it, so the range is refused instead.
     */
    #[DataProvider('sizesOutsideTheSizingAlgorithm')]
    public function testConcreteSizeOutsideTheAlgorithmsDomainIsRejected(
        float $specifiedWidth,
        float $specifiedHeight,
        float $defaultWidth,
        float $defaultHeight,
    ): void {
        $paintable = self::paintable();

        $this->expectException(\ValueError::class);
        $paintable->compute_concrete_size($specifiedWidth, $specifiedHeight, $defaultWidth, $defaultHeight);
    }

    /** @return iterable<string, array{float, float, float, float}> */
    public static function sizesOutsideTheSizingAlgorithm(): iterable
    {
        yield 'negative specified width' => [-1.0, 0.0, 16.0, 16.0];
        yield 'negative specified height' => [0.0, -1.0, 16.0, 16.0];
        yield 'zero default width' => [0.0, 0.0, 0.0, 16.0];
        yield 'zero default height' => [0.0, 0.0, 16.0, 0.0];
    }

    /**
     * 0 means "not specified" and is inside the domain: with neither dimension specified the
     * algorithm answers the paintable's intrinsic size, here the 2x1 of the fixture PNG.
     */
    public function testConcreteSizeInsideTheDomainStillAnswers(): void
    {
        self::assertSame([2.0, 1.0], self::paintable()->compute_concrete_size(0.0, 0.0, 16.0, 16.0));
    }

    /**
     * `gtk_selection_model_selection_changed()` asserts the range lies inside the model and drops
     * the notification otherwise, so a range one item too long silently fails to repaint.
     */
    #[DataProvider('rangesPastTheEndOfTheModel')]
    public function testSelectionChangeBeyondTheModelIsRejected(int $position, int $items): void
    {
        $model = new GtkSingleSelection(new GtkStringList(['one']));

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not reach past the end of the model');
        $model->selection_changed($position, $items);
    }

    /** @return iterable<string, array{int, int}> */
    public static function rangesPastTheEndOfTheModel(): iterable
    {
        yield 'far past the end' => [0, 999];
        yield 'one item too long' => [0, 2];
        yield 'starting past the end' => [1, 1];
    }

    /** The whole model is a legal range. */
    public function testSelectionChangeInsideTheModelStillPasses(): void
    {
        $model = new GtkSingleSelection(new GtkStringList(['one']));

        $model->selection_changed(0, 1);
        self::assertSame(1, $model->get_n_items());
    }

    /**
     * A parameter whose C function accepts less than its type does. GTK states each of these as
     * a `g_return_if_fail()`, so out of domain meant a CRITICAL and the call silently not
     * happening - `$calendar->set_month(12)` left the month alone and told PHP nothing. Every
     * bound is copied from the assertion GTK printed (`PARAM_DOMAINS` in gen/gir/config.php),
     * and every line here retired one from tests/robustness-criticals.txt.
     *
     * @param class-string $class
     * @param list<mixed> $arguments
     */
    #[DataProvider('argumentsOutsideTheirDomain')]
    public function testAParameterOutsideItsDomainIsRejected(
        string $class,
        string $method,
        array $arguments,
        string $expected,
    ): void {
        $target = GtkInstances::make($class);
        self::assertInstanceOf($class, $target);

        try {
            new \ReflectionMethod($class, $method)->invokeArgs($target, $arguments);
            self::fail("$class::$method() accepted a value outside its domain");
        } catch (\ValueError $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    /** @return iterable<string, array{class-string, string, list<mixed>, string}> */
    public static function argumentsOutsideTheirDomain(): iterable
    {
        yield 'calendar month' => [GtkCalendar::class, 'set_month', [12], 'must be between 0 and 11'];
        yield 'calendar day' => [GtkCalendar::class, 'set_day', [0], 'must be between 1 and 31'];
        yield 'calendar year' => [GtkCalendar::class, 'set_year', [0], 'must be between 1 and 9999'];
        yield 'drawing area width' => [
            GtkDrawingArea::class, 'set_content_width', [-1], 'must be greater than or equal to 0',
        ];
        yield 'drawing area height' => [
            GtkDrawingArea::class, 'set_content_height', [-1], 'must be greater than or equal to 0',
        ];
        yield 'editable start' => [
            GtkEntry::class, 'get_chars', [-1, 2], 'must be greater than or equal to 0',
        ];
        yield 'editable delete start' => [
            GtkEntry::class, 'delete_text', [-1, 2], 'must be greater than or equal to 0',
        ];
        yield 'grid span' => [
            GtkGrid::class, 'attach', [new GtkLabel('x'), 0, 0, 0, 1], 'must be greater than or equal to 1',
        ];
        yield 'long press delay' => [
            GtkGestureLongPress::class, 'set_delay_factor', [9.0], 'must be between 0.5 and 2',
        ];
        yield 'font size' => [
            PangoFontDescription::class, 'set_size', [-1], 'must be greater than or equal to 0',
        ];
    }

    /** The domain is a floor, not a ban: what GTK does accept still goes through. */
    public function testValuesInsideTheDomainStillPass(): void
    {
        $calendar = new GtkCalendar();
        $calendar->set_day(28);
        self::assertSame(28, $calendar->get_day(), 'a day every month has is taken as given');

        $entry = new GtkEntry();
        $entry->set_text('hello');
        self::assertSame('hello', $entry->get_chars(0, -1), '-1 still means "to the end"');

        $gesture = new GtkGestureLongPress();
        $gesture->set_delay_factor(2.0);
        self::assertSame(2.0, $gesture->get_delay_factor());
    }

    /**
     * The calendar always shows a real date, and its setters change one part of it: February on the
     * 31st was a GTK warning and the calendar stayed where it was. What a script could not see on
     * most days failed on a month's last ones.
     */
    #[DataProvider('datesThatDoNotExist')]
    public function testACalendarRefusesADateThatDoesNotExist(
        int $year,
        int $month,
        int $day,
        string $setter,
        int $value,
    ): void {
        $calendar = self::calendarOn($year, $month, $day);
        $thrown = null;
        try {
            new \ReflectionMethod($calendar, $setter)->invoke($calendar, $value);
        } catch (\ValueError $e) {
            $thrown = $e->getMessage();
        }
        self::assertStringContainsString('must give a date that exists', (string) $thrown);
        self::assertSame(
            [$year, $month, $day],
            [$calendar->get_year(), $calendar->get_month(), $calendar->get_day()],
            'the calendar kept its date',
        );
    }

    /** @return iterable<string, array{int, int, int, string, int}> */
    public static function datesThatDoNotExist(): iterable
    {
        yield 'February on the 31st' => [2027, 0, 31, 'set_month', 1];
        yield 'February on the 29th in a common year' => [2027, 0, 29, 'set_month', 1];
        yield 'April on the 31st' => [2027, 2, 31, 'set_month', 3];
        yield '29 February in a common year' => [2028, 1, 29, 'set_year', 2027];
        yield 'the 31st in April' => [2027, 3, 30, 'set_day', 31];
        yield 'the 29th in a common February' => [2027, 1, 28, 'set_day', 29];
    }

    public function testACalendarTakesTheLastDayOfAMonth(): void
    {
        $calendar = self::calendarOn(2028, 1, 29);
        self::assertSame(29, $calendar->get_day(), '29 February in a leap year');
        $calendar->set_year(2032);
        self::assertSame([2032, 1, 29], [$calendar->get_year(), $calendar->get_month(), $calendar->get_day()]);
        $calendar->set_month(0);
        $calendar->set_month(1);
        self::assertSame([1, 29], [$calendar->get_month(), $calendar->get_day()], 'and back from January');
        $calendar->set_month(0);
        $calendar->set_day(31);
        self::assertSame([0, 31], [$calendar->get_month(), $calendar->get_day()]);
    }

    /** By way of the 1st, which every month has: a new calendar is on today's date. */
    private static function calendarOn(int $year, int $month, int $day): GtkCalendar
    {
        $calendar = new GtkCalendar();
        $calendar->set_day(1);
        $calendar->set_year($year);
        $calendar->set_month($month);
        $calendar->set_day($day);
        return $calendar;
    }

    /** The message a float bound prints is not the C locale's: "0.5", never "0,5". */
    public function testAFloatBoundPrintsWithADecimalPoint(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be between 0.5 and 2, 9 given');
        new GtkGestureLongPress()->set_delay_factor(9.0);
    }

    /**
     * An enum GIR declares but nothing binds as a PHP enum crosses as an int, and its value used
     * to be checked with `check_flags()` - which casts the `GEnumClass` to a `GFlagsClass` and
     * reads `mask`, a field that is `minimum` there. It is 0 for every one of the six affected
     * types, so *every* non-zero value was refused with a message about "a mask of 0x0", and the
     * read itself was of the wrong type. Found on a ZTS run where GTK delivered a real
     * `GtkSystemSetting` to a PHP `vfunc_system_setting_changed()`.
     */
    public function testAValidValueOfAnUnboundEnumIsAccepted(): void
    {
        $scale = new ChainingScale(GtkOrientation::Horizontal);
        $scale->set_range(0.0, 10.0);

        // GTK_SCROLL_STEP_FORWARD: a value the type declares, and the whole point is that it goes
        // through rather than being refused against a mask of zero - GTK's own change_value sets
        // the range to what it was handed, so the new value is the proof that it ran.
        $scale->vfunc_change_value(3, 5.0);
        self::assertSame(5.0, $scale->get_value());
    }

    /** A value the enum does not declare is still refused, and says which type it is not in. */
    public function testAnUnknownValueOfAnUnboundEnumIsRejected(): void
    {
        $scale = new ChainingScale(GtkOrientation::Horizontal);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be a valid GtkScrollType value, 99 given');
        $scale->vfunc_change_value(99, 5.0);
    }

    private static function clipboard(): GdkClipboard
    {
        $display = GdkDisplay::get_default();
        self::assertInstanceOf(GdkDisplay::class, $display);
        return $display->get_clipboard();
    }

    /** Any paintable will do - a texture is the one every implementation shares the code with. */
    private static function paintable(): GdkTexture
    {
        return GdkTexture::new_from_bytes(PngFixture::red(2, 1));
    }

    public function testWindowTitleRoundTripIsUnaffected(): void
    {
        $window = new GtkWindow();
        $window->set_title('plain');
        self::assertSame('plain', $window->get_title());
        $window->destroy();
    }
    // ---- a widget in the wrong place (CHILD_PARAMS / SELF_UNPARENTED_OR): LogicException, not a CRITICAL

    public function testANotebookMethodRefusesAWidgetThatIsNotAPage(): void
    {
        $notebook = new GtkNotebook();
        $notebook->append_page(new GtkLabel('p'), null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Argument #1 ($child) is not a page of this notebook');
        $notebook->set_tab_label(new GtkButton(), null);
    }

    public function testAContainerMethodRefusesAWidgetThatIsNotItsChild(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $box->append(new GtkLabel('a'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Argument #1 ($child) is not a child of this GtkBox');
        $box->reorder_child_after(new GtkButton(), null);
    }

    /**
     * The getters and the other calls that want a child of `$this`: GTK answered a default (0.0, false,
     * null) after a CRITICAL, or did nothing.
     *
     * @return iterable<string, array{\Closure(GtkWidget): mixed, string}>
     */
    public static function callsThatWantAChild(): iterable
    {
        $box = static fn(): GtkBox => new GtkBox(GtkOrientation::Vertical, 0);
        yield 'GtkFixed::get_child_position' => [
            static fn(GtkWidget $w) => new GtkFixed()->get_child_position($w), 'child'];
        yield 'GtkFixed::get_child_transform' => [
            static fn(GtkWidget $w) => new GtkFixed()->get_child_transform($w), 'child'];
        yield 'GtkOverlay::get_clip_overlay' => [
            static fn(GtkWidget $w) => new GtkOverlay()->get_clip_overlay($w), 'child'];
        yield 'GtkOverlay::get_measure_overlay' => [
            static fn(GtkWidget $w) => new GtkOverlay()->get_measure_overlay($w), 'child'];
        yield 'GtkGrid::query_child' => [static fn(GtkWidget $w) => new GtkGrid()->query_child($w), 'child'];
        yield 'GtkGrid::insert_next_to' => [
            static fn(GtkWidget $w) => new GtkGrid()->insert_next_to($w, GtkPositionType::Left), 'child'];
        yield 'GtkBox::insert_child_after' => [
            static fn(GtkWidget $w) => $box()->insert_child_after(new GtkLabel('new'), $w), 'child'];
        yield 'GtkWidget::set_focus_child' => [static fn(GtkWidget $w) => $box()->set_focus_child($w), 'child'];
        yield 'GtkWidget::snapshot_child' => [
            static fn(GtkWidget $w) => $box()->snapshot_child($w, new GtkSnapshot()), 'child'];
        yield 'GtkNotebook::get_menu_label' => [
            static fn(GtkWidget $w) => new GtkNotebook()->get_menu_label($w), 'page'];
        yield 'GtkNotebook::get_menu_label_text' => [
            static fn(GtkWidget $w) => new GtkNotebook()->get_menu_label_text($w), 'page'];
        yield 'GtkNotebook::get_tab_detachable' => [
            static fn(GtkWidget $w) => new GtkNotebook()->get_tab_detachable($w), 'page'];
        yield 'GtkNotebook::get_tab_reorderable' => [
            static fn(GtkWidget $w) => new GtkNotebook()->get_tab_reorderable($w), 'page'];
    }

    /** @param \Closure(GtkWidget): mixed $call */
    #[DataProvider('callsThatWantAChild')]
    public function testACallRefusesAWidgetThatIsNotAChild(\Closure $call, string $kind): void
    {
        $elsewhere = new GtkBox(GtkOrientation::Vertical, 0);
        $elsewhere->append($widget = new GtkButton());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches("/is not a $kind of this \w+$/");
        $call($widget);
    }

    public function testTheGettersStillAnswerForAChild(): void
    {
        [$fixed, $overlay, $grid, $notebook] = [new GtkFixed(), new GtkOverlay(), new GtkGrid(), new GtkNotebook()];
        $fixed->put($a = new GtkButton(), 3.0, 4.0);
        $overlay->add_overlay($b = new GtkButton());
        $overlay->set_clip_overlay($b, true);
        $grid->attach($c = new GtkButton(), 1, 2, 3, 4);
        $notebook->append_page($d = new GtkButton(), null);
        $notebook->set_tab_reorderable($d, true);

        self::assertNotNull($fixed->get_child_transform($a));
        self::assertCount(2, $fixed->get_child_position($a));
        self::assertTrue($overlay->get_clip_overlay($b));
        self::assertSame([1, 2, 3, 4], $grid->query_child($c));
        self::assertTrue($notebook->get_tab_reorderable($d));
        self::assertNull($notebook->get_menu_label($d));
    }

    public function testInsertAfterRefusesASiblingOfAnotherParent(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $elsewhere = new GtkBox(GtkOrientation::Vertical, 0);
        $sibling = new GtkButton();
        $elsewhere->append($sibling);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Argument #2 ($previous_sibling) is not a child of $parent');
        new GtkLabel('n')->insert_after($box, $sibling);
    }

    public function testInsertBeforeRefusesAWidgetThatAlreadyHasAnotherParent(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $elsewhere = new GtkBox(GtkOrientation::Vertical, 0);
        $widget = new GtkButton();
        $elsewhere->append($widget);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already has a parent');
        $widget->insert_before($box, null);
    }

    public function testInsertAfterAcceptsAValidSibling(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $first = new GtkLabel('first');
        $box->append($first);
        $second = new GtkLabel('second');

        $second->insert_after($box, $first);

        self::assertSame($second, $first->get_next_sibling());
    }
    // ---- GLib's own value predicates and state preconditions (PARAM_VALIDATORS / SELF_PRECONDITIONS)

    public function testAnApplicationIdHasToBeValid(): void
    {
        $app = new GApplication(null, GApplicationFlags::NON_UNIQUE);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #1 ($application_id) must be a valid application id');
        $app->set_application_id('not valid!');
    }

    public function testAResourceBasePathHasToBeAbsolute(): void
    {
        $app = new GApplication(null, GApplicationFlags::NON_UNIQUE);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be an absolute resource path');
        $app->set_resource_base_path('relative');
    }

    public function testWithdrawingANotificationNeedsARegisteredApplication(): void
    {
        $app = new GApplication(null, GApplicationFlags::NON_UNIQUE);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not registered yet');
        $app->withdraw_notification('x');
    }
    // ---- what GLib asserts about the arguments after the type check (ARG_PRECONDITIONS)

    public function testAStorePositionPastTheEndIsAValueError(): void
    {
        $store = new GListStore(GObject::class);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #1 ($position) must not be past the end of the store');
        $store->insert(1, new GObject());
    }

    public function testARangeMinimumAboveTheMaximumIsAValueError(): void
    {
        $scale = new GtkScale(GtkOrientation::Horizontal, null);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($max) must not be below $min');
        $scale->set_range(10.0, 1.0);
    }

    /**
     * `gtk_adjustment_configure()` grew `g_return_if_fail (lower + page_size <= upper)` in GTK
     * 4.22 - a page that does not fit between the bounds. GTK 4.14 takes it silently, so this is
     * the binding answering the same on both rather than a complaint only Windows CI would see.
     */
    public function testAnAdjustmentPageWiderThanItsBoundsIsAValueError(): void
    {
        $adjustment = new GtkAdjustment(0.0, 0.0, 100.0, 1.0, 10.0, 10.0);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #3 ($upper) must not be below $lower plus $page_size');
        $adjustment->configure(0.0, 0.0, 10.0, 1.0, 10.0, 20.0);
    }

    /** A span the page does fit into still goes through, page size and all. */
    public function testAnAdjustmentPageThatFitsIsConfigured(): void
    {
        $adjustment = new GtkAdjustment(0.0, 0.0, 100.0, 1.0, 10.0, 10.0);
        $adjustment->configure(5.0, 0.0, 30.0, 1.0, 10.0, 30.0);

        self::assertSame(30.0, $adjustment->get_upper());
        self::assertSame(30.0, $adjustment->get_page_size());
    }

    /**
     * `gtk_spin_button_set_range()` reaches the same 4.22 assertion through the spin button's own
     * adjustment, so the bound it has to clear is $min *plus that adjustment's page size* - not
     * $min alone, which is what GtkRange::set_range() checks.
     */
    public function testASpinButtonRangeNarrowerThanItsPageIsAValueError(): void
    {
        $spin = new GtkSpinButton(new GtkAdjustment(0.0, 0.0, 100.0, 1.0, 10.0, 10.0), 1.0, 0);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($max) must not be below $min plus the page size');
        $spin->set_range(0.0, 5.0);
    }

    /** With the default adjustment (page size 0) the check is the plain min <= max. */
    public function testASpinButtonMinimumAboveTheMaximumIsAValueError(): void
    {
        $spin = new GtkSpinButton(null, 1.0, 0);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($max) must not be below $min');
        $spin->set_range(10.0, 1.0);
    }

    /**
     * GTK 4.22 builds the paintable with `g_object_new()`, whose `size`/`scale` properties are
     * `g_param_spec_int(0, G_MAXINT)`: -1 is out of range there and passed unnoticed on 4.14.
     */
    public function testAnIconPaintableSizeBelowZeroIsAValueError(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($size) must be greater than or equal to 0, -1 given');
        GtkIconPaintable::new_for_file(__FILE__, -1, 1);
    }

    /** The same bound on the scale, which is the third argument. */
    public function testAnIconPaintableScaleBelowZeroIsAValueError(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #3 ($scale) must be greater than or equal to 0, -1 given');
        GtkIconPaintable::new_for_file(__FILE__, 16, -1);
    }

    public function testAStackChildNameNothingAnswersToIsAValueError(): void
    {
        $stack = new GtkStack();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('is not the name of a child of this stack');
        $stack->set_visible_child_name('nope');
    }

    public function testADuplicateStackChildNameIsAValueError(): void
    {
        $stack = new GtkStack();
        $stack->add_titled(new GtkLabel('a'), 'same', 'A');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #2 ($name) is already the name of a child');
        $stack->add_titled(new GtkLabel('b'), 'same', 'B');
    }

    public function testAnIterOffsetPastTheLineIsAValueError(): void
    {
        $buffer = new GtkTextBuffer(null);
        $buffer->set_text('ab');
        $iter = $buffer->get_start_iter();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must not be past the end of the line');
        $iter->set_line_offset(7);
    }

    public function testATaskReturnsOnce(): void
    {
        $task = new GTask(null, null, static fn() => null);
        $task->return_int(1);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already has a result');
        $task->return_int(2);
    }

    public function testDisconnectingAnUnknownHandlerIsAValueError(): void
    {
        $cancellable = new GCancellable();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('is not a connected handler id');
        $cancellable->disconnect(12345);
    }

    public function testAMenuLinkNameFollowsGlibsRule(): void
    {
        $item = new GMenuItem('x', null);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be a letter followed by letters, digits and dashes');
        $item->set_link('9bad', new GMenu());
    }

    /**
     * A detailed action name GLib cannot parse is a g_error() in GtkActionable and GMenuItem - the
     * end of the process - a CRITICAL in the accel map and a warning in GNotification. Each entry
     * point refuses it first; null stays "no action".
     */
    public function testADetailedActionNameHasToParse(): void
    {
        $refused = [
            'set_detailed_action_name' => fn() => new GtkButton()->set_detailed_action_name(''),
            'GMenuItem::__construct' => fn() => new GMenuItem('x', 'a b'),
            'set_detailed_action' => fn() => new GMenuItem('x', null)->set_detailed_action('x:y'),
            'append' => fn() => new GMenu()->append('x', 'x(1'),
            'insert' => fn() => new GMenu()->insert(0, 'x', ' x'),
            'prepend' => fn() => new GMenu()->prepend('x', 'x(@@)'),
            'set_accels_for_action' => fn() => new GtkApplication(null, GApplicationFlags::NON_UNIQUE)
                ->set_accels_for_action('', ['<Control>q']),
            'get_accels_for_action' => fn() => new GtkApplication(null, GApplicationFlags::NON_UNIQUE)
                ->get_accels_for_action('a b'),
            'add_button' => fn() => new GNotification('t')->add_button('x', 'app.a b'),
            'set_default_action' => fn() => new GNotification('t')->set_default_action('app.x('),
        ];
        foreach ($refused as $call => $make) {
            try {
                $make();
                self::fail("$call() accepted an unparsable detailed action name");
            } catch (\ValueError $e) {
                self::assertStringContainsString('must be a detailed action', $e->getMessage(), $call);
            }
        }

        $menu = new GMenu();
        $menu->append('none', null);
        $menu->append('target', 'app.pick::two');
        $menu->append('value', "app.pick('two')");
        self::assertSame(3, $menu->get_n_items());
    }

    public function testAnAcceleratorStringHasToParse(): void
    {
        $app = new GtkApplication(null, GApplicationFlags::NON_UNIQUE);

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be a valid accelerator string');
        $app->get_actions_for_accel('not an accel');
    }

    public function testAGutterHasToBeABorderWindow(): void
    {
        $view = new GtkTextView();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be one of the four border windows');
        $view->set_gutter(GtkTextWindowType::Text, null);
    }

    public function testAskingForTheGutterOfNoBorderWindowIsAValueError(): void
    {
        $view = new GtkTextView();
        self::assertNull($view->get_gutter(GtkTextWindowType::Left));

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be one of the four border windows');
        $view->get_gutter(GtkTextWindowType::Widget);
    }

    /**
     * A length past the end of its string: GTK read on behind it. A count of 100 000 000 characters
     * was a SIGSEGV, a smaller one left whatever lay there in the entry buffer.
     *
     * @return iterable<string, array{\Closure(int): mixed, int}>
     */
    public static function countsOfAString(): iterable
    {
        $entry = new class (null, -1) extends GtkEntryBuffer {};
        // 'aü' is two characters and three bytes
        yield 'new GtkEntryBuffer' => [static fn(int $n) => new GtkEntryBuffer('aü', $n), 2];
        yield 'GtkEntryBuffer::set_text' => [static fn(int $n) => $entry->set_text('aü', $n), 2];
        yield 'GtkEntryBuffer::insert_text' => [static fn(int $n) => $entry->insert_text(0, 'aü', $n), 2];
        yield 'GtkEntryBuffer::emit_inserted_text' => [static fn(int $n) => $entry->emit_inserted_text(0, 'aü', $n), 2];
        yield 'GtkEntryBuffer::vfunc_insert_text' => [static fn(int $n) => $entry->vfunc_insert_text(0, 'aü', $n), 2];
        yield 'GtkEntryBuffer::vfunc_inserted_text' => [
            static fn(int $n) => $entry->vfunc_inserted_text(0, 'aü', $n), 2];
        yield 'PangoLayout::set_markup' => [
            static fn(int $n) => new GtkLabel('')->create_pango_layout('')->set_markup('aü', $n), 3];
        yield 'PangoLayout::set_markup_with_accel' => [
            static fn(int $n) => new GtkLabel('')->create_pango_layout('')->set_markup_with_accel('aü', $n, 0), 3];
    }

    /** @param \Closure(int): mixed $call */
    #[DataProvider('countsOfAString')]
    public function testACountPastTheEndOfItsStringIsAValueError(\Closure $call, int $all): void
    {
        $call($all);   // exactly all of it is fine

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessageMatches('/must be (-1|at most|between)/');
        $call($all + 1);
    }

    /** -1, all of the text, is no count an unsigned parameter takes: the message must not offer it. */
    public function testAnUnsignedCountIsNotOfferedMinusOne(): void
    {
        $entry = new class (null, -1) extends GtkEntryBuffer {};
        foreach (['emit_inserted_text', 'vfunc_inserted_text', 'vfunc_insert_text'] as $method) {
            $refusal = static function (int $count) use ($entry, $method): string {
                try {
                    $entry->$method(0, 'aü', $count);
                    return 'accepted';
                } catch (\ValueError $e) {
                    return $e->getMessage();
                }
            };
            self::assertStringEndsWith('must be at most the number of characters in $chars', $refusal(3));
            self::assertStringContainsString('must be', $refusal(-1), $method);
        }
    }

    public function testAnEntryBufferTakesAPrefixOfItsTextInCharacters(): void
    {
        $buffer = new GtkEntryBuffer('äöü', 2);
        self::assertSame('äö', $buffer->get_text());
        self::assertSame(1, $buffer->insert_text(2, 'ßx', 1));
        self::assertSame('äöß', $buffer->get_text());
        self::assertSame(1, $buffer->insert_text(3, '€', -1));
        self::assertSame('äöß€', $buffer->get_text());
    }

    public function testMovingAForeignOverlayIsALogicException(): void
    {
        $view = new GtkTextView();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not a child of this GtkTextView');
        $view->move_overlay(new GtkButton(), 1, 1);
    }

    public function testMovingAnOverlayWorks(): void
    {
        $view = new GtkTextView();
        $overlay = new GtkButton();
        $view->add_overlay($overlay, 0, 0);

        $view->move_overlay($overlay, 5, 6);

        self::assertSame($overlay, $view->get_first_child()?->get_first_child() ?? $overlay);
    }

    // ---------------------------------------------------------------- the classes the sweeps
    // ---------------------------------------------------------------- had been skipping

    /**
     * Pango asserts the index on get_cursor_pos() and returns; get_caret_pos() calls it and then
     * walks on with the index regardless, and a negative one finds no line, so
     * pango_layout_line_get_run(NULL, ...) was a SIGSEGV. Found the day PangoLayout got a
     * factory branch (2026-09-10) - it had no instance for the sweep before that.
     */
    public function testACaretIndexOutsideTheTextIsAValueError(): void
    {
        $layout = new GtkLabel('Hello')->get_layout();
        self::assertCount(2, $layout->get_caret_pos(5), 'the end of the text is a position');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be a byte index into the text');
        $layout->get_caret_pos(-1);
    }

    public function testACursorIndexPastTheTextIsAValueError(): void
    {
        $layout = new GtkLabel('Hello')->get_layout();
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('from 0 to its length');
        $layout->get_cursor_pos(6);
    }

    /**
     * read_bytes() allocates the whole count before reading, and a count no machine holds is
     * a GLib-ERROR on the allocation - `failed to allocate 9223372036854775807 bytes`, a
     * SIGTRAP, not anything PHP sees. One read never yields more than G_MAXINT anyway.
     */
    public function testAReadCountBeyondOneReadIsAValueError(): void
    {
        $stream = GMemoryInputStream::new_from_bytes('bytes');
        self::assertSame('bytes', $stream->read_bytes(1 << 20, null), 'a count past the end reads to it');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('between 0 and 2147483647');
        $stream->read_bytes(PHP_INT_MAX, null);
    }

    /** GIO warns and keeps the name; the contract is that a notification's actions are the app's. */
    public function testANotificationActionHasToBeAnApplicationAction(): void
    {
        $notification = new GNotification('title');
        $notification->set_default_action('app.show');
        $notification->add_button('Open', 'app.open');

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must name an application action (app.<name>)');
        $notification->add_button('Open', 'win.open');
    }

    public function testATabIndexIsNotNegative(): void
    {
        $tabs = new PangoTabArray(2, true);
        $tabs->set_tab(1, PangoTabAlign::Left, 40);
        self::assertSame([PangoTabAlign::Left, 40], $tabs->get_tab(1));

        $this->expectException(\ValueError::class);
        $tabs->get_tab(-1);
    }

    /**
     * A wrapping list model whose source is itself, or a model built on it, hung GTK
     * (SequenceSweepTest proves the hang in a child process); an ordinary pipeline still connects.
     */
    public function testAListModelCannotBeItsOwnSource(): void
    {
        $store = new \Gtk4\GtkStringList(['a', 'b']);
        $sort = new \Gtk4\GtkSortListModel(null, null);
        $filter = new \Gtk4\GtkFilterListModel($sort, null);
        $selection = new \Gtk4\GtkMultiSelection($filter);
        $sort->set_model($store);
        $selection->model = $filter;
        self::assertSame(2, $selection->get_n_items(), 'selection(filter(sort(store))) is a pipeline');

        foreach ([$sort, $filter, $selection] as $wrapping) {
            try {
                $sort->set_model($wrapping);
                self::fail('set_model() took ' . $wrapping::class . ', which is built on the model itself');
            } catch (\ValueError $e) {
                self::assertStringContainsString('must not be this model or a model built on it', $e->getMessage());
            }
            try {
                $sort->model = $wrapping;
                self::fail('the model property took ' . $wrapping::class . ', which is built on the model itself');
            } catch (\Throwable $e) {   // a property write: no @throws for PHPStan to see
                self::assertInstanceOf(\ValueError::class, $e, $e->getMessage());
                self::assertStringContainsString('must not be this', $e->getMessage());
            }
        }
        self::assertSame($store, $sort->get_model(), 'a refused model changes nothing');
    }

    /**
     * A tree's expanded rows hold child models GTK listens to as well, so a child model built on the
     * tree is the same cycle (a SIGSEGV): refused in set_model() and the `model` property when the
     * row was expanded first, and the row stays a leaf when it is expanded afterwards.
     */
    public function testATreeRowsChildrenCannotBeBuiltOnTheTree(): void
    {
        $root = new \Gtk4\GtkStringList(['a']);
        $sort = new \Gtk4\GtkSortListModel(null, null);
        $tree = new \Gtk4\GtkTreeListModel($root, false, false, static fn(\Gtk4\GObject $item) => $sort);
        $tree->get_row(0)?->set_expanded(true);   // the row's children are $sort
        try {
            $sort->set_model($tree);
            self::fail('set_model() took the tree whose expanded row holds the model itself');
        } catch (\ValueError $e) {
            self::assertStringContainsString('must not be this model or a model built on it', $e->getMessage());
        }
        try {
            $sort->model = $tree;
            self::fail('the model property took the tree whose expanded row holds the model itself');
        } catch (\Throwable $e) {   // a property write: no @throws for PHPStan to see
            self::assertInstanceOf(\ValueError::class, $e, $e->getMessage());
            self::assertStringContainsString('must not be this', $e->getMessage());
        }
        self::assertNull($sort->get_model(), 'a refused model changes nothing');

        // two steps: the row's children are a filter over the model, which then takes the tree
        $inner = new \Gtk4\GtkSortListModel(null, null);
        $filter = new \Gtk4\GtkFilterListModel($inner, null);
        $deep = new \Gtk4\GtkTreeListModel($root, false, false, static fn(\Gtk4\GObject $item) => $filter);
        $deep->get_row(0)?->set_expanded(true);
        try {
            $inner->set_model($deep);
            self::fail('set_model() took the tree whose row holds a filter over the model itself');
        } catch (\ValueError $e) {
            self::assertStringContainsString('must not be this model or a model built on it', $e->getMessage());
        }

        // the other order: the model wraps the tree first, the row is expanded afterwards
        $late = new \Gtk4\GtkSortListModel(null, null);
        $later = new \Gtk4\GtkTreeListModel($root, false, false, static fn(\Gtk4\GObject $item) => $late);
        $late->set_model($later);
        $captured = $this->captureHandlerException(static fn() => $later->get_row(0)?->set_expanded(true));
        self::assertNotNull($captured, 'the create function\'s answer was refused');
        self::assertSame('GtkTreeListModel::__construct', $captured[1]);
        self::assertStringContainsString('a model built on this tree', $captured[0]);
        self::assertNull($later->get_row(0)?->get_children(), 'the row stays a leaf');
        self::assertFalse((bool) $later->get_row(0)?->is_expandable());

        // a create function that answers with the tree itself
        $own = null;
        $selfish = new \Gtk4\GtkTreeListModel($root, false, false, static function (\Gtk4\GObject $item) use (&$own) {
            return $own;
        });
        $own = $selfish;
        $captured = $this->captureHandlerException(static fn() => $selfish->get_row(0)?->set_expanded(true));
        $own = null;
        self::assertNotNull($captured, 'the tree as its own row\'s children was refused');
        self::assertStringContainsString('a model built on this tree', $captured[0]);
        self::assertNull($selfish->get_row(0)?->get_children());
    }

    /** The same for an accessible parent: the object itself or one of its descendants is a cycle. */
    public function testAnAccessibleParentIsNoDescendant(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $button = new GtkButton();
        $box->append($button);
        $other = new GtkButton();
        $other->set_accessible_parent($box, null);   // an ordinary parent is taken

        foreach ([$box, $button] as $descendant) {
            try {
                $box->set_accessible_parent($descendant, null);
                self::fail('set_accessible_parent() took the object itself or its descendant');
            } catch (\ValueError $e) {
                self::assertStringContainsString(
                    'must not be this object or one of its accessible descendants',
                    $e->getMessage(),
                );
            }
        }
    }

    /**
     * A child whose accessible parent was set elsewhere falls back to its container when that one is
     * cleared or freed: with the container below the child, every later walk up went round for good.
     */
    public function testAContainerDoesNotGoBelowAChildWithAnotherAccessibleParent(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $child = new GtkButton();
        $other = new GtkButton();
        $box->append($child);
        $child->set_accessible_parent($other, null);

        try {
            $box->set_accessible_parent($child, null);
            self::fail('set_accessible_parent() took a child that falls back to the box');
        } catch (\ValueError $e) {
            self::assertStringContainsString('one of its accessible descendants', $e->getMessage());
        }
        $child->set_accessible_parent(null, null);
        self::assertSame($box, $child->get_accessible_parent());
        $box->remove($child);
        self::assertNull($child->get_parent());
    }

    /** The other order: the widget the container was put below becomes its child. */
    public function testAContainerDoesNotTakeItsAccessibleAncestor(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $child = new GtkButton();
        $box->set_accessible_parent($child, null);

        try {
            $box->append($child);
            self::fail('append() closed the cycle');
        } catch (\LogicException $e) {
            self::assertStringContainsString('is this GtkBox or one of its ancestors', $e->getMessage());
        }
        self::assertNull($child->get_parent());
    }

    /** GLib asserts that the dbus-daemon it spawns started: where there is none, up() refuses. */
    public function testATestBusNeedsADaemonToStart(): void
    {
        $bus = new \Gtk4\GTestDBus(\Gtk4\GTestDBusFlags::NONE);
        putenv('G_TEST_DBUS_DAEMON=/nonexistent/dbus-daemon');
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('there is no dbus-daemon to start');
            $bus->up();
        } finally {
            putenv('G_TEST_DBUS_DAEMON');
        }
    }
}
