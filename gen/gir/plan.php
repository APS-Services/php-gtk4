<?php

/**
 * The plan: what the type map hands the emitters for one member, as typed values instead of C
 * text the emitters would have to search and rewrite.
 *
 * A ParamPlan is one PHP parameter (the ZPP line, the conversion before the call with its early
 * returns as Refusals, the C argument, what runs after the call or instead of it), an OutPlan one
 * C out parameter, a ReturnPlan the result handling around the call, and the CallSite the call
 * itself: the expression together with what has to sit right before it (what the callee takes
 * over) and right after it (the parameters' clean-up). Every early return in a conversion is a
 * Refusal, so the emitter adds the releases a refused argument needs without reading the C.
 *
 * Part of gen/gir.php (docs/DESIGN.md); gen/README.md describes the flow.
 */

declare(strict_types=1);

namespace PhpGtk4\Gen;

/**
 * An early return in a conversion: `if (cond) RETURN_THROWS();`, or a block that raises the
 * exception first. The emitter passes what the conversions before it allocated ($released), so a
 * refused argument leaks nothing.
 */
final readonly class Refusal
{
    /**
     * @param list<string> $raise statements before RETURN_THROWS() (the exception it throws)
     * @param bool $releasesCleanup whether the parameter's own clean-up (post, abort) is live here:
     *        its local is declared and set, and this is not that local's own null check
     */
    public function __construct(
        public string $cond,
        public array $raise = [],
        public string $indent = '',
        public bool $releasesCleanup = false,
    ) {}

    /**
     * @param list<string> $released statements releasing what is live at this point
     * @return list<string>
     */
    public function lines(array $released): array
    {
        $i = $this->indent;
        if ($this->raise === [] && $released === []) {
            return ["{$i}if ({$this->cond}) RETURN_THROWS();"];
        }
        return [
            "{$i}if ({$this->cond}) {",
            ...array_map(fn(string $l): string => "$i  $l", [...$this->raise, ...$released]),
            "$i  RETURN_THROWS();",
            "$i}",
        ];
    }
}

/** One parameter of the C call that PHP passes in (or, hidden, one the binding fills itself). */
final readonly class ParamPlan
{
    /**
     * @param list<string|Refusal> $pre the conversion before the call, in order
     * @param list<string> $post clean-up right after the call (and on a later refusal)
     * @param list<string> $own what the callee takes over (transfer full), right before the call
     * @param list<string> $abort what the callee would have freed, on a refusal after this one
     * @param ?string $callback the Callback variable of a callable, made after every check
     * @param string $trampoline the callable's C trampoline, emitted before the method
     * @param list<Header> $needs the headers its code uses
     */
    public function __construct(
        public string $phpName,
        public string $carg,
        public string $phpType = '',
        public ?string $default = null,
        public string $decl = '',
        public string $zpp = '',
        public array $pre = [],
        public array $post = [],
        public array $own = [],
        public array $abort = [],
        public bool $hidden = false,
        public ?string $callback = null,
        public string $trampoline = '',
        public int $pos = PHP_INT_MAX,
        public array $needs = [],
    ) {}

    /** The same parameter at GIR position $pos (the C call keeps GIR's order). */
    public function at(int $pos): self
    {
        return clone($this, ['pos' => $pos]);
    }

    /** The same parameter with a PHP default; $decl where the C variable has to start with it. */
    public function withDefault(?string $default, ?string $decl = null): self
    {
        return clone($this, ['default' => $default, 'decl' => $decl ?? $this->decl]);
    }

    /** The same parameter with one more check after its conversion, which needs $header. */
    public function refusedIf(Refusal $check, Header $header): self
    {
        return clone($this, ['pre' => [...$this->pre, $check], 'needs' => [...$this->needs, $header]]);
    }
}

/**
 * A C out parameter: declared before the call, passed as `&name`, turned into a PHP value after.
 * kind long|bool|double are the scalars (the only kinds a vfunc thunk can fill), then string,
 * object, enum and boxed (a caller-allocated struct).
 */
