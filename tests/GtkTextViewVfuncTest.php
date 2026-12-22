<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GtkBox;
use Gtk4\GtkOrientation;
use Gtk4\GtkSnapshot;
use Gtk4\GtkTextBuffer;
use Gtk4\GtkTextIter;
use Gtk4\GtkTextView;
use PhpGtk4\Tests\Subclass\RecordingTextView;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The GtkTextView class-struct slots. Most of them back a key-binding signal, which is how a
 * test reaches them without a keyboard: emit() runs the same action GTK runs for the key, so
 * the generated thunk hands it to PHP and parent:: chains back into GTK.
 */
final class GtkTextViewVfuncTest extends GtkTestCase
{
    public function testTheViewAsksPhpForItsBuffer(): void
    {
        $view = new RecordingTextView();

        self::assertTrue($view->createdBuffer, 'GTK routed create_buffer through the PHP override');
        self::assertInstanceOf(GtkTextBuffer::class, $view->get_buffer());
    }

    /** @return iterable<string, array{string, list<mixed>, string}> signal, arguments, recorded slot */
    public static function actionSignals(): iterable
    {
        yield 'backspace'          => ['backspace', [], 'backspace'];
        yield 'copy-clipboard'     => ['copy-clipboard', [], 'copy_clipboard'];
        yield 'cut-clipboard'      => ['cut-clipboard', [], 'cut_clipboard'];
        yield 'paste-clipboard'    => ['paste-clipboard', [], 'paste_clipboard'];
        yield 'insert-emoji'       => ['insert-emoji', [], 'insert_emoji'];
        yield 'set-anchor'         => ['set-anchor', [], 'set_anchor'];
        yield 'toggle-overwrite'   => ['toggle-overwrite', [], 'toggle_overwrite'];
        yield 'move-cursor'        => ['move-cursor', [1, 1, false], 'move_cursor(1,1)'];
        yield 'delete-from-cursor' => ['delete-from-cursor', [0, 1], 'delete_from_cursor(0,1)'];
        yield 'insert-at-cursor'   => ['insert-at-cursor', ['xy'], 'insert_at_cursor(xy)'];
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('actionSignals')]
    public function testActionSignalReachesItsSlot(string $signal, array $arguments, string $recorded): void
    {
        $view = new RecordingTextView();
        $view->get_buffer()->set_text('hello world');
        if ($signal === 'insert-emoji') {
            $window = $this->window();   // emit() refuses it on an unrealized view
            $window->set_child($view);
            $window->present();
        }
        $view->calls = [];

        $view->emit($signal, ...$arguments);

        self::assertSame([$recorded], $view->calls);
    }

    public function testExtendSelectionReachesItsSlot(): void
    {
        $view = new RecordingTextView();
        $buffer = $view->get_buffer();
        $buffer->set_text('hello world');
        $view->calls = [];

        $start = $buffer->get_start_iter();
        $view->emit('extend-selection', 0, $start, $start, $buffer->get_end_iter());

        self::assertSame(['extend_selection'], $view->calls);
    }

    /** The slot answers through $start and $end, which it is handed for that. */
    public function testExtendSelectionAnswersTheRange(): void
    {
        $view = new class extends GtkTextView {
            public function vfunc_extend_selection(
                int $granularity,
                GtkTextIter $location,
                GtkTextIter $start,
                GtkTextIter $end,
            ): bool {
                $start->set_offset(2);
                $end->set_offset(7);
                return false;   // so the emission goes on to the handler below
            }
        };
        $buffer = $view->get_buffer();
        $buffer->set_text('hello world');
        $range = [];
        $view->connect_after('extend-selection', static function (
            GtkTextView $view,
            int $granularity,
            GtkTextIter $location,
            GtkTextIter $start,
            GtkTextIter $end,
        ) use (&$range): bool {
            $range = [$start->get_offset(), $end->get_offset()];
            return false;
        });

        $start = $buffer->get_start_iter();
        $view->emit('extend-selection', 0, $start, $start, $start);

        self::assertSame([2, 7], $range);
    }

    /** GTK leaves both ends uninitialised for a double click, so neither may be read as it comes. */
    public function testExtendSelectionStartsFromTheLocation(): void
    {
        $view = new class extends GtkTextView {
            /** @var list<list<int>> */
            public array $given = [];

            public function vfunc_extend_selection(
                int $granularity,
                GtkTextIter $location,
                GtkTextIter $start,
                GtkTextIter $end,
            ): bool {
                $this->given[] = [$start->get_offset(), $end->get_offset()];
                return true;
            }
        };
        $buffer = $view->get_buffer();
        $buffer->set_text('hello world');
        $view->connect('extend-selection', static function (
            GtkTextView $view,
            int $granularity,
            GtkTextIter $location,
            GtkTextIter $start,
            GtkTextIter $end,
        ) use (&$given): bool {
            $given = [$start->get_offset(), $end->get_offset()];
            $start->set_offset(8);
            return false;
        });

        $view->emit('extend-selection', 0, $buffer->get_iter_at_offset(3), $buffer->get_end_iter(), $buffer->get_end_iter());

        self::assertSame([3, 3], $given);
        self::assertSame([[3, 3]], $view->given);
    }

    public function testSnapshotLayerReachesItsSlotWhileTheViewPaints(): void
    {
        $view = new RecordingTextView();
        $view->get_buffer()->set_text('hello world');

        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $box->append($view);
        $window = $this->window();
        $window->set_child($box);
        $window->present();
        $box->allocate(120, 80);          // a snapshot without an allocation is a GTK warning
        $view->calls = [];

        $box->snapshot_child($view, new GtkSnapshot());

        self::assertContains('snapshot_layer', $view->calls, 'GTK offered PHP each text layer');
    }
}
