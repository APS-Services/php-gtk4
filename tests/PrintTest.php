<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GLib;
use Gtk4\GtkPageOrientation;
use Gtk4\GtkPageSetup;
use Gtk4\GtkPaperSize;
use Gtk4\GtkPrintContext;
use Gtk4\GtkPrintDialog;
use Gtk4\GtkPrintOperation;
use Gtk4\GtkPrintOperationAction;
use Gtk4\GtkPrintOperationResult;
use Gtk4\GtkPrintPages;
use Gtk4\GtkPrintSettings;
use Gtk4\GtkPrintStatus;
use Gtk4\GtkUnit;

/**
 * The printing subsystem: settings, page setup and paper sizes as values, and GtkPrintOperation
 * driven to a PDF with ACTION_EXPORT - the one action that needs no dialog and no printer, so
 * the whole pipeline (begin-print, draw-page with its GtkPrintContext and cairo context,
 * end-print, done) runs headless. GtkPrintDialog is GTK 4.14's async dialog; only its state is
 * testable without a display server the user answers on.
 */
final class PrintTest extends GtkTestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/php-gtk4-print-' . getmypid() . '-' . uniqid() . '.pdf';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function testPaperSizes(): void
    {
        $a4 = new GtkPaperSize('iso_a4');
        self::assertSame('iso_a4', $a4->get_name());
        self::assertSame('A4', $a4->get_display_name());
        self::assertEqualsWithDelta(210.0, $a4->get_width(GtkUnit::Mm), 0.01);
        self::assertEqualsWithDelta(297.0, $a4->get_height(GtkUnit::Mm), 0.01);
        self::assertFalse($a4->is_custom());
        self::assertTrue($a4->is_equal(new GtkPaperSize('iso_a4')));
        self::assertFalse($a4->is_equal(new GtkPaperSize('na_letter')));

        // GTK answers NULL, without a complaint, for a dictionary that lacks the size: an answer
        self::assertNull(GtkPaperSize::new_from_gvariant(['Name' => 'iso_a4']));

        $custom = GtkPaperSize::new_custom('ticket', 'Ticket', 80.0, 200.0, GtkUnit::Mm);
        self::assertTrue($custom->is_custom());
        self::assertEqualsWithDelta(80.0, $custom->get_width(GtkUnit::Mm), 0.01);
        $custom->set_size(90.0, 200.0, GtkUnit::Mm);
        self::assertEqualsWithDelta(90.0, $custom->get_width(GtkUnit::Mm), 0.01);

        self::assertNotSame('', GtkPaperSize::get_default(), 'the locale has a default paper');
        self::assertSame(GtkPaperSize::get_default(), new GtkPaperSize(null)->get_name(), 'null means the default');
        $all = GtkPaperSize::get_paper_sizes(false);
        self::assertGreaterThan(10, count($all));
    }

    public function testPrintSettingsAreAValueBag(): void
    {
        $settings = new GtkPrintSettings();
        $settings->set_n_copies(3);
        self::assertSame(3, $settings->get_n_copies());
        $settings->set_orientation(GtkPageOrientation::Landscape);
        self::assertSame(GtkPageOrientation::Landscape, $settings->get_orientation());
        $settings->set_paper_size(new GtkPaperSize('iso_a5'));
        self::assertSame('iso_a5', $settings->get_paper_size()?->get_name());
        $settings->set('custom-key', 'custom value');
        self::assertSame('custom value', $settings->get('custom-key'));
        self::assertTrue($settings->has_key('custom-key'));
        self::assertNull($settings->get('no-such-key'));

        $settings->set_print_pages(GtkPrintPages::Ranges);
        $settings->set_page_ranges([[0, 1], [4, 4]]);
        self::assertSame([[0, 1], [4, 4]], $settings->get_page_ranges());
        self::assertSame(GtkPrintPages::Ranges, $settings->get_print_pages());
        try {
            $settings->set_page_ranges([[3, 1]]);
            self::fail('end before start');
        } catch (\ValueError $e) {
            self::assertStringContainsString('item 0 must run from a page number >= 0', $e->getMessage());
        }

        // round trip through a key file on disk
        $ini = sys_get_temp_dir() . '/php-gtk4-print-settings-' . getmypid() . '.ini';
        try {
            self::assertTrue($settings->to_file($ini));
            $again = GtkPrintSettings::new_from_file($ini);
            self::assertSame(3, $again->get_n_copies());
            self::assertSame('custom value', $again->get('custom-key'));
            self::assertSame([[0, 1], [4, 4]], $again->get_page_ranges());
        } finally {
            @unlink($ini);
        }
    }

    public function testPageSetup(): void
    {
        $setup = new GtkPageSetup();
        $setup->set_paper_size_and_default_margins(new GtkPaperSize('iso_a4'));
        $setup->set_orientation(GtkPageOrientation::Landscape);
        self::assertSame(GtkPageOrientation::Landscape, $setup->get_orientation());
        self::assertEqualsWithDelta(297.0, $setup->get_paper_width(GtkUnit::Mm), 0.01, 'landscape swaps them');
        $setup->set_left_margin(20.0, GtkUnit::Mm);
        self::assertEqualsWithDelta(20.0, $setup->get_left_margin(GtkUnit::Mm), 0.01);
        self::assertLessThan(
            $setup->get_paper_width(GtkUnit::Mm),
            $setup->get_page_width(GtkUnit::Mm),
            'the page is the paper minus the margins',
        );
        $copy = $setup->copy();
        self::assertNotSame($setup, $copy);
        self::assertSame(GtkPageOrientation::Landscape, $copy->get_orientation());
    }

    /**
     * GtkUnit::None is no unit to convert a length with: GTK warns "Unsupported unit" and goes on
     * in points, in a getter as in a setter. A print operation's unit is no
     * conversion but where its drawing happens, and there None is GTK's default (device pixels).
     */
    public function testALengthRefusesGtkUnitNone(): void
    {
        $setup = new GtkPageSetup();
        $paper = GtkPaperSize::new_custom('ticket', 'Ticket', 80.0, 200.0, GtkUnit::Mm);
        $settings = new GtkPrintSettings();
        $calls = [
            'GtkPageSetup::get_top_margin' => fn(): float => $setup->get_top_margin(GtkUnit::None),
            'GtkPageSetup::get_page_width' => fn(): float => $setup->get_page_width(GtkUnit::None),
            'GtkPageSetup::get_paper_height' => fn(): float => $setup->get_paper_height(GtkUnit::None),
            'GtkPageSetup::set_left_margin' => fn() => $setup->set_left_margin(1.0, GtkUnit::None),
            'GtkPaperSize::get_width' => fn(): float => $paper->get_width(GtkUnit::None),
            'GtkPaperSize::get_default_bottom_margin' => fn(): float
                => $paper->get_default_bottom_margin(GtkUnit::None),
            'GtkPaperSize::set_size' => fn() => $paper->set_size(1.0, 1.0, GtkUnit::None),
            'GtkPaperSize::new_custom' => fn(): GtkPaperSize
                => GtkPaperSize::new_custom('x', 'X', 1.0, 1.0, GtkUnit::None),
            'GtkPrintSettings::get_paper_width' => fn(): float => $settings->get_paper_width(GtkUnit::None),
            'GtkPrintSettings::set_length' => fn() => $settings->set_length('margin', 1.0, GtkUnit::None),
        ];
        foreach ($calls as $what => $call) {
            try {
                $call();
                self::fail("$what took GtkUnit::None");
            } catch (\ValueError $e) {
                self::assertStringContainsString('must not be GtkUnit::None', $e->getMessage(), $what);
            }
        }

        $operation = new GtkPrintOperation();
        $operation->set_unit(GtkUnit::Mm);
        $operation->set_unit(GtkUnit::None);
        self::assertSame(GtkUnit::None, $operation->unit);
    }

    public function testExportingAPdfRunsTheWholePipeline(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(2);
        $op->set_unit(GtkUnit::Points);
        $op->set_export_filename($this->file);
        $op->set_job_name('php-gtk4 test');
        $pages = [];
        $events = [];
        $op->connect('begin-print', function (
            GtkPrintOperation $o,
            GtkPrintContext $context,
        ) use (&$events): void {
            $events[] = 'begin';
            self::assertGreaterThan(0.0, $context->get_width());
            self::assertGreaterThan(0.0, $context->get_dpi_x());
        });
        $op->connect('draw-page', function (
            GtkPrintOperation $o,
            GtkPrintContext $context,
            int $page,
        ) use (&$pages): void {
            $pages[] = $page;
            $cr = $context->get_cairo_context();
            $cr->set_source_rgb(0.2, 0.4, 0.8);
            $cr->rectangle(10.0, 10.0, 100.0, 50.0 * ($page + 1));
            $cr->fill();
            self::assertSame($context->get_page_setup()->get_orientation(), GtkPageOrientation::Portrait);
        });
        $op->connect('end-print', function () use (&$events): void {
            $events[] = 'end';
        });
        $op->connect('done', function (GtkPrintOperation $o, GtkPrintOperationResult $result) use (&$events): void {
            $events[] = 'done:' . $result->name;
        });

        $result = $op->run(GtkPrintOperationAction::Export, null);
        self::assertSame(GtkPrintOperationResult::Apply, $result);
        self::assertSame([0, 1], $pages, 'both pages drawn, in order');
        self::assertSame(['begin', 'end', 'done:Apply'], $events);
        self::assertNotSame(GtkPrintStatus::Initial, $op->get_status(), 'the operation ran');
        self::assertNotSame('', $op->get_status_string());
        self::assertFileExists($this->file);
        self::assertStringStartsWith('%PDF', (string) file_get_contents($this->file, false, null, 0, 4));
        self::assertSame(2, $op->get_n_pages_to_print());
    }

    /** A page held back with set_defer_drawing() is finished later, from the main loop. */
    public function testADeferredPageIsFinishedLater(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(2);
        $op->set_export_filename($this->file);
        $finished = 0;
        $op->connect('draw-page', function (GtkPrintOperation $o) use (&$finished): void {
            $o->set_defer_drawing();
            GLib::idle_add(function () use ($o, &$finished): bool {
                $finished++;
                $o->draw_page_finish();
                return false;
            });
        });
        self::assertSame(GtkPrintOperationResult::Apply, $op->run(GtkPrintOperationAction::Export, null));
        self::assertSame(2, $finished);
        self::assertStringStartsWith('%PDF', (string) file_get_contents($this->file, false, null, 0, 4));
    }

    /** GTK keeps the deferred state private and draw_page_finish() checked none of it: a SIGSEGV. */
    public function testFinishingWithoutADeferredPageIsALogicError(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(1);
        $op->set_export_filename($this->file);
        $op->connect('draw-page', function (GtkPrintOperation $o): void {
            $this->expectLogic('no page is waiting', $o->draw_page_finish(...));
            $o->set_defer_drawing();
            $this->expectLogic('only from a draw-page handler', $o->set_defer_drawing(...));
            $o->draw_page_finish();
            // GTK is done with the page now: deferring it again would flag a page GTK never holds back
            $this->expectLogic('only from a draw-page handler', $o->set_defer_drawing(...));
        });
        $op->run(GtkPrintOperationAction::Export, null);
        $this->expectLogic('no page is waiting', $op->draw_page_finish(...));
        $this->expectLogic('only from a draw-page handler', $op->set_defer_drawing(...));
    }

    /**
     * A draw-page emitted from PHP is not GTK drawing a page: after an export run (whose status
     * stays GeneratingData) a deferral there would leave draw_page_finish() a print context GTK freed.
     */
    public function testADrawPageEmittedByHandCannotDefer(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(1);
        $op->set_export_filename($this->file);
        $context = null;
        $refused = [];
        $op->connect('draw-page', function (GtkPrintOperation $o, GtkPrintContext $c) use (&$context, &$refused): void {
            if ($context === null) {
                $context = $c;
                return;
            }
            try {
                $o->set_defer_drawing();
            } catch (\LogicException $e) {
                $refused[] = $e->getMessage();
            }
        });
        $op->run(GtkPrintOperationAction::Export, null);
        $op->emit('draw-page', $context, 0);
        self::assertCount(1, $refused);
        $this->expectLogic('no page is waiting', $op->draw_page_finish(...));
    }

    /**
     * A page handler that emits a draw-page itself still draws GTK's page: the emission it started
     * is told apart from GTK's by emit(), not by where it came from, so deferring afterwards works.
     */
    public function testAPageHandlerThatEmitsADrawPageCanStillDefer(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(1);
        $op->set_export_filename($this->file);
        $finished = 0;
        $op->connect('draw-page', function (
            GtkPrintOperation $o,
            GtkPrintContext $c,
            int $page,
        ) use (
            &$finished,
        ): void {
            if ($page === 99) {  // the emission below
                $this->expectLogic('only from a draw-page handler', $o->set_defer_drawing(...));
                return;
            }
            $o->emit('draw-page', $c, 99);
            $o->set_defer_drawing();
            GLib::idle_add(function () use ($o, &$finished): bool {
                $finished++;
                $o->draw_page_finish();
                return false;
            });
        });
        self::assertSame(GtkPrintOperationResult::Apply, $op->run(GtkPrintOperationAction::Export, null));
        self::assertSame(1, $finished);
    }

    /** Only a draw-page emission can hold its page back: in end-print there is no page to defer. */
    public function testDeferringFromAnotherSignalIsALogicError(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(1);
        $op->set_export_filename($this->file);
        $op->connect('draw-page', static fn() => null);
        $refused = null;
        $op->connect('end-print', function (GtkPrintOperation $o) use (&$refused): void {
            try {
                $o->set_defer_drawing();
            } catch (\LogicException $e) {
                $refused = $e->getMessage();
            }
        });
        $op->run(GtkPrintOperationAction::Export, null);
        self::assertIsString($refused);
        self::assertStringContainsString('only from a draw-page handler', $refused);
    }

    private function expectLogic(string $message, \Closure $call): void
    {
        try {
            $call();
            self::fail('no LogicException');
        } catch (\LogicException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testAnExportWithoutAFilenameIsAnError(): void
    {
        $op = new GtkPrintOperation();
        $op->set_n_pages(1);
        // GTK would only complain (a CRITICAL) and answer Error; the state is refused before that.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ACTION_EXPORT needs set_export_filename() first');
        $op->run(GtkPrintOperationAction::Export, null);
    }

    public function testThePrintDialogHoldsItsState(): void
    {
        $dialog = new GtkPrintDialog();
        $dialog->set_title('Print the thing');
        self::assertSame('Print the thing', $dialog->get_title());
        $dialog->set_accept_label('_Export');
        self::assertSame('_Export', $dialog->get_accept_label());
        $settings = new GtkPrintSettings();
        $settings->set_n_copies(2);
        $dialog->set_print_settings($settings);
        self::assertSame(2, $dialog->get_print_settings()?->get_n_copies());
        $setup = new GtkPageSetup();
        $dialog->set_page_setup($setup);
        self::assertSame($setup, $dialog->get_page_setup());
        $dialog->set_modal(false);
        self::assertFalse($dialog->get_modal());
    }
}