final readonly class OutPlan
{
    /**
     * @param 'long'|'bool'|'double'|'string'|'object'|'enum'|'boxed' $kind
     * @param \Closure(string): list<string> $convert the value into the zval expression given
     * @param list<Header> $needs the headers the conversion uses
     */
    public function __construct(
        public string $name,
        public string $ctype,
        public string $init,
        public string $kind,
        public string $phpType,
        private \Closure $convert,
        public array $needs = [],
        public int $pos = PHP_INT_MAX,
    ) {}

    public function at(int $pos): self
    {
        return clone($this, ['pos' => $pos]);
    }

    /** The same out with another initial value (a vfunc's baseline starts at -1). */
    public function initialised(string $init): self
    {
        return clone($this, ['init' => $init]);
    }

    public function decl(): string
    {
        return $this->kind === 'boxed'
            ? "{$this->ctype} {$this->name}{};"
            : "{$this->ctype} {$this->name} = {$this->init};";
    }

    /** @return list<string> */
    public function toZval(string $zval): array
    {
        return ($this->convert)($zval);
    }
}

/**
 * The C call of a method: the expression, and what has to sit right next to it - what the callee
 * takes over just before ($before), the parameters' clean-up just after ($after), so neither has
 * to be undone on an early return. A constructor also carries how a PHP subclass is built
 * ($subtype, the subtype_new() call tried first) and whether GTK keeps the initial reference
 * ($isRoot).
 */
final readonly class CallSite
{
    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    public function __construct(
        public string $expr,
        public ?string $ctype = null,
        public array $before = [],
        public array $after = [],
        public ?string $subtype = null,
        public bool $isRoot = false,
    ) {}

    /**
     * The call as a statement of its own, its value assigned to $assign (`gpointer obj = `) or
     * dropped.
     *
     * @return list<string>
     */
    public function statement(string $assign = ''): array
    {
        return [...$this->before, "$assign{$this->expr};", ...$this->after];
    }

    /**
     * The call inside an expression: [lines to put first, the expression to use]. With clean-up
     * after it, the call is taken out into a `call_result` local first, so the clean-up runs
     * before the expression can return.
     *
     * @return array{list<string>, string}
     */
    public function value(): array
    {
        if ($this->after === []) {
            return [$this->before, $this->expr];
        }
        // the C return type from GIR ("GtkWidget*", "gboolean"); `auto` only when GIR has none
        $decl = $this->ctype !== null && $this->ctype !== '' ? preg_replace('/\s*\*$/', ' *', $this->ctype) : 'auto ';
        $decl = str_ends_with((string) $decl, '*') || str_ends_with((string) $decl, ' ') ? $decl : "$decl ";
        return [[...$this->before, "{$decl}call_result = {$this->expr};", ...$this->after], 'call_result'];
    }
}

/** What a member answers in PHP: the declared type, and the result handling around the call. */
final readonly class ReturnPlan
{
    /**
     * @param \Closure(CallSite): list<string> $render
     * @param list<Header> $needs the headers the result handling uses
     */
    public function __construct(
        public string $phpType,
        private \Closure $render,
        public ?string $docType = null,
        public array $needs = [],
    ) {}

    /** @return list<string> */
    public function body(CallSite $call): array
    {
        return ($this->render)($call);
    }
}

/**
 * A public method as the stub declares it. The smoke tests read these instead of parsing the
 * stub text back; an override's declaration line is parsed once, when it is loaded (parse()).
 */
final readonly class Signature
{
    /**
     * @param list<array{type: string, name: string, default: ?string}> $params
     * @param ?string $ret null for a constructor
     */
    public function __construct(
        public string $name,
        public array $params,
        public ?string $ret,
        public bool $static = false,
    ) {}

    /** `name(T $a, ?U $b = null): R`, as it follows `function` in the stub */
    public function declaration(): string
    {
        $params = array_map(
            fn(array $p): string => "{$p['type']} \${$p['name']}"
                . ($p['default'] !== null ? " = {$p['default']}" : ''),
            $this->params,
        );
        return "{$this->name}(" . implode(', ', $params) . ')' . ($this->ret !== null ? ": {$this->ret}" : '');
    }

    /**
     * An override's declaration (`public [static ]function name(T $a = d, ...)[: R]`); a line it
     * cannot read back exactly is refused rather than half understood.
     */
    public static function parse(string $line): self
    {
        if (!preg_match('/^public (static )?function (\w+)\(([^()]*)\)(?:: (\S+))?$/', $line, $m)) {
            throw new \RuntimeException("not a stub method declaration: $line");
        }
        $params = [];
        foreach (trim($m[3]) === '' ? [] : explode(', ', $m[3]) as $p) {
            if (!preg_match('/^(\S+) \$(\w+)(?: = (.+))?$/', $p, $pm)) {
                throw new \RuntimeException("parameter without a type: $p in $line");
            }
            // a default with ", " in it was split in two: its brackets or quotes do not pair up
            $d = $pm[3] ?? '';
            $unpaired = substr_count($d, '[') !== substr_count($d, ']')
                || substr_count($d, "'") % 2 === 1 || substr_count($d, '"') % 2 === 1;
            if ($unpaired) {
                throw new \RuntimeException("default split at a comma: $p in $line");
            }
            $params[] = ['type' => $pm[1], 'name' => $pm[2], 'default' => $pm[3] ?? null];
        }
        $sig = new self($m[2], $params, ($m[4] ?? '') !== '' ? $m[4] : null, $m[1] !== '');
        if ('public ' . ($sig->static ? 'static ' : '') . 'function ' . $sig->declaration() !== $line) {
            throw new \RuntimeException("stub method declaration does not read back: $line");
        }
        return $sig;
    }
}

