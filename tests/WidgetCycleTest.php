<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GraphenePoint;
use Gtk4\GtkBox;
use Gtk4\GtkBuilder;
use Gtk4\GtkButton;
use Gtk4\GtkLabel;
use Gtk4\GtkNotebook;
use Gtk4\GtkOrientation;
use Gtk4\GtkPopoverMenu;
use Gtk4\GtkPopoverMenuBar;
use Gtk4\GtkStack;
use Gtk4\GtkStackSwitcher;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * No widget can be put inside itself or inside one of its own descendants - by a method
 * (`$box->append($box)`), a property write (`$button->child = $button`) or a GtkBuilder document
 * (a window naming itself as its `child`). GTK walks the widget tree without a cycle check, so
 * each of these hung the process or ended it with a SIGSEGV; the binding now refuses them first.
 * The refusals run in a child process (tests/scripts/widget-cycle.php) with a deadline, so a
 * build without the check fails the case instead of the suite. What only names another widget
 * (a mnemonic widget, a stack switcher's stack, a parent the widget is already in) still works.
 * Nor can a window (any GtkRoot) go inside another widget: shown before or after, GTK aborted.
 */
final class WidgetCycleTest extends GtkTestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function cycles(): iterable
    {
        $own = 'LogicException: %s(): Argument #1 ($child) is this %s or one of its ancestors';
        $document = 'ValueError: Gtk4\GtkBuilder::add_from_string(): Argument #1 ($buffer) must not hold a '
            . 'widget inside itself (line 1)';
        yield 'a window as its own child' => ['window-self', [sprintf($own, 'set_child', 'GtkWindow')]];
        yield 'a box appended to itself' => ['box-self', [sprintf($own, 'append', 'GtkBox')]];
        yield 'a box appended to its own child' => ['box-ancestor', [sprintf($own, 'append', 'GtkBox')]];
        yield 'a button as its own child property' => ['property-self',
            ['LogicException: Gtk4\GtkButton::$child: the widget given is this GtkButton or one of its ancestors']];
        yield 'a frame as the child property of its child' => ['set-property-ancestor',
            ['LogicException: Gtk4\GtkButton::$child: the widget given is this GtkButton or one of its ancestors']];
        yield 'a box parented to its own child' => ['set-parent-descendant',
            ['LogicException: set_parent(): Argument #1 ($parent) is this GtkBox or one of its descendants']];
        yield 'a document whose window is its own child' => ['builder-self', [$document]];
        yield 'a document whose buttons are each other\'s child' => ['builder-each-other', [$document]];
        yield 'a document whose box is its own button\'s child' => ['builder-nested', [$document]];
        yield 'a document whose button is its inline child\'s child' => ['builder-inline-property', [$document]];
        yield 'a document with the cycle inside <placeholder>s' => ['builder-placeholder', [$document, $document]];
        yield 'a document whose unnamed button is its own child by GTK\'s name for it' => ['builder-anonymous',
            [$document, $document]];
        yield 'a document with a markup error after the cycle' => ['builder-malformed-tail', [$document]];
        yield 'a document with the cycle in a bound property\'s initial value' => ['builder-bound', [$document]];
        yield 'a document whose button is its own child by a <constant>' => ['builder-bound-constant', [$document]];
        yield 'a document that binds a child to the parent of the builder\'s earlier widget' => [
            'builder-bound-earlier', [$document]];
        yield 'a document that binds a child to a property naming a widget around it' => ['builder-bound-elsewhere',
            array_fill(0, 5, $document)];
        $row = 'ValueError: Gtk4\%s::set_child(): Argument #1 ($child) must not be a window or hold one';
        $write = 'ValueError: Gtk4\%s::$child: the child must not be a window or hold one';
        $window = 'ValueError: Gtk4\%s(): Argument #1 ($%s) must not be a window';
        $self = 'LogicException: %s(): this GtkWindow cannot go inside another widget, it is a window';
        yield 'a window as the child of a row, cell or header, or put into it later' => ['list-item', [
            sprintf($row, 'GtkListItem'),
            sprintf($write, 'GtkListItem'),
            sprintf($write, 'GtkListHeader'),
            sprintf($row, 'GtkColumnViewCell'),
            sprintf($row, 'GtkListHeader'),
            sprintf($row, 'GtkListItem'),
            sprintf($window, 'GtkBox::append', 'child'),
        ]];
        // shown before or after, GTK aborted at the next frame: the window's CSS node had a parent
        yield 'a window inside another widget' => ['window-inside', [
            sprintf($window, 'GtkBox::append', 'child'),
            sprintf($window, 'GtkBox::append', 'child'),
            sprintf($self, 'set_parent'),
            'ValueError: Gtk4\GtkFrame::$child: the widget given must not be a window',
            'ValueError: Gtk4\GtkButton::$child: the widget given must not be a window',
            sprintf($window, 'GtkWindow::set_titlebar', 'titlebar'),
            sprintf($self, 'insert_after'),
            sprintf($self, 'insert_before'),
        ]];
        $document = 'ValueError: Gtk4\GtkBuilder::add_from_string(): Argument #1 ($buffer) must not hold a '
            . 'window inside a widget (line 1)';
        $template = 'ValueError: Gtk4\GtkBuilder::add_from_string(): Argument #1 ($buffer) must not hold a window '
            . 'inside a widget (line 1 of the document in the `bytes` of the GtkBuilderListItemFactory at line 1)';
        yield 'a window as the child of a factory template\'s row, cell or header' => ['builder-factory',
            array_fill(0, 5, $template)];
        yield 'a window a store, a lone page, a mnemonic or a parent holds, bound to a button\'s child, or an empty id' => [
            'builder-bound-window',
            [$document, $document, 'ACCEPTED', 'ACCEPTED', ...array_fill(0, 8, $document), 'ACCEPTED',
                ...array_fill(0, 6, $document), 'ACCEPTED']];
        yield 'a PHP getter that throws while the check follows a binding' => ['builder-throwing-getter', [
            'nothing built',
            'RuntimeException: no adjustment',
        ]];
        $selective = 'ValueError: Gtk4\GtkBuilder::add_objects_from_%s(): Argument #1 ($%s) must %s a window inside '
            . 'a widget (line 1)';
        yield 'a window whose id the document declares again' => ['builder-duplicate-id', [
            $document,
            $document,
            'ACCEPTED',
            'ACCEPTED',
            'ACCEPTED',
            'ACCEPTED',
            $document,
            $document,
            $document,
            sprintf($selective, 'string', 'buffer', 'not hold'),
            sprintf($selective, 'file', 'filename', 'name a file that does not hold'),
            'ACCEPTED',
            'ACCEPTED',
            sprintf($selective, 'string', 'buffer', 'not hold'),
            'ACCEPTED',
            'ACCEPTED',
        ]];
        $created = 'ValueError: %s::bind_model(): the create function must not return a window';
        yield 'a window as a tooltip\'s widget, a bound box\'s row or inside a document' => ['window-elsewhere', [
            'ValueError: Gtk4\GtkTooltip::set_custom(): Argument #1 ($custom_widget) must not be a window',
            sprintf($created, 'GtkListBox'),
            sprintf($created, 'GtkFlowBox'),
            'ACCEPTED',
            $document,
            $document,
            $document,
            'ACCEPTED',
            'ACCEPTED',
        ]];
    }

    /** @param list<string> $expected */
    #[DataProvider('cycles')]
    public function testAWidgetInsideItselfIsRefused(string $case, array $expected): void
    {
        self::assertSame([...$expected, 'done'], $this->runCase($case));
    }

    public function testEveryContainerRefusesItselfAsItsChild(): void
    {
        $lines = $this->runCase('every-container');

        self::assertSame('done', array_pop($lines));
        self::assertCount(34, $lines);
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression(
                '/^LogicException: \w+\(\): Argument #\d .* or one of its ancestors$/',
                $line,
            );
        }
    }

    public function testWhatOnlyNamesAnAncestorStillWorks(): void
    {
        $button = new GtkButton();
        $label = new GtkLabel('_Go');
        $button->set_child($label);
        $label->set_mnemonic_widget($button);
        $label->mnemonic_widget = $button;
        self::assertSame($button, $label->get_mnemonic_widget());
        self::assertNotNull($label->compute_bounds($button));
        self::assertNotNull($label->compute_point($button, new GraphenePoint()));
        self::assertNotNull($label->compute_transform($button));

        $stack = new GtkStack();
        $switcher = new GtkStackSwitcher();
        $stack->add_child($switcher);
        $switcher->set_stack($stack);
        self::assertSame($stack, $switcher->get_stack());

        // a lookup answers "not there" for itself or an ancestor, as for any other non-child
        $notebook = new GtkNotebook();
        $notebook->append_page($stack, null);
        self::assertNull($stack->get_page($stack));
        self::assertNull($stack->get_page($notebook));
        self::assertNull($notebook->get_page($notebook));
        self::assertSame(-1, $notebook->page_num($notebook));
        $menu = new GtkPopoverMenu();
        self::assertFalse($menu->remove_child($menu));
        $bar = GtkPopoverMenuBar::new_from_model(null);
        self::assertFalse($bar->remove_child($bar));

        // insert_after()/insert_before() into the parent the widget is already in reorders it
        $box = new GtkBox(GtkOrientation::Vertical, 0);
        [$first, $second] = [new GtkLabel('1'), new GtkLabel('2')];
        $box->append($first);
        $box->append($second);
        $second->insert_after($box, null);
        self::assertSame($second, $box->get_first_child());
        $second->insert_after($box, $second);  // after itself: GTK leaves it where it is
        self::assertSame($second, $box->get_first_child());
        $second->insert_before($box, null);  // before nothing: to the end
        self::assertSame($second, $box->get_last_child());

        $builder = new GtkBuilder();
        $builder->add_from_string('<interface><object class="GtkButton" id="b"><property name="child">'
            . '<object class="GtkLabel"><property name="mnemonic-widget">b</property></object></property>'
            . '</object><object class="GtkStack" id="s"><child><object class="GtkStackSwitcher">'
            . '<property name="stack">s</property></object></child></object></interface>');
        self::assertInstanceOf(GtkButton::class, $builder->get_object('b'));
        // an inline value of a property that only names a widget is not inside its owner
        $builder->add_from_string('<interface><object class="GtkLabel" id="l"><property name="mnemonic-widget">'
            . '<object class="GtkButton" id="lb"><property name="child">l</property></object></property>'
            . '</object></interface>');
        self::assertInstanceOf(GtkButton::class, $builder->get_object('lb'));
    }

    /**
     * The lines tests/scripts/widget-cycle.php printed for `$case`, in a process of its own that
     * has 20 seconds: a refusal that is missing hangs it or ends it, and that fails this case only.
     *
     * @return list<string>
     */
    private function runCase(string $case): array
    {
        // GTK4_SO (tests/run.sh) or GTK4_DLL (tests/run.cmd) name the module under test.
        $so = getenv('GTK4_SO') ?: (getenv('GTK4_DLL') ?: './gtk4.so');
        // a file, not a pipe: a read from a pipe blocks on Windows whatever the stream is told
        $log = (string) tempnam(sys_get_temp_dir(), 'php-gtk4-cycle');
        $child = proc_open(
            [PHP_BINARY, '-n', '-dextension=' . $so, '-ddisplay_errors=1', '-dlog_errors=0',
                __DIR__ . '/scripts/widget-cycle.php', $case],
            ChildOutput::to($log),
            $pipes,
        );
        self::assertIsResource($child);
        $deadline = microtime(true) + 20.0;
        do {
            usleep(20_000);
            $status = proc_get_status($child);
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($child, 9);
        }
        proc_close($child);
        $out = (string) file_get_contents($log);
        unlink($log);

        self::assertFalse($status['running'], "the process never ended:\n$out");
        if ($status['exitcode'] === 77) {
            self::markTestSkipped('no display');
        }
        self::assertSame(0, $status['exitcode'], "the process ended with {$status['exitcode']}"
            . ($status['signaled'] ? " (signal {$status['termsig']})" : '') . ":\n$out");
        return explode("\n", trim($out));
    }
}
