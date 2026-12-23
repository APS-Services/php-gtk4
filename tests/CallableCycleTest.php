<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCallbackAction;
use Gtk4\GtkCustomFilter;
use Gtk4\GtkDrawingArea;
use Gtk4\GtkListBox;
use Gtk4\GtkOrientation;
use Gtk4\GtkWidget;

/**
 * A callable that captures the object it is installed on closes a cycle through C: handle ->
 * GObject -> signal closure or Callback -> callable -> handle. Zend saw only the last edge, so
 * the pair leaked until request shutdown once the script dropped it (issue 102). The handle's
 * get_gc now reports the callables its GObject keeps (teardown_callables_of()).
 */
final class CallableCycleTest extends GtkTestCase
{
    /** A signal handler: the usual shape, `$button->connect('clicked', fn () => $button->...)`. */
    public function testASignalHandlerThatCapturesItsObjectIsCollected(): void
    {
        $button = new GtkButton();
        $button->connect('clicked', static function () use ($button): void {
            $button->set_label('clicked');
        });
        $gone = \WeakReference::create($button);
        unset($button);
        self::assertNotNull($gone->get(), 'the cycle keeps it alive until a collection');

        gc_collect_cycles();

        self::assertNull($gone->get());
    }

    public function testADrawFuncThatCapturesItsAreaIsCollected(): void
    {
        $area = new GtkDrawingArea();
        $area->set_draw_func(static function () use ($area): void {
            $area->get_content_width();
        });
        $gone = \WeakReference::create($area);
        unset($area);

        gc_collect_cycles();

        self::assertNull($gone->get());
    }

    /** A callback handed to the constructor, which can only capture its object by reference. */
    public function testAFilterWhoseMatchFuncCapturesItIsCollected(): void
    {
        $filter = null;
        $filter = new GtkCustomFilter(static function () use (&$filter): bool {
            return $filter !== null;
        });
        $gone = \WeakReference::create($filter);
        unset($filter);

        gc_collect_cycles();

        self::assertNull($gone->get());
    }

    public function testACallbackActionThatCapturesItselfIsCollected(): void
    {
        $action = null;
        $action = new GtkCallbackAction(static function (GtkWidget $widget, mixed $args) use (&$action): bool {
            return $action !== null;
        });
        $gone = \WeakReference::create($action);
        unset($action);

        gc_collect_cycles();

        self::assertNull($gone->get());
    }

    /**
     * A widget's dispose emits `destroy`. For a pair the collector frees, the handler is garbage
     * like the widget: it is disconnected first and does not run, so it cannot store away what
     * the collector is about to free (a use after free, found in review).
     */
    public function testADestroyHandlerOfACollectedWidgetDoesNotRun(): void
    {
        $ran = 0;
        $kept = null;
        $button = new GtkButton();
        $button->connect('destroy', static function () use ($button, &$ran, &$kept): void {
            $ran++;
            $kept = $button;
        });
        $gone = \WeakReference::create($button);
        unset($button);

        gc_collect_cycles();

        self::assertNull($gone->get());
        self::assertSame(0, $ran);
        self::assertNull($kept);
    }

    /**
     * The same when the collector frees the parent first: the child handle that holds it as owner
     * (get_first_child()) goes with it, and its own `destroy` handler, garbage too, must not run
     * when the parent's dispose destroys the child (found in review).
     */
    public function testADestroyHandlerOfACollectedChildDoesNotRun(): void
    {
        $ran = 0;
        $kept = null;
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $box->append(new GtkButton());
        $child = $box->get_first_child();
        self::assertInstanceOf(GtkButton::class, $child);
        $child->connect('destroy', static function () use ($child, &$ran, &$kept): void {
            $ran++;
            $kept = $child;
        });
        $gone = [\WeakReference::create($box), \WeakReference::create($child)];
        unset($child, $box);

        gc_collect_cycles();

        self::assertNull($gone[0]->get());
        self::assertNull($gone[1]->get());
        self::assertSame(0, $ran);
        self::assertNull($kept);
    }

