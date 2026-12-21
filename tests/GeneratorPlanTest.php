<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PhpGtk4\Gen\CallSite;
use PhpGtk4\Gen\Func;
use PhpGtk4\Gen\Gir;
use PhpGtk4\Gen\Header;
use PhpGtk4\Gen\OutPlan;
use PhpGtk4\Gen\Param;
use PhpGtk4\Gen\ParamPlan;
use PhpGtk4\Gen\Refusal;
use PhpGtk4\Gen\ReturnPlan;
use PhpGtk4\Gen\Signature;
use PhpGtk4\Gen\Type;
use PhpGtk4\Gen\TypeMap;
use PhpGtk4\Gen\TypeSet;
use PHPUnit\Framework\TestCase;

/**
 * The parameter plan (gen/gir/plan.php) one GIR function at a time: what the type map plans for
 * a parameter, an out parameter and a result, and how the plan's pieces render. The `gen` stage
 * proves the whole output byte for byte; this pins the shapes a change to one arm is about.
 */
final class GeneratorPlanTest extends TestCase
{
    private static ?Gir $gir = null;
    private static ?TypeMap $map = null;

    /** Only the self-contained parts of the generator: including gen/gir.php would run it. */
    public static function setUpBeforeClass(): void
    {
        $gen = __DIR__ . '/../gen/gir';
        require_once $gen . '/config.php';
        require_once $gen . '/model.php';
        require_once $gen . '/loader.php';
        require_once $gen . '/plan.php';
        require_once $gen . '/type-map.php';
    }

    /** The GIR set with the few types these cases use in scope, as allowlist.txt would put them. */
    private static function map(): TypeMap
    {
        if (self::$map === null) {
            $gir = new Gir();
            foreach (['GLib-2.0', 'GObject-2.0', 'Gio-2.0', 'cairo-1.0', 'Gtk-4.0'] as $namespace) {
                $file = Gir::locate($namespace);
                if ($file === null) {
                    self::markTestSkipped("$namespace.gir is not installed (gir1.2-gtk-4.0)");
                }
                $gir->load($file);
            }
            $types = new TypeSet($gir);
            foreach (
                ['Gtk.Widget', 'Gtk.Window', 'Gtk.Align', 'Gtk.ConstraintLayout', 'Gtk.ConstraintGuide',
                    'Gtk.ListBox', 'Gtk.ListBoxRow', 'Gio.ListModel', 'Gio.ActionGroup'] as $q
            ) {
                $types->emit[$q] = true;
            }
            self::$gir = $gir;
            self::$map = new TypeMap($gir, $types);
        }
        return self::$map;
    }

    /** @return array{list<ParamPlan>, list<OutPlan>, ReturnPlan} */
    private static function plan(string $type, string $name): array
    {
        $map = self::map();
        $node = self::$gir?->types[$type] ?? self::fail("no $type in GIR");
        $func = array_find($node->funcs, fn(Func $f): bool => $f->name === $name) ?? self::fail("no $type.$name");
        $mapped = $map->mapParams($node, $func);
        self::assertIsArray($mapped, "$type.$name is not mappable");
        $ret = $map->retMapping($node, $func, $mapped[1]);
        self::assertInstanceOf(ReturnPlan::class, $ret, "$type.$name: no result mapping");
        return [$mapped[0], $mapped[1], $ret];
    }

    /** @param list<string|Refusal> $pre */
    private static function render(array $pre): string
    {
        $lines = [];
        foreach ($pre as $l) {
            array_push($lines, ...($l instanceof Refusal ? $l->lines([]) : [$l]));
        }
        return implode("\n", $lines);
    }

    public function testAStringParameterIsRefusedUnlessItIsUtf8(): void
    {
        [[$text], , $ret] = self::plan('Gtk.Label', 'set_text');
        self::assertSame('string', $text->phpType);
        self::assertSame('Z_PARAM_STR(str)', $text->zpp);
        self::assertSame('ZSTR_VAL(str)', $text->carg);
        self::assertSame('if (!phpgtk::check_utf8(str, 1)) RETURN_THROWS();', self::render($text->pre));
        self::assertSame([], $text->needs);
        self::assertSame('void', $ret->phpType);
        self::assertSame(['gtk_label_set_text(self, ZSTR_VAL(str));'], $ret->body(
            new CallSite('gtk_label_set_text(self, ZSTR_VAL(str))', 'void'),
        ));
    }