/**
 * A header generated code may need beyond the ones every file of its kind includes. Plans
 * declare what their code uses; a file includes them in the order of the cases.
 */
enum Header: string
{
    case Enums = '"core/enums.h"';
    case Marshal = '"core/marshal.h"';
    case Collections = '"core/collections.h"';
    case GError = '"core/gerror.h"';
    case Variant = '"core/variant.h"';
    case Boxed = '"core/boxed.h"';
    case Fundamental = '"core/fundamental.h"';
    case Diagnostics = '"core/diagnostics.h"';
    case CairoContext = '"Cairo/CairoContext.h"';
    case ParamSpec = '"core/paramspec.h"';
    case Subtype = '"core/subtype.h"';
    case Error = '"core/error.h"';
    case Model = '"core/model.h"';
    case MainLoop = '"core/mainloop.h"';
    case Callback = '"core/callback.h"';
    case CairoGobject = '<cairo-gobject.h>';
    case GskRoundedRect = '"Gsk/GskRoundedRectType.h"';
    case PangoRectangle = '"Pango/PangoRectangleType.h"';
    case SnapshotStack = '"Gtk/GtkSnapshotStack.h"';
    case StdArray = '<array>';

    /**
     * What hand-written C++ (gen/overrides) declares nothing about: the identifiers that mean
     * a header is needed there. Generated code declares its needs instead.
     *
     * @return list<string>
     */
    public function markers(): array
    {
        return match ($this) {
            self::Enums => ['enum_'],
            self::Marshal => ['gtype_from_php_name', 'php_name_for_gtype'],
            self::Collections => ['strv_', 'glist_to_php', 'gslist_to_php', 'gptrarray_to_php', 'gtype_array_from_php'],
            self::GError => ['throw_gerror', 'gerror_from_php'],
            self::Variant => ['variant_to_php', 'php_to_variant', 'variant_of_handle'],
            self::Boxed => ['wrap_boxed', 'unwrap_boxed', 'boxed_class_for_type'],
            self::Fundamental => ['wrap_fundamental', 'unwrap_fundamental', 'fundamental_class_for_type',
                'fundamental_self', 'fundamental_adopt'],
            self::Diagnostics => ['check_text_iter', 'text_iter_buffer', 'QuietProbe'],
            self::CairoContext => ['wrap_cairo('],
            self::ParamSpec => ['wrap_param_spec'],
            self::Subtype => ['subtype_', 'php_counts_menu'],
            self::Error => ['report_pending_exception'],
            self::Model => ['menu_is_endless', 'menu_item_is_endless', 'model_count', 'model_announced', 'model_last_count',
                'stored_change_announced', 'link_ends', 'OwnLook', 'menu_twice_in_bar', 'menu_removes_own_page'],
            self::MainLoop => ['assert_gui_thread', 'RunningLoop'],
            self::Callback => ['callback_new', 'callback_install', 'callback_allows_change'],
            self::CairoGobject => ['CAIRO_GOBJECT_TYPE'],
            self::GskRoundedRect => ['PHPGTK_TYPE_GSK_ROUNDED_RECT'],
            self::PangoRectangle => ['PHPGTK_TYPE_PANGO_RECTANGLE'],
            self::SnapshotStack => ['snapshot_step', 'snapshot_arg_usable', 'SnapshotLoan'],
            self::StdArray => ['std::array'],
        };
    }

    /**
     * The headers hand-written C++ uses, by its code (comments and docblocks stripped, so a
     * docblock mentioning "variant" pulls nothing in).
     *
     * @return list<self>
     */
    public static function usedBy(string $code): array
    {
        $code = preg_replace(['#/\*.*?\*/#s', '#//.*$#m'], '', $code) ?? '';
        return array_values(array_filter(
            self::cases(),
            fn(self $h): bool => array_any($h->markers(), fn(string $m): bool => str_contains($code, $m)),
        ));
    }
}