    /**
     * A list box whose filter is cleared asks its header func about every row. With both garbage,
     * the header func ran in the middle of the collection and was handed the box the collector was
     * about to free. In which order the two went was chance: hence 40 boxes. When the closure went
     * first, its variable let go of the box, and the function ran without its variables.
     */
    public function testAHeaderFuncOfACollectedListBoxDoesNotRun(): void
    {
        $ran = [];
        $gone = [];
        for ($i = 0; $i < 40; $i++) {
            $box = new GtkListBox();
            $box->append(new GtkButton());
            $box->append(new GtkButton());
            $box->set_filter_func(static fn(): bool => $box->get_visible());
            $box->set_header_func(static function () use ($box, &$ran): void {
                $ran[] = spl_object_id($box);
            });
            $gone[] = \WeakReference::create($box);
        }
        unset($box);
        $ran = [];

        gc_collect_cycles();

        self::assertSame([], $ran);
        self::assertSame([], array_filter($gone, static fn(\WeakReference $box): bool => $box->get() !== null));
    }

    /**
     * One object with several handlers, one of them disconnected between the others, and two functions:
     * the collector drops all it keeps (core/teardown, per owner), and none of it runs on the garbage.
     */
    public function testAnOwnerWithHandlersAndFunctionsIsCollectedWithoutRunningAny(): void
    {
        $ran = [];
        $box = new GtkListBox();
        $box->append(new GtkButton());
        $box->append(new GtkButton());
        $box->connect('destroy', static function () use ($box, &$ran): void {
            $ran[] = 'first destroy ' . $box->get_name();
        });
        $id = $box->connect('notify', static function () use ($box, &$ran): void {
            $ran[] = 'notify ' . $box->get_name();
        });
        $box->handler_disconnect($id);
        $box->set_header_func(static function () use ($box, &$ran): void {
            $ran[] = 'header ' . $box->get_name();
        });
        $box->set_filter_func(static fn(): bool => $box->get_visible());
        $box->connect('destroy', static function () use ($box, &$ran): void {
            $ran[] = 'second destroy ' . $box->get_name();
        });
        $gone = \WeakReference::create($box);
        unset($box);
        $ran = [];

        gc_collect_cycles();

        self::assertSame([], $ran);
        self::assertNull($gone->get());
    }

    /** A handler disconnected, or a draw func replaced, is no longer the object's to report. */
    public function testAReplacedCallbackAndADisconnectedHandlerAreLetGo(): void
    {
        $area = new GtkDrawingArea();
        $first = static function () use ($area): void {
            $area->get_content_width();
        };
        $area->set_draw_func($first);
        $area->set_draw_func(null);
        $id = $area->connect('resize', $first);
        $area->handler_disconnect($id);
        $callable = \WeakReference::create($first);
        unset($first);

        gc_collect_cycles();

        self::assertNull($callable->get(), 'nothing holds the first callable any more');
        self::assertSame(0, $area->get_content_width(), 'and the area is as alive as before');
    }

    /** Two objects whose handlers capture each other are one cycle through two GObjects. */
    public function testHandlersThatCaptureEachOthersObjectAreCollected(): void
    {
        $first = new GtkButton();
        $second = new GtkButton();
        $first->connect('clicked', static fn() => $second->get_label());
        $second->connect('clicked', static fn() => $first->get_label());
        $gone = [\WeakReference::create($first), \WeakReference::create($second)];
        unset($first, $second);

        gc_collect_cycles();

        self::assertNull($gone[0]->get());
        self::assertNull($gone[1]->get());
    }

    /**
     * What GTK still holds is not garbage: a button in a box the script keeps stays, with its
     * handler, through a collection - the reported edge is only the collector's to cut when
     * nothing but the handler holds the handle.
     */
    public function testAnObjectGtkStillHoldsKeepsItsHandler(): void
    {
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        $button = new GtkButton();
        $clicks = 0;
        $button->connect('clicked', static function () use ($button, &$clicks): void {
            $clicks++;
            $button->set_label("clicked $clicks");
        });
        $box->append($button);
        unset($button);

        gc_collect_cycles();

        $child = $box->get_first_child();
        self::assertInstanceOf(GtkButton::class, $child);
        $child->emit('clicked');
        self::assertSame(1, $clicks);
        self::assertSame('clicked 1', $child->get_label());
    }

    /** A handler that captures nothing of its object is untouched by a collection too. */
    public function testAHandlerSurvivesACollectionWhileItsObjectIsHeld(): void
    {
        $button = new GtkButton();
        $clicks = 0;
        $button->connect('clicked', static function () use (&$clicks): void {
            $clicks++;
        });

        gc_collect_cycles();
        $button->emit('clicked');

        self::assertSame(1, $clicks);
    }
}