    /** A borrowed string is copied; one the caller owns is copied and freed (transfer full). */
    public function testAStringResultIsFreedOnlyWhenItIsTheCallers(): void
    {
        [, , $borrowed] = self::plan('Gtk.Widget', 'get_name');
        self::assertSame('string', $borrowed->phpType);
        self::assertSame([
            'const char *phpgtk_ret = gtk_widget_get_name(self);',
            'if (phpgtk_ret == nullptr) RETURN_EMPTY_STRING();',
            'RETURN_STRING(phpgtk_ret);',
        ], $borrowed->body(new CallSite('gtk_widget_get_name(self)')));

        [, , $owned] = self::plan('Gtk.Entry', 'get_icon_tooltip_text');
        self::assertSame('?string', $owned->phpType);
        self::assertSame([
            'char *phpgtk_ret = get(self);',
            'if (phpgtk_ret == nullptr) RETURN_NULL();',
            'RETVAL_STRING(phpgtk_ret);',
            'g_free(phpgtk_ret);',
        ], $owned->body(new CallSite('get(self)')));
    }

    public function testAStringOutParameterIsAPhpString(): void
    {
        $param = new Param(
            name: 'name',
            type: new Type('utf8', 'char**'),
            direction: 'out',
            nullable: false,
            optional: false,
            transfer: 'none',
            scope: null,
            callerAllocates: false,
        );
        $out = self::map()->outMapping($param);
        self::assertInstanceOf(OutPlan::class, $out);
        self::assertSame('string', $out->kind);
        self::assertSame('char * name = nullptr;', $out->decl());   // clang-format tidies the spacing
        self::assertSame(
            ['if (name == nullptr) {', '  ZVAL_NULL(&item);', '} else {', '  ZVAL_STRING(&item, name);', '}'],
            $out->toZval('&item'),
        );
    }

    /** An object the callee takes over gets a reference of its own right before the call. */
    public function testAnObjectParameterIsReferencedOnlyWhenTheCalleeTakesItOver(): void
    {
        [[$child]] = self::plan('Gtk.Window', 'set_child');
        self::assertSame('?GtkWidget', $child->phpType);
        self::assertSame('child_o != nullptr ? GTK_WIDGET(child_o) : nullptr', $child->carg);
        self::assertSame([], $child->own);

        [[$guide]] = self::plan('Gtk.ConstraintLayout', 'add_guide');
        self::assertSame('GtkConstraintGuide', $guide->phpType);
        self::assertSame(['if (guide_o != nullptr) g_object_ref(guide_o);  // transfer full'], $guide->own);
    }

    /** A result the caller owns is released once the handle has taken its own reference. */
    public function testAnObjectResultIsReleasedOnlyWhenItIsTheCallers(): void
    {
        [, , $borrowed] = self::plan('Gtk.Widget', 'get_parent');
        self::assertSame('?GtkWidget', $borrowed->phpType);
        self::assertSame([
            'GtkWidget *phpgtk_ret = call();',
            'wrap(phpgtk_ret != nullptr ? G_OBJECT(phpgtk_ret) : nullptr, return_value);',
        ], $borrowed->body(new CallSite('call()')));

        [, , $owned] = self::plan('Gtk.Widget', 'observe_children');
        self::assertSame('GListModel', $owned->phpType);
        self::assertContains(
            'if (phpgtk_ret != nullptr) g_object_unref(phpgtk_ret);  // the handle took its own ref',
            $owned->body(new CallSite('call()')),
        );
    }

    public function testAnEnumCrossesAsItsPhpEnum(): void
    {
        [[$align]] = self::plan('Gtk.Widget', 'set_halign');
        self::assertSame('GtkAlign', $align->phpType);
        self::assertSame('static_cast<GtkAlign>(align_v)', $align->carg);
        self::assertSame(
            "gint align_v = 0;\nif (!enum_from_php(align, GTK_TYPE_ALIGN, &align_v)) RETURN_THROWS();",
            self::render($align->pre),
        );
        self::assertSame([Header::Enums], $align->needs);

        [, , $get] = self::plan('Gtk.Widget', 'get_halign');
        self::assertSame('GtkAlign', $get->phpType);
        self::assertSame(['enum_to_php(GTK_TYPE_ALIGN, call(), return_value);'], $get->body(new CallSite('call()')));
        self::assertSame([Header::Enums], $get->needs);
    }

