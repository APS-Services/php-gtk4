<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GSimpleAction;
use Gtk4\Gtk;
use Gtk4\GtkAccessible;
use Gtk4\GtkAccessibleAutocomplete;
use Gtk4\GtkAccessibleInvalidState;
use Gtk4\GtkAccessibleProperty;
use Gtk4\GtkAccessibleRelation;
use Gtk4\GtkAccessibleSort;
use Gtk4\GtkAccessibleState;
use Gtk4\GtkAccessibleTristate;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkCheckButton;
use Gtk4\GtkLabel;
use Gtk4\GtkOrientation;
use Gtk4\GtkScale;
use Gtk4\GtkStack;
use Gtk4\GtkWidget;
use PhpGtk4\Tests\Subclass\PhpAccessible;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GtkAccessible: what a screen reader is told about a widget - update_property/relation/state()
 * (GIR has only the variadic C functions; gen/overrides/Gtk.Accessible.*.cpp), their reset_*()
 * and the value conversion. GTK 4.14 has no getter for an accessible attribute, so
 * Gtk::testing_accessible_value() reads back what GTK stored (gtk_test_accessible_check_*()).
 */
final class AccessibleTest extends GtkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (strcasecmp((string) getenv('GTK_A11Y'), 'none') === 0) {
            self::markTestSkipped('GTK_A11Y=none: widgets have no accessibility context to keep attributes in');
        }
    }

    public function testWidgetsAndStackPagesAreAccessible(): void
    {
        self::assertInstanceOf(GtkAccessible::class, new GtkButton());
        $stack = new GtkStack();
        $page = $stack->add_child(new GtkLabel('x'));
        self::assertInstanceOf(GtkAccessible::class, $page);
        // the one accessible that is no widget keeps its attributes too
        $page->update_property(GtkAccessibleProperty::Label, 'Settings');
        self::assertSame('Settings', Gtk::testing_accessible_value($page, GtkAccessibleProperty::Label));
    }

    /**
     * Every case goes through the hook's gtk_accessible_*_init_value() and the reset: GTK 4.14's
     * state init stopped short of Visited, and a case like it would be a CRITICAL (a failed test).
     */
    public function testEveryAttributeCaseReadsAndResets(): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        // a box sets some attributes itself (Orientation): read whatever is there, then reset
        foreach (GtkAccessibleProperty::cases() as $case) {
            Gtk::testing_accessible_value($box, $case);
            $box->update_property($case, null);
            self::assertNull(Gtk::testing_accessible_value($box, $case), $case->name);
        }
        foreach (GtkAccessibleRelation::cases() as $case) {
            Gtk::testing_accessible_value($box, $case);
            $box->update_relation($case, null);
            self::assertNull(Gtk::testing_accessible_value($box, $case), $case->name);
        }
        foreach (GtkAccessibleState::cases() as $case) {
            Gtk::testing_accessible_value($box, $case);
            $box->update_state($case, null);
            self::assertNull(Gtk::testing_accessible_value($box, $case), $case->name);
        }
    }

    public function testAnEmptyListClearsAReferenceListRelation(): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $name = new GtkLabel('Name');  // kept alive: GTK only holds the relation's targets weakly
        $box->update_relation(GtkAccessibleRelation::LabelledBy, [$name]);
        self::assertNotNull(Gtk::testing_accessible_value($box, GtkAccessibleRelation::LabelledBy));
        $box->update_relation(GtkAccessibleRelation::LabelledBy, []);
        self::assertNull(Gtk::testing_accessible_value($box, GtkAccessibleRelation::LabelledBy));
    }

    /**
     * On a widget the first accessible child is its first child widget, a composite widget's
     * private one included, which measures through its parent's struct: the handle keeps the
     * parent alive (RETURNS_HOLD_SELF), as get_first_child() does.
     */
    public function testTheFirstAccessibleChildKeepsItsCompositeParentAlive(): void
    {
        $scale = new GtkScale(GtkOrientation::Horizontal);
        $child = $scale->get_first_accessible_child();
        self::assertInstanceOf(GtkWidget::class, $child);

        unset($scale);
        gc_collect_cycles();

        self::assertCount(2, $child->get_preferred_size());
    }

    public function testADisposedReferenceIsAnErrorAndChangesNothing(): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $alive = new GtkLabel('Name');
        $gone = new GtkLabel('Gone');
        Gtk::testing_run_dispose($gone);
        $cases = [
            [GtkAccessibleRelation::LabelledBy, [$alive, $gone]],
            [GtkAccessibleRelation::ActiveDescendant, $gone],
        ];
        foreach ($cases as [$relation, $value]) {
            try {
                $box->update_relation($relation, $value);
                self::fail('a disposed handle was accepted');
            } catch (\Error $e) {
                self::assertStringContainsString('disposed', $e->getMessage());
            }
            self::assertNull(Gtk::testing_accessible_value($box, $relation));
        }
    }

    public function testASiblingNeedsAParent(): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be null when argument #1 ($parent) is null');
        $box->set_accessible_parent(null, new GtkLabel('x'));
    }

    public function testAnIconOnlyButtonGetsANameAndADescription(): void
    {
        $button = GtkButton::new_from_icon_name('edit-delete');
        self::assertNull(Gtk::testing_accessible_value($button, GtkAccessibleProperty::Label));

        $button->update_property(GtkAccessibleProperty::Label, 'Anna Meier');
        $button->update_property(GtkAccessibleProperty::Description, 'Removes Anna Meier from the course');

        self::assertSame('Anna Meier', Gtk::testing_accessible_value($button, GtkAccessibleProperty::Label));
        self::assertSame(
            'Removes Anna Meier from the course',
            Gtk::testing_accessible_value($button, GtkAccessibleProperty::Description),
        );
    }

    public function testResetAndNullClearAnAttribute(): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $box->update_property(GtkAccessibleProperty::Label, 'Anna Meier');
        $box->reset_property(GtkAccessibleProperty::Label);
        self::assertNull(Gtk::testing_accessible_value($box, GtkAccessibleProperty::Label));

        $box->update_property(GtkAccessibleProperty::Label, 'Anna Meier');
        $box->update_property(GtkAccessibleProperty::Label, null);
        self::assertNull(Gtk::testing_accessible_value($box, GtkAccessibleProperty::Label));

        $label = new GtkLabel('Name');
        $box->update_relation(GtkAccessibleRelation::LabelledBy, [$label]);
        $box->reset_relation(GtkAccessibleRelation::LabelledBy);
        self::assertNull(Gtk::testing_accessible_value($box, GtkAccessibleRelation::LabelledBy));

        $box->update_state(GtkAccessibleState::Busy, true);
        $box->update_state(GtkAccessibleState::Busy, null);
        self::assertNull(Gtk::testing_accessible_value($box, GtkAccessibleState::Busy));
    }

    /** @return iterable<string, array{GtkAccessibleProperty, mixed, string}> */
    public static function properties(): iterable
    {
        yield 'string' => [GtkAccessibleProperty::Placeholder, 'Name', 'Name'];
        yield 'bool' => [GtkAccessibleProperty::Modal, true, 'true'];
        yield 'int' => [GtkAccessibleProperty::Level, 3, '3'];
        yield 'float' => [GtkAccessibleProperty::ValueNow, 2.5, '2.5'];
        yield 'zero' => [GtkAccessibleProperty::ValueMin, 0.0, '0'];
        yield 'int as float' => [GtkAccessibleProperty::ValueMax, 7, '7'];
        yield 'orientation' => [GtkAccessibleProperty::Orientation, GtkOrientation::Vertical, 'vertical'];
        yield 'sort' => [GtkAccessibleProperty::Sort, GtkAccessibleSort::Descending, 'descending'];
        yield 'autocomplete' => [GtkAccessibleProperty::Autocomplete, GtkAccessibleAutocomplete::List, 'list'];
    }

    #[DataProvider('properties')]
    public function testEveryPropertyValueType(GtkAccessibleProperty $property, mixed $value, string $printed): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $box->update_property($property, $value);
        // GTK prints a number with %g, in the process' locale (de_DE writes 2,5)
        self::assertSame($printed, str_replace(',', '.', (string) Gtk::testing_accessible_value($box, $property)));
    }

    /** @return iterable<string, array{GtkAccessibleState, mixed, string}> */
    public static function states(): iterable
    {
        yield 'bool' => [GtkAccessibleState::Busy, true, 'true'];
        yield 'bool or undefined' => [GtkAccessibleState::Expanded, false, 'false'];
        yield 'visited' => [GtkAccessibleState::Visited, true, 'true'];
        yield 'tristate' => [GtkAccessibleState::Checked, GtkAccessibleTristate::Mixed, 'mixed'];
        yield 'invalid' => [GtkAccessibleState::Invalid, GtkAccessibleInvalidState::Spelling, 'spelling'];
    }

    #[DataProvider('states')]
    public function testEveryStateValueType(GtkAccessibleState $state, mixed $value, string $printed): void
    {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $box->update_state($state, $value);
        self::assertSame($printed, Gtk::testing_accessible_value($box, $state));
    }

    public function testRelationsTakeWidgetsListsIntsAndStrings(): void
    {
        $name = new GtkLabel('Anna Meier');
        $check = new GtkCheckButton();
        $check->update_relation(GtkAccessibleRelation::LabelledBy, [$name]);
        self::assertStringContainsString('GtkLabel', (string) Gtk::testing_accessible_value(
            $check,
            GtkAccessibleRelation::LabelledBy,
        ));

        $check->update_relation(GtkAccessibleRelation::ActiveDescendant, $name);
        self::assertStringContainsString('GtkLabel', (string) Gtk::testing_accessible_value(
            $check,
            GtkAccessibleRelation::ActiveDescendant,
        ));

        $check->update_relation(GtkAccessibleRelation::RowIndex, 4);
        self::assertSame('4', Gtk::testing_accessible_value($check, GtkAccessibleRelation::RowIndex));
        $check->update_relation(GtkAccessibleRelation::RowIndexText, 'fourth');
        self::assertSame('fourth', Gtk::testing_accessible_value($check, GtkAccessibleRelation::RowIndexText));
    }

    /** @return iterable<string, array{\Closure(GtkBox): void, class-string<\Throwable>, string}> */
    public static function refusedValues(): iterable
    {
        $label = GtkAccessibleProperty::Label;
        yield 'int for a string' => [
            static fn(GtkBox $b) => $b->update_property($label, 5),
            \TypeError::class,
            'must be of type string for Gtk4\GtkAccessibleProperty::Label, int given',
        ];
        yield 'null byte' => [
            static fn(GtkBox $b) => $b->update_property($label, "a\0b"),
            \ValueError::class,
            'null byte',
        ];
        yield 'invalid UTF-8' => [
            static fn(GtkBox $b) => $b->update_property($label, "\xff"),
            \ValueError::class,
            'UTF-8',
        ];
        yield 'string for a bool' => [
            static fn(GtkBox $b) => $b->update_property(GtkAccessibleProperty::Modal, 'yes'),
            \TypeError::class,
            'must be of type bool',
        ];
        yield 'float for an int' => [
            static fn(GtkBox $b) => $b->update_property(GtkAccessibleProperty::Level, 1.5),
            \TypeError::class,
            'must be of type int',
        ];
        yield 'int beyond C int' => [
            static fn(GtkBox $b) => $b->update_property(GtkAccessibleProperty::Level, 1 << 40),
            \ValueError::class,
            'Argument #2 ($value)',
        ];
        yield 'NaN' => [
            static fn(GtkBox $b) => $b->update_property(GtkAccessibleProperty::ValueNow, NAN),
            \ValueError::class,
            'must be a finite number',
        ];
        yield 'another enum' => [
            static fn(GtkBox $b) => $b->update_property(GtkAccessibleProperty::Sort, GtkOrientation::Vertical),
            \TypeError::class,
            'must be of type Gtk4\GtkAccessibleSort',
        ];
        yield 'int for a state that is a bool' => [
            static fn(GtkBox $b) => $b->update_state(GtkAccessibleState::Expanded, 1),
            \TypeError::class,
            'must be of type bool',
        ];
        yield 'bool for a tristate' => [
            static fn(GtkBox $b) => $b->update_state(GtkAccessibleState::Checked, true),
            \TypeError::class,
            'must be of type Gtk4\GtkAccessibleTristate',
        ];
        yield 'a widget where a list is due' => [
            static fn(GtkBox $b) => $b->update_relation(GtkAccessibleRelation::LabelledBy, new GtkLabel('x')),
            \TypeError::class,
            'must be of type list<GtkAccessible>',
        ];
        yield 'a non-accessible in the list' => [
            static fn(GtkBox $b) => $b->update_relation(GtkAccessibleRelation::LabelledBy, [new GSimpleAction('x')]),
            \TypeError::class,
            'must be of type list<GtkAccessible>',
        ];
        yield 'a non-accessible reference' => [
            static fn(GtkBox $b) => $b->update_relation(GtkAccessibleRelation::ActiveDescendant, 'x'),
            \TypeError::class,
            'must be of type GtkAccessible',
        ];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('refusedValues')]
    public function testAValueOfTheWrongKindIsRefusedBeforeGtkSeesIt(
        \Closure $call,
        string $exception,
        string $message,
    ): void {
        $box = new GtkBox(GtkOrientation::Horizontal, 0);
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $call($box);
    }

    public function testAPhpClassCannotImplementTheInterface(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('cannot implement Gtk4\GtkAccessible from PHP');
        new PhpAccessible();
    }

    public function testTheTestHookRefusesAnotherEnum(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Argument #2 ($attribute)');
        $hook = self::opaque([Gtk::class, 'testing_accessible_value']);
        $hook(new GtkBox(GtkOrientation::Horizontal, 0), GtkOrientation::Vertical);
    }
}