    /** A callable: a trampoline before the method, its user_data a hidden slot PHP never sees. */
    public function testACallbackIsATrampolineAndAHiddenUserData(): void
    {
        [$ins] = self::plan('Gtk.ListBox', 'selected_foreach');
        [$func, $data] = $ins;
        self::assertSame('callable', $func->phpType);
        self::assertSame('cb_func', $func->callback);
        self::assertStringContainsString(
            'void cb_selected_foreach_func(GtkListBox *box, GtkListBoxRow *row',
            $func->trampoline,
        );
        self::assertStringContainsString('callback_invoke(cb, 2, argv, &ret);', $func->trampoline);
        self::assertEqualsCanonicalizing([Header::Callback, Header::StdArray], $func->needs);
        self::assertTrue($data->hidden);
        self::assertSame('cb_func', $data->carg);
        $sig = self::map()->signature('selected_foreach', $ins, null);
        self::assertSame('selected_foreach(callable $func)', $sig->declaration());
    }

    /** The callable a setter keeps (scope notified): callback_install() takes over all but the trampoline. */
    public function testANotifiedSetterAnswersAndInstallsItsCallback(): void
    {
        [$ins, $outs] = self::plan('Gtk.ListBox', 'set_sort_func');
        self::assertCount(1, $ins, 'user_data and destroy are callback_install()\'s');
        self::assertSame([], $outs);
        self::assertSame('?callable', $ins[0]->phpType);
        self::assertSame(
            'cb_set_sort_func_sort_func, &fci_sort_func, "GtkListBox::set_sort_func"',
            $ins[0]->carg,
        );
        self::assertStringContainsString('int cb_set_sort_func_sort_func(GtkListBoxRow *row1', $ins[0]->trampoline);
        self::assertStringContainsString('const BusyRun busy_run(cb);', $ins[0]->trampoline);
        self::assertStringContainsString('return answer;', $ins[0]->trampoline);
        // GCompareDataFunc's items are bare pointers: no rule may guess what they are
        $sorter = self::$gir?->types['Gtk.CustomSorter'] ?? self::fail('no GtkCustomSorter in GIR');
        $set = array_find($sorter->funcs, fn(Func $f): bool => $f->name === 'set_sort_func');
        self::assertNotNull($set);
        self::assertNull(self::map()->callbackSignature($set->params[0]));
    }

    /** `len` after the text it counts is optional: all of the text. */
    public function testALengthAfterItsTextDefaultsToAllOfIt(): void
    {
        [$ins] = self::plan('Gtk.TextBuffer', 'set_text');
        self::assertSame(['-1', 'zend_long len = -1;'], [$ins[1]->default, $ins[1]->decl]);
        [$ins] = self::plan('Gtk.TextBuffer', 'insert_interactive_at_cursor');
        self::assertNull($ins[1]->default, 'a required parameter follows');
    }

    /** A GVariant is a plain PHP value both ways (core/variant). */
    public function testAVariantIsAPlainPhpValue(): void
    {
        [[, $parameter]] = self::plan('Gio.ActionGroup', 'activate_action');
        self::assertSame('mixed', $parameter->phpType);
        self::assertSame('null', $parameter->default);
        self::assertSame(implode("\n", [
            'GVariant *parameter_v = nullptr;',
            'if (parameter != nullptr && Z_TYPE_P(parameter) != IS_NULL) {',
            '  parameter_v = php_to_variant(parameter, nullptr);',
            '  if (parameter_v == nullptr) RETURN_THROWS();',
            '  g_variant_ref_sink(parameter_v);',
            '}',
        ]), self::render($parameter->pre));
        self::assertSame(['if (parameter_v != nullptr) g_variant_unref(parameter_v);'], $parameter->post);
        self::assertSame([Header::Variant], $parameter->needs);

        [, , $state] = self::plan('Gio.ActionGroup', 'get_action_state');
        self::assertSame('mixed', $state->phpType);
        self::assertSame([
            'GVariant *phpgtk_ret = call();',
            'if (phpgtk_ret == nullptr) RETURN_NULL();',
            'variant_to_php(phpgtk_ret, return_value);',
            'g_variant_unref(phpgtk_ret);',
        ], $state->body(new CallSite('call()')));
        self::assertSame([Header::Variant], $state->needs);
    }

    /** A refusal releases what was taken before it: a one-liner when nothing was. */
    public function testARefusalReleasesWhatWasTakenBeforeIt(): void
    {
        $plain = new Refusal('x == nullptr', indent: '  ');
        self::assertSame(['  if (x == nullptr) RETURN_THROWS();'], $plain->lines([]));
        self::assertSame([
            'if (!ok) {',
            '  throw_it();',
            '  g_free(a_v);',
            '  RETURN_THROWS();',
            '}',
        ], new Refusal('!ok', ['throw_it();'])->lines(['g_free(a_v);']));
    }

    /** Clean-up that has to run right after the call takes the call out into `call_result`. */
    public function testACallWithCleanUpAfterItIsTakenOutIntoCallResult(): void
    {
        $plain = new CallSite('f(x)', 'gint', before: ['ref(a);']);
        self::assertSame([['ref(a);'], 'f(x)'], $plain->value());
        self::assertSame(['ref(a);', 'gint r = f(x);'], $plain->statement('gint r = '));

        $cleaned = new CallSite('f(x)', 'GtkWidget*', after: ['g_free(s);']);
        self::assertSame([['GtkWidget *call_result = f(x);', 'g_free(s);'], 'call_result'], $cleaned->value());
        self::assertSame(['f(x);', 'g_free(s);'], $cleaned->statement());
    }

    /** An override's declaration is read once, and only when it reads back exactly. */
    public function testAnOverrideDeclarationParsesIntoASignature(): void
    {
        $line = 'public static function new_from_x(?GtkWidget $w, int $n = -1, array $a = []): ?GtkLabel';
        $sig = Signature::parse($line);
        self::assertTrue($sig->static);
        self::assertSame('new_from_x', $sig->name);
        self::assertSame('?GtkLabel', $sig->ret);
        self::assertSame(
            [
                ['type' => '?GtkWidget', 'name' => 'w', 'default' => null],
                ['type' => 'int', 'name' => 'n', 'default' => '-1'],
                ['type' => 'array', 'name' => 'a', 'default' => '[]'],
            ],
            $sig->params,
        );
        self::assertSame('__construct()', Signature::parse('public function __construct()')->declaration());

        // a default with a comma in it would be split in two: refused, never misread. No fail()
        // inside the try: PHPUnit's AssertionFailedError is a RuntimeException the catch would take
        $bad = ['public function f(int  $spaced)', 'public function f(array $a = [1, 2])', 'function f()',
            'public function f($untyped)', 'public function f( )', 'public function f(array $a = [1, int $b = 2])',
            "public function f(string \$a = 'x, string \$b = y')"];
        $parsed = array_filter($bad, static function (string $line): bool {
            try {
                Signature::parse($line);
                return true;
            } catch (\RuntimeException) {
                return false;
            }
        });
        self::assertSame([], array_values($parsed), 'declarations parse() should have refused');
    }

    /** Hand-written C++ declares nothing: its code lines are searched, its comments are not. */
    public function testHandWrittenCodeNamesItsHeadersInCodeNotComments(): void
    {
        $code = "// a variant of the usual\n/**\n * wrap_boxed() would be wrong here\n */\n"
            . "ZEND_METHOD(X, y) {\n  strv_to_php(v, return_value);\n"
            . "  *out = wrap_boxed(t, p, &z);  // not wrap_cairo\n}\n";
        self::assertSame([Header::Collections, Header::Boxed], Header::usedBy($code));
        // a GTK function with "variant" in its name needs nothing of core/variant.h
        self::assertSame([], Header::usedBy('gtk_widget_activate_action_variant(self, name, parameter);'));
        self::assertSame([Header::Variant], Header::usedBy('variant_to_php(v, return_value);'));
        self::assertSame([], Header::usedBy('wrap_cairo_surface(surface, return_value);'));
    }
}
