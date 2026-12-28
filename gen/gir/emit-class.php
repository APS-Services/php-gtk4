<?php

// The class emitter: one generated `src/<Ns>/<Class>.cpp` and stub class per GObject class, method by
// method (`method()` is shared with the record and vfunc emitters).
// Split out of gen/gir.php (2026-09-05): a trait of Generator, moved verbatim, so `$this` and the
// class' helpers are what they were; gen/README.md has the map.

declare(strict_types=1);

namespace PhpGtk4\Gen;

trait EmitsClasses
{
    /** Nearest known ancestor's qualified name, or null when the chain has none. */
    private function resolveParent(Node $n): ?string
    {
        for ($p = $n->parent; $p !== null; $p = ($this->gir->types[$p] ?? null)?->parent) {
            if ($this->types->known($p)) {
                return $p;
            }
        }
        return null;
    }

    /**
     * The stub's method block and the public methods in it, in stub order.
     *
     * @param list<array{string, ?Signature}> $stubMethods text, and the signature of a public method
     * @return array{string, list<Signature>}
     */
    private static function stubBlock(array $stubMethods): array
    {
        return [
            implode("\n", array_column($stubMethods, 0)),
            array_values(array_filter(array_column($stubMethods, 1), fn(?Signature $s): bool => $s !== null)),
        ];
    }

    /**
     * @param list<string> $minit
     * @param list<string> $protos
     * @return array{string, string} stub section, cpp file
     */
    private function emitClass(Node $n, array &$minit, array &$protos): array
    {
        $php = phpClass($n);
        [$typeMacro, $castMacro] = macroParts($this->gir, $n);
        $parentQ = $this->resolveParent($n);
        $parentPhp = $parentQ !== null ? phpClass($this->gir->types[$parentQ]) : null;
        if ($n->kind === 'class' && $parentPhp === null) {
            $parentPhp = 'GObject';
        }
        $ifaces = [];
        // an interface's prerequisites that are interfaces become `extends` (GtkSelectionModel: GListModel)
        foreach ($n->kind === 'interface' ? $n->prerequisites : $n->implements as $i) {
            if ($this->types->known($i) && $this->gir->types[$i]->kind === 'interface') {
                // skip.txt `<Class>.implements:<Iface>`: the C object still is one, the PHP class does
                // not say so (an inherited method's signature is incompatible with the interface's).
                $key = $n->qname() . '.implements:' . $i;
                if (isset($this->skipList[$key])) {
                    $this->skip($n, "implements $i", 'skip.txt: ' . $this->skipList[$key]);
                    continue;
                }
                $ifaces[] = phpClass($this->gir->types[$i]);
            }
        }
        $isRoot = $this->implementsQ($n, 'Gtk.Root');

        $stubMethods = [];
        $cppMethods = [];
        $needs = $this->typeMap->macroNeeds($n);  // PHPGTK_SELF and the registration name it
        $handWritten = '';
        $subclassOnly = false;  // `new` works on a PHP subclass only (abstract in GTK)
        $seenNames = [];
        $overrides = $this->overrides[$n->qname()] ?? [];
        // An interface with vfuncs can be implemented from PHP (core/subtype): its PHP interface
        // then declares only the vfunc-backed methods (what an implementor must provide); the
        // utility methods (items_changed, get_object) exist on the generated implementors through
        // @implementation-alias, their C bodies still live in the interface's .cpp.
        // skip.txt `<Iface>.vfuncs`: PHP cannot implement it (core/subtype refuses), so it declares everything
        $ifaceVfuncs = $n->kind === 'interface' && !isset($this->skipList[$n->qname() . '.vfuncs'])
            ? array_map(fn($v) => $v->name, $n->vfuncs) : null;
        $declares = fn(string $name) => $ifaceVfuncs === null || $ifaceVfuncs === []
            || in_array($name, $ifaceVfuncs, true);
        foreach ($n->funcs as $f) {
            $phpNameOf = $f->kind === 'constructor' && $f->name === 'new' ? '__construct' : ($f->shadows ?? $f->name);
            if (isset($overrides[$phpNameOf])) {
                continue;  // emitted from the override below
            }
            if ($n->kind === 'interface' && $f->kind !== 'method') {
                $this->skip($n, $f->name, 'static function on an interface (PHP interfaces have no bodies)');
                continue;
            }
            $m = $this->method($n, $f, $typeMacro, $castMacro, $isRoot);
            if ($m === null) {
                continue;
            }
            [$phpName, $stubM, $cppM, $methodNeeds, $sig] = $m;
            if (isset($seenNames[$phpName])) {
                $this->skip($n, $f->name, "PHP name $phpName already taken");
                continue;
            }
            $seenNames[$phpName] = true;
            if ($declares($phpName)) {
                $stubMethods[] = [$stubM, $sig];
            }
            $cppMethods[] = $cppM;
            array_push($needs, ...$methodNeeds);
        }
        foreach ($overrides as $phpName => $o) {
            $seenNames[$phpName] = true;
            if (
                $this->changesIterated($n, $phpName) && !str_contains($o['stub'], 'static function')
                && !str_contains($o['cpp'], 'callback_allows_change(')
            ) {
                throw new \RuntimeException("override {$n->qname()}.$phpName changes an object of"
                    . ' ITERATED_BY_CALLBACKS and must call callback_allows_change() itself');
            }
            // an interface declares, it does not implement: `;` instead of `{}` in the stub
            if ($declares($phpName)) {
                $stubMethods[] = [
                    $n->kind === 'interface' ? substr($o['stub'], 0, -strlen(" {}\n")) . ";\n" : $o['stub'],
                    $o['sig'],
                ];
            }
            $cppMethods[] = $o['cpp'];
            $handWritten .= $o['cpp'];
        }
        if ($n->kind === 'class' && !isset($seenNames['__construct'])) {
            $seenNames['__construct'] = true;
            $why = $n->abstract ? 'is abstract in GTK' : 'has no constructor in GTK';
            // skip.txt "Ns.Type.__construct": abstract for GTK's own subclasses only (GdkTexture
            // needs internal state a factory sets; g_object_new() of a subtype aborts on 4.16+).
            $notSubclassable = isset($this->skipList[$n->qname() . '.__construct']);
            $displayCheck = isWidget($this->gir, $n) || in_array($n->qname() . '.__construct', NEEDS_DISPLAY, true)
                ? "  if (!check_display(\"$php::__construct()\")) RETURN_THROWS();\n" : '';
            if ($notSubclassable) {
                $this->skip($n, '__construct', 'skip.txt: ' . $this->skipList[$n->qname() . '.__construct']);
            }
            if (!$n->abstract && !$notSubclassable) {
                $needs[] = Header::Subtype;
                // Concrete, but GIR's `new` was unusable (varargs: gtk_alert_dialog_new(format, ...)):
                // g_object_new() with default properties, PHP subclasses through subtype_new().
                array_unshift($stubMethods, ["    /** A $php with default properties (GTK's own constructor is "
                    . "varargs-only; set the properties afterwards). */\n    public function __construct() {}\n",
                    new Signature('__construct', [], null)]);
                array_unshift($cppMethods, "/**\n * Gtk4\\$php::__construct()\n *\n"
                    . " * A $php with default properties (GTK's own constructor is varargs-only; set the\n"
                    . " * properties afterwards).\n */\n"
                    . "ZEND_METHOD({$this->ceName($php)}, __construct) {\n"
                    . "  ZEND_PARSE_PARAMETERS_NONE();\n"
                    . $displayCheck
                    . "  GObject *obj = subtype_new(ZEND_THIS, nullptr);\n"
                    . "  if (obj == nullptr) {\n"
                    . "    if (EG(exception) != nullptr) RETURN_THROWS();\n"
                    . "    obj = static_cast<GObject *>(g_object_new($typeMacro, nullptr));\n  }\n"
                    . '  ' . ($isRoot ? 'attach' : 'attach_new') . "(object_from_zval(ZEND_THIS), obj);\n}\n\n");
            } elseif ($n->final || $notSubclassable) {
                array_unshift($stubMethods, ["    /** $php $why: instances come from GTK, never from `new`. */\n"
                    . "    private function __construct() {}\n", null]);
                array_unshift($cppMethods, "/**\n * Gtk4\\$php::__construct()\n *\n"
                    . " * $php $why: instances come from GTK, never from `new`.\n */\n"
                    . "ZEND_METHOD({$this->ceName($php)}, __construct) {\n"
                    . "  // Private: never called (object_init_ex() in wrap() skips constructors).\n"
                    . "  ZEND_PARSE_PARAMETERS_NONE();\n}\n\n");
            } else {
                $needs[] = Header::Subtype;
                // public (a PHP subclass without its own constructor inherits it): `new GtkWidget()`
                // throws, `new MyWidget()` (a PHP subclass, its own GType through core/subtype.h)
                // works - that is how a widget is written in PHP.
                $subclassOnly = true;
                array_unshift($stubMethods, ["    /** $php $why: `new` only works on a PHP subclass "
                    . "(which gets its own GType). */\n    public function __construct() {}\n",
                    new Signature('__construct', [], null)]);
                array_unshift($cppMethods, "/**\n * Gtk4\\$php::__construct()\n *\n"
                    . " * $php $why: `new` only works on a PHP subclass (which gets its own GType).\n */\n"
                    . "ZEND_METHOD({$this->ceName($php)}, __construct) {\n"
                    . "  ZEND_PARSE_PARAMETERS_NONE();\n"
                    . $displayCheck
                    . "  GObject *obj = subtype_new(ZEND_THIS, nullptr);\n"
                    . "  if (obj == nullptr) {\n"
                    . "    if (EG(exception) == nullptr) {\n"
                    . "      zend_throw_error(nullptr, \"$php $why: subclass it in PHP (new MyClass())\");\n"
                    . "    }\n"
                    . "    RETURN_THROWS();\n  }\n"
                    . '  ' . ($isRoot ? 'attach' : 'attach_new') . "(object_from_zval(ZEND_THIS), obj);\n}\n\n");
            }
        }
        // Interface methods: one implementation per interface, aliased into the class - the
        // interfaces it implements and everything those require (a GtkSelectionModel is a
        // GListModel). An interface itself declares nothing of its prerequisites: PHP inherits
        // those through `extends`, and a body in an interface is not even valid PHP.
        $aliasIfaces = $n->kind === 'interface' ? [] : $ifaces;
        for ($ai = 0; $ai < count($aliasIfaces); $ai++) {
            $prereqs = $this->gir->types[$this->types->qOfPhp($aliasIfaces[$ai])]->prerequisites;
            foreach ($prereqs as $q) {
                if (!$this->types->known($q) || $this->gir->types[$q]->kind !== 'interface') {
                    continue;
                }
                $prereqPhp = phpClass($this->gir->types[$q]);
                if (!in_array($prereqPhp, $aliasIfaces, true)) {
                    $aliasIfaces[] = $prereqPhp;
                }
            }
        }
        foreach ($aliasIfaces as $iface) {
            $in = $this->gir->types[$this->types->qOfPhp($iface)];
            foreach ($in->funcs as $f) {
                if ($f->kind !== 'method') {
                    continue;
                }
                $phpName = $f->shadows ?? $f->name;
                if ($f->shadowedBy !== null || isset($seenNames[$phpName]) || !$this->methodEmittable($in, $f)) {
                    continue;
                }
                $aliasKey = $n->qname() . '.' . $phpName;
                if (isset($this->skipList[$aliasKey])) {  // an alias skipped on this class only
                    $this->skip($n, $phpName, 'skip.txt: ' . $this->skipList[$aliasKey]);
                    continue;
                }
                $seenNames[$phpName] = true;
                // an overridden interface method carries its own signature
                $sig = $this->overrides[$in->qname()][$phpName]['sig']
                    ?? $this->typeMap->stubSignature($in, $f, $phpName);
                if ($sig === null) {
                    continue;
                }
                $stubMethods[] = ["    /** @implementation-alias Gtk4\\$iface::$phpName */\n"
                    . "    public function {$sig->declaration()} {}\n", $sig];
            }
        }

        // ---- vfuncs: thunks + installers + native vfunc_<name>() methods (PHP subclasses, PLAN §2.6)
        // skip.txt `<Ns>.<Type>.vfuncs`: no thunks at all (Pango.Font: no PHP
        // subclass can be built, so no slot could be overridden)
        $noVfuncs = isset($this->skipList[$n->qname() . '.vfuncs']);
        if ($noVfuncs && $n->vfuncs !== []) {
            $this->skip($n, 'vfuncs', 'skip.txt: ' . $this->skipList[$n->qname() . '.vfuncs']);
        }
        if (($n->kind === 'class' && !$n->final || $n->kind === 'interface') && $n->vfuncs !== [] && !$noVfuncs) {
            [$vStub, $vCpp, $vReg, $vNeeds] = $this->emitVfuncs($n, $typeMacro, $castMacro, $seenNames);
            array_push($stubMethods, ...$vStub);
            array_push($cppMethods, ...$vCpp);
            array_push($needs, ...$vNeeds);
            if ($vReg !== '') {
                $cppMethods[] = $vReg;
                $protos[] = "void register_vfuncs_{$php}();";
                $this->vfuncMinit[] = "  register_vfuncs_{$php}();";
            }
        }

        // ---- stub
        $props = [];
        foreach ($n->props as $p) {
            // modern API only, like the methods: a deprecated property gets no tag (its getter and
            // setter are skipped too), so the stub does not promise what GTK asks nobody to use
            if ($p['deprecated'] !== null) {
                $this->skip($n, 'property ' . $p['name'], "deprecated ({$p['deprecated']})");
                continue;
            }
            // skip.txt `<Ns>.<Type>.property:<name>`: no @property tag (the GObject property is
            // still there, but the binding does not promise it - GTK 4.14's
            // GtkFixedLayoutChild:transform getter is broken)
            $propKey = $n->qname() . '.property:' . $p['name'];
            if (isset($this->skipList[$propKey])) {
                $this->skip($n, 'property ' . $p['name'], 'skip.txt: ' . $this->skipList[$propKey]);
                continue;
            }
            // nullable where to_gvalue() accepts null and a getter can answer it (an object, a
            // string, a boxed record, a variant); a scalar or enum property is never null, and
            // declaring it so made `$label->xalign = null` a runtime TypeError PHPStan could not see
            $scalar = $this->typeMap->phpType($p['type'], false);
            $kind = ($this->gir->types[$p['type']->name] ?? null)?->kind;
            $nullable = !in_array($scalar, ['int', 'float', 'bool'], true) && $kind !== 'enum' && $kind !== 'bitfield';
            $pt = $this->typeMap->phpType($p['type'], $nullable);
            if ($pt === null) {
                $this->skip($n, 'property ' . $p['name'], 'property type ' . $p['type']->name . ' not mappable');
                continue;
            }
            // the access PHPDoc can state: a read is what the getter answers, a write converts like
            // the setter's parameter; a write-only property (GtkTextTag's colour names) refuses a read
            $tag = match (true) {
                $p['readable'] && $p['writable'] => '@property',
                $p['readable'] => '@property-read',
                default => '@property-write',
            };
            $props[] = " * $tag $pt \$" . str_replace('-', '_', $p['name']);
        }
        $docLines = docLines(docSummary($n->doc), '');
        $head = '';
        if ($docLines !== [] || $props !== []) {
            $separator = $docLines !== [] && $props !== [] ? "\n *\n" : '';
            $head = "/**\n" . implode("\n", $docLines) . $separator . implode("\n", $props) . "\n */\n";
        }
        // Never `abstract`: wrap() instantiates the nearest registered PHP class for whatever
        // GTK hands back (a GdkMemoryTexture becomes a GdkTexture handle), and PHP refuses to
        // instantiate abstract classes. `new` on a GIR-abstract class (or one without a `new`
        // constructor) is refused by a private constructor instead - object_init_ex() skips it.
        $decl = ($n->kind === 'interface' ? 'interface ' : ($n->final ? 'final ' : '') . 'class ') . $php;
        if ($n->kind === 'class') {
            $decl .= " extends $parentPhp";
        }
        if ($ifaces !== []) {
            $decl .= ($n->kind === 'interface' ? ' extends ' : ' implements ') . implode(', ', $ifaces);
        }
        [$block, $sigs] = self::stubBlock($stubMethods);
        $stub = $head . "$decl\n{\n" . $block . "}\n";
        $this->classInfo[$php] = ['node' => $n, 'methods' => $sigs, 'subclassOnly' => $subclassOnly];

        // ---- cpp
        $joined = implode('', $cppMethods);
        $prelude = $this->preludes[$n->qname()] ?? '';
        $installsBusy = preg_match('/callback_new\([^;,]*,[^;,]*,|callback_install</', $prelude . $handWritten) === 1;
        // without a prelude the trampoline it installs is a generated one (Gtk.CustomFilter.__construct)
        if ($installsBusy && $prelude !== '' && !str_contains($prelude, 'BusyRun')) {
            throw new \RuntimeException("{$n->qname()}: a callback installed with a busy object needs a"
                . ' BusyRun in its trampoline (core/callback.h)');
        }
        $includes = $this->coreIncludes($n, ['"php_gtk4.h"', '"core/object.h"'], $needs, $handWritten, $prelude);
        $cpp = "// GENERATED by gen/gir.php from {$n->qname()} - do not edit (gen/overrides, gen/skip.txt).\n"
            . "// Gtk4\\$php\n"
            . implode("\n", array_map(fn($i) => "#include $i", $includes)) . "\n\nusing namespace phpgtk;\n\n"
            . ($this->preludes[$n->qname()] ?? '') . $joined;

        // ---- MINIT
        $ce = 'ce_' . $php;
        $args = [];
        if ($n->kind === 'class') {
            $args[] = 'ce_' . $parentPhp;
        }
        foreach ($ifaces as $i) {
            $args[] = 'ce_' . $i;
        }
        if ($n->kind === 'interface') {
            $minit[] = "  zend_class_entry *$ce = register_class_{$this->ceName($php)}(" . implode(', ', $args) . ');';
            // skip.txt `<Iface>.vfuncs`: core/subtype refuses a PHP implementation (same MINIT entry)
            $refuse = isset($this->skipList[$n->qname() . '.vfuncs'])
                ? "\n  phpgtk::refuse_php_implementation($typeMacro);" : '';
            $minit[] = "  phpgtk::register_interface(\"$php\", $ce, $typeMacro);" . $refuse;
            foreach ($n->funcs as $f) {
                if ($f->kind === 'method' && $f->shadowedBy === null && $this->methodEmittable($n, $f)) {
                    $protos[] = "ZEND_METHOD({$this->ceName($php)}, " . ($f->shadows ?? $f->name) . ');';
                }
            }
            // The fallback class (core/object.cpp fallback_for): what wrap() hands out for a
            // GTK-private class whose only registered face is this interface (GtkNotebookPages
            // -> GListModelObject). Every interface method, aliased; never constructed.
            $fb = $php . 'Object';
            $fbCe = 'ce_' . $fb;
            // INTERFACE_FALLBACK_BASE: the fallback extends a bound class when the implementations
            // are private subclasses of it (GdkToplevelObject extends GdkSurface).
            $fbBaseQ = INTERFACE_FALLBACK_BASE[$n->qname()] ?? null;
            $fbBase = $fbBaseQ === null ? 'GObject' : phpClass($this->gir->types[$fbBaseQ]);
            $minit[] = "  zend_class_entry *$fbCe = register_class_{$this->ceName($fb)}(ce_$fbBase, $ce);";
            $minit[] = "  phpgtk::register_interface_fallback($typeMacro, $fbCe);";
            $fbMethods = ["    /** Never called: these handles only come from wrap(). */\n"
                . "    private function __construct() {}\n"];
            // Every method the class has to have a body for: this interface's, plus the ones it
            // inherits from its prerequisites (GtkSelectionModel extends GListModel). A missing
            // one would leave the class abstract, and wrap() cannot instantiate that.
            $fbSeen = [];
            $fbSources = [$n];
            for ($i = 0; $i < count($fbSources); $i++) {
                foreach ($fbSources[$i]->prerequisites as $q) {
                    if ($this->types->known($q) && $this->gir->types[$q]->kind === 'interface') {
                        $fbSources[] = $this->gir->types[$q];
                    }
                }
            }
            foreach ($fbSources as $fbSource) {
                $fbPhp = phpClass($fbSource);
                foreach ($fbSource->funcs as $f) {
                    if (
                        $f->kind !== 'method' || $f->shadowedBy !== null
                        || !$this->methodEmittable($fbSource, $f)
                    ) {
                        continue;
                    }
                    $phpName = $f->shadows ?? $f->name;
                    // an overridden interface method carries its own signature (as above)
                    $sig = $this->overrides[$fbSource->qname()][$phpName]['sig']
                        ?? $this->typeMap->stubSignature($fbSource, $f, $phpName);
                    if ($sig === null || isset($fbSeen[$phpName])) {
                        continue;
                    }
                    $fbSeen[$phpName] = true;
                    $fbMethods[] = "    /** @implementation-alias Gtk4\\$fbPhp::$phpName */\n"
                        . "    public function {$sig->declaration()} {}\n";
                }
            }
            $fbDoc = $fbBaseQ === null
                ? " * The handle {@see GObject} wrapping falls back to for a GTK-internal class whose only\n"
                    . " * registered interface is {@see $php} - a private list model behind a `get_pages()`, for\n"
                    . " * instance. Not a GType of its own and never constructed; it is {@see $php} with a body.\n"
                : " * The handle for a {@see $fbBase} that is a {@see $php}: the implementations are\n"
                    . " * backend-private classes (X11, Wayland) GIR does not describe, so wrapping one answers\n"
                    . " * with this class, which is {@see $fbBase} plus {@see $php} with a body. Not a GType\n"
                    . " * of its own and never constructed.\n";
            $stub .= "\n/**\n" . $fbDoc . " *\n * @not-serializable\n */\n"
                . "final class $fb extends $fbBase implements $php\n{\n" . implode("\n", $fbMethods) . "}\n";
            $cpp .= "\n/**\n * Gtk4\\$fb::__construct()\n *\n"
                . " * Never called: these handles only come from wrap().\n */\n"
                . "ZEND_METHOD({$this->ceName($fb)}, __construct) {\n  ZEND_PARSE_PARAMETERS_NONE();\n}\n";
        } else {
            $minit[] = "  zend_class_entry *$ce = register_class_{$this->ceName($php)}(" . implode(', ', $args) . ');';
            $minit[] = "  phpgtk::register_class(\"$php\", $ce, $typeMacro);";
        }
        return [$stub, $cpp];
    }

    /**
     * The include block of a class: $includes, the header of a conditional namespace, and the
     * headers its generated methods declare they use ($needs) or its hand-written overrides
     * name ($handWritten, Header::usedBy()) - in Header's order, and nothing the class prelude
     * already includes.
     *
     * @param list<string> $includes
     * @param list<Header> $needs
     * @return list<string>
     */
    private function coreIncludes(Node $n, array $includes, array $needs, string $handWritten, string $prelude): array
    {
        // A conditional namespace's C API is not part of gtk.h (CONDITIONAL_NAMESPACES): its
        // header follows php_gtk4.h, before the core headers that may use its types.
        $own = CONDITIONAL_NAMESPACES[$n->ns]['include'] ?? null;
        if ($own !== null && !in_array($own, $includes, true)) {
            array_splice($includes, 1, 0, [$own]);
        }
        $needs = [...$needs, ...Header::usedBy($handWritten)];
        foreach (Header::cases() as $header) {
            $inc = $header->value;
            if (
                in_array($header, $needs, true) && !in_array($inc, $includes, true)
                && !str_contains($prelude, "#include $inc")
            ) {
                $includes[] = $inc;
            }
        }
        return $includes;
    }

    /**
     * A GIR class marked glib:fundamental (GskRenderNode and its subclasses): neither a GObject
     * nor a boxed record but a refcounted instance type with ref/unref functions of its own. The
     * PHP class is a handle on src/core/fundamental like the hand-written GdkEvent: methods and
     * factories as for any class, `new` adopts what the C constructor allocated (the type map's
     * fundamental_adopt() arm), no properties, no signals, no PHP subclassing (the class is final
     * unless an emitted class derives from it, and then its constructor is private).
     *
     * @param list<string> $minit
     * @param list<string> $protos
     * @return array{string, string} stub section, cpp text - both empty when not generated
     */
    private function emitFundamental(Node $n, array &$minit, array &$protos): array
    {
        $php = phpClass($n);
        [$typeMacro, $castMacro] = macroParts($this->gir, $n);
        $ctype = $n->ctype ?? $n->gtypeName ?? $n->name;
        $pair = $this->typeMap->fundamentalRefPair($n);
        if ($pair === null) {
            $this->skip($n, '*', 'fundamental type without ref/unref functions: not generated');
            return ['', ''];
        }
        [$refFn, $unrefFn, $rootCtype] = $pair;
        $parentQ = $this->resolveParent($n);
        $parentPhp = $parentQ !== null ? phpClass($this->gir->types[$parentQ]) : null;

        $stubMethods = [];
        $cppMethods = [];
        $needs = $this->typeMap->macroNeeds($n);  // the registration names the GType macro
        $handWritten = '';
        $seenNames = [];
        $overrides = $this->overrides[$n->qname()] ?? [];
        // fundamental_self() throws on a handle that never got an instance (a constructor that
        // failed), the counterpart of PHPGTK_BOXED_SELF.
        foreach ($n->funcs as $f) {
            // A method's instance parameter is typed as the root of the hierarchy (every render
            // node method takes a GskRenderNode *), so `self` is cast to what the call wants.
            $selfType = $f->selfCtype ?? $ctype;
            $selfLine = "  auto *self = static_cast<$selfType *>(fundamental_self(execute_data));\n"
                . '  if (self == nullptr) RETURN_THROWS();';
            $phpNameOf = $f->kind === 'constructor' && $f->name === 'new' ? '__construct' : ($f->shadows ?? $f->name);
            if (isset($overrides[$phpNameOf])) {
                continue;
            }
            if (in_array($f->name, ['ref', 'unref'], true) && $f->kind === 'method') {
                $this->skip($n, $f->name, 'memory management belongs to the handle (destructor)');
                continue;
            }
            $m = $this->method($n, $f, $typeMacro, $castMacro, false, [], [], null, $selfLine);
            if ($m === null) {
                continue;
            }
            [$phpName, $stubM, $cppM, $methodNeeds, $sig] = $m;
            if (isset($seenNames[$phpName])) {
                $this->skip($n, $f->name, "PHP name $phpName already taken");
                continue;
            }
            $seenNames[$phpName] = true;
            $stubMethods[] = [$stubM, $sig];
            $cppMethods[] = $cppM;
            array_push($needs, ...$methodNeeds);
        }
        foreach ($overrides as $phpName => $o) {
            $seenNames[$phpName] = true;
            $stubMethods[] = [$o['stub'], $o['sig']];
            $cppMethods[] = $o['cpp'];
            $handWritten .= $o['cpp'];
        }
        $ce = $this->ceName($php);
        if (!isset($seenNames['__construct'])) {
            $why = $n->abstract ? 'is abstract in GTK' : 'has no constructor in GTK';
            array_unshift($stubMethods, ["    /** $php $why: instances come from GTK, never from `new`. */\n"
                . "    private function __construct() {}\n", null]);
            array_unshift($cppMethods, "/**\n * Gtk4\\$php::__construct()\n *\n"
                . " * $php $why: instances come from GTK, never from `new`.\n */\n"
                . "ZEND_METHOD($ce, __construct) {\n"
                . "  // Private: never called (object_init_ex() in wrap_fundamental() skips constructors).\n"
                . "  ZEND_PARSE_PARAMETERS_NONE();\n}\n\n");
        }

        // ---- stub: final unless an emitted class derives from it (GskRenderNode)
        $isBase = false;
        foreach (array_keys($this->types->emit) as $q) {
            if (($this->gir->types[$q]->parent ?? null) === $n->qname()) {
                $isBase = true;
            }
        }
        $docLines = docLines(docSummary($n->doc), '');
        $head = "/**\n" . implode("\n", $docLines) . ($docLines !== [] ? "\n *\n" : '')
            . " * A handle on a refcounted GTK instance (neither a GObject nor a value type): the same\n"
            . " * instance wraps to the same handle while PHP holds it, and there is no PHP subclassing.\n"
            . " *\n * @not-serializable\n */\n";
        $decl = ($isBase ? '' : 'final ') . "class $php" . ($parentPhp !== null ? " extends $parentPhp" : '');
        [$block, $sigs] = self::stubBlock($stubMethods);
        $stub = $head . "$decl\n{\n" . $block . "}\n";
        $this->classInfo[$php] = ['node' => $n, 'methods' => $sigs, 'subclassOnly' => false];

        // ---- cpp: the ref/unref pair as the registry's untyped RefFn/UnrefFn, and the registration
        $registration = "namespace {\n\n// $refFn() as the fundamental registry's RefFn.\n"
            . "gpointer fundamental_ref(gpointer p) {\n  return $refFn(static_cast<$rootCtype *>(p));\n}\n\n"
            . "// $unrefFn() as the fundamental registry's UnrefFn.\n"
            . "void fundamental_unref(gpointer p) {\n  $unrefFn(static_cast<$rootCtype *>(p));\n}\n\n"
            . "}  // namespace\n\n"
            . "namespace phpgtk {\n// MINIT: bind the PHP class to $typeMacro on the fundamental registry.\n"
            . "void register_{$php}(zend_class_entry *ce) {\n"
            . "  register_fundamental(FundamentalClass{.type = $typeMacro, .ce = ce, .ref = fundamental_ref,"
            . " .unref = fundamental_unref});\n}\n}  // namespace phpgtk\n";
        $joined = implode('', $cppMethods);
        $prelude = $this->preludes[$n->qname()] ?? '';
        $includes = $this->coreIncludes(
            $n,
            ['"php_gtk4.h"', '"core/fundamental.h"', '"core/object.h"'],
            $needs,
            $handWritten,
            $prelude,
        );
        $cpp = "// GENERATED by gen/gir.php from {$n->qname()} - do not edit (gen/overrides, gen/skip.txt).\n"
            . "// Gtk4\\$php (fundamental handle)\n"
            . implode("\n", array_map(fn($i) => "#include $i", $includes)) . "\n\nusing namespace phpgtk;\n\n"
            . $prelude . $joined . $registration;

        // ---- MINIT: declaration/registration pair, the parent's ce_ first (minitText orders)
        $parentArg = $parentPhp !== null ? "ce_$parentPhp" : '';
        $minit[] = "  zend_class_entry *ce_$php = register_class_{$ce}($parentArg);";
        $minit[] = "  phpgtk::register_{$php}(ce_$php);";
        $protos[] = "namespace phpgtk {\nvoid register_{$php}(zend_class_entry *ce);\n}  // namespace phpgtk";
        return [$stub, $cpp];
    }

    /** A method that may change an object GTK iterates while one of its callbacks runs (ITERATED_BY_CALLBACKS). */
    private function changesIterated(Node $n, string $phpName): bool
    {
        return $this->gir->iteratedByCallbacks($n) && $phpName !== '__construct'
            && preg_match(ITERATION_READERS, $phpName) !== 1;
    }

    private function implementsQ(Node $n, string $q): bool
    {
        for ($c = $n; $c !== null; $c = $c->parent !== null ? ($this->gir->types[$c->parent] ?? null) : null) {
            if (in_array($q, $c->implements, true)) {
                return true;
            }
        }
        return false;
    }

    /** Cheap pre-check shared by class and interface emission (no report entry). */
    private function methodEmittable(Node $n, Func $f): bool
    {
        if ($this->methodSkipReason($n, $f) !== null) {
            return false;
        }
        // An override supplies its own signature, so a GIR one the type map cannot express
        // (GdkToplevel::set_icon_list's GList) is still a method - and still aliased onto
        // the implementing and fallback classes.
        return isset($this->overrides[$n->qname()][$f->shadows ?? $f->name])
            || $this->typeMap->stubSignature($n, $f, $f->shadows ?? $f->name) !== null;
    }

    private function methodSkipReason(Node $n, Func $f): ?string
    {
        $key = $n->qname() . '.' . $f->name;
        if (isset($this->skipList[$key])) {
            return 'skip.txt: ' . $this->skipList[$key];
        }
        if ($f->shadowedBy !== null) {
            return "shadowed by {$f->shadowedBy}";
        }
        if ($f->deprecated !== null) {
            return "deprecated ({$f->deprecated})";
        }
        if ($f->version !== null && version_compare($f->version, GTK_FLOOR, '>')) {
            return "since {$f->version} (> " . GTK_FLOOR . ')';
        }
        if ($f->varargs) {
            return 'varargs';
        }
        if (TypeMap::isNotifiedSetter($f) && $this->typeMap->callbackSignature($f->params[0]) !== null) {
            return null;
        }
        $closures = [];
        foreach ($f->params as $p) {
            $isCallback = ($this->gir->types[$p->type->name] ?? null)?->kind === 'callback';
            if ($p->scope !== null || str_ends_with($p->type->name, 'DestroyNotify') || $isCallback) {
                // async (one invocation, then released) and call (the duration of the call)
                // scopes are generated with a trampoline when the callback's arguments convert;
                // notified only on a setter that takes null (above): the others need their owner's
                // clear function - an override.
                if (
                    !in_array($p->scope, ['async', 'call'], true) || $p->closure === null
                    || $this->typeMap->callbackSignature($p) === null
                ) {
                    return 'callback parameter (needs an override)';
                }
                $closures[$p->closure] = true;
                continue;
            }
            if (in_array($p->type->name, ['gpointer', 'gconstpointer'], true)) {
                if (isset($closures[array_search($p, $f->params, true)])) {
                    continue;  // the callback's user_data slot
                }
                if ($p->name !== 'user_data') {
                    return 'gpointer parameter';
                }
            }
        }
        return null;
    }

    /**
     * @param list<string> $vfuncPre lines for a native vfunc_<name>() method (after `self`)
     * @param list<string> $vfuncChecked its empty-slot answer, emitted after the argument checks
     * @param list<OutPlan>|null $presetOuts out mappings replacing the mapped ones
     * @return array{string, string, string, list<Header>, Signature}|null php name, stub method,
     *         cpp method, the headers the cpp method uses, the stub method's signature
     */
    private function method(
        Node $n,
        Func $f,
        string $typeMacro,
        string $castMacro,
        bool $isRoot,
        array $vfuncPre = [],
        array $vfuncChecked = [],
        ?array $presetOuts = null,
        ?string $selfLine = null,
    ): ?array {
        $reason = $this->methodSkipReason($n, $f);
        if ($reason !== null) {
            $this->skip($n, $f->name, $reason);
            return null;
        }
        if ($f->kind === 'constructor' && $f->name === 'new') {
            $phpName = '__construct';
        } else {
            $phpName = $f->shadows ?? $f->name;
        }
        $mapped = $this->typeMap->mapParams($n, $f);
        if (is_string($mapped)) {
            $this->skip($n, $f->name, $mapped);
            return null;
        }
        [$ins, $outs] = $mapped;
        if ($presetOuts !== null) {
            $outs = $presetOuts;
        }
        $retMap = $this->typeMap->retMapping($n, $f, $outs);
        if (is_string($retMap)) {
            $this->skip($n, $f->name, $retMap);
            return null;
        }

        // ---- stub signature (hidden entries - a callback's user_data - are not PHP parameters)
        $visible = array_values(array_filter($ins, fn(ParamPlan $p): bool => !$p->hidden));
        $static = $f->kind !== 'method' && $phpName !== '__construct';
        $signature = $this->typeMap->signature($phpName, $ins, $phpName === '__construct' ? null : $retMap, $static);
        $doc = trim(docSummary($f->doc) . ' ' . (METHOD_NOTES[$n->qname() . '.' . $f->name] ?? ''));
        $docTags = [];
        if ($retMap->docType !== null) {
            $docTags[] = '@return ' . $retMap->docType;
        }
        // gen/overrides/<Ns>.<Type>.<method>.pre.cpp / .post.cpp: spliced in below; a docblock
        // there is the method's doc instead of GIR's summary
        $hook = $this->hooks[$n->qname()][$phpName] ?? [];
        if ($hook !== [] && $vfuncChecked !== []) {
            // the empty-slot answer returns before the call, past a pre hook and around a post one
            throw new \RuntimeException("gen/overrides hook for {$n->qname()}.$phpName: a native vfunc "
                . 'method takes no hook; write a full override');
        }
        $hookDoc = trim(($hook['pre']['doc'] ?? '') . "\n\n" . ($hook['post']['doc'] ?? ''));
        $docRows = fn(string $indent): array => $hookDoc === ''
            ? docLines($doc, $indent)
            : array_map(fn($l) => rtrim("$indent * $l"), explode("\n", $hookDoc));
        $stubDoc = '';
        $dl = $docRows('    ');
        if ($docTags === [] && $hookDoc === '' && count($dl) === 1 && strlen($doc) <= 90) {
            $stubDoc = "    /** $doc */\n";
        } elseif ($dl !== [] || $docTags !== []) {
            $stubDoc = "    /**\n" . implode("\n", $dl) . ($dl !== [] && $docTags !== [] ? "\n     *\n" : '')
                . implode("\n", array_map(fn($t) => "     * $t", $docTags)) . "\n     */\n";
        }
        $sig = $signature->declaration();
        $body = $n->kind === 'interface' ? ";\n" : " {}\n";
        $stub = $stubDoc . '    public ' . ($static ? 'static ' : '') . "function $sig" . $body;

        // ---- cpp
        $php = phpClass($n);
        $lines = [];
        $lines[] = '/**';
        $lines[] = ' * ' . ($static ? 'static ' : '') . "Gtk4\\$php::$sig";
        if ($doc !== '' || $hookDoc !== '') {
            $lines[] = ' *';
            array_push($lines, ...$docRows(''));
        }
        $lines[] = ' */';
        $lines[] = "ZEND_METHOD({$this->ceName($php)}, $phpName) {";
        $required = count(array_filter($visible, fn(ParamPlan $p): bool => $p->default === null));
        foreach ($visible as $p) {
            $lines[] = '  ' . $p->decl;
        }
        if ($visible === []) {
            $lines[] = '  ZEND_PARSE_PARAMETERS_NONE();';
        } else {
            $lines[] = "  ZEND_PARSE_PARAMETERS_START($required, " . count($visible) . ')';
            $optionalOpened = false;
            foreach ($visible as $p) {
                if ($p->default !== null && !$optionalOpened) {
                    $lines[] = '  Z_PARAM_OPTIONAL';
                    $optionalOpened = true;
                }
                $lines[] = '  ' . $p->zpp;
            }
            $lines[] = '  ZEND_PARSE_PARAMETERS_END();';
        }
        // GTK's dialog objects (GtkFileDialog, GtkAlertDialog, ...) build their window, or a portal
        // request for one, in every method that takes the parent window
        $opensDialog = $n->ns === 'Gtk' && str_ends_with($n->name, 'Dialog')
            && array_filter($visible, fn(ParamPlan $p): bool => $p->phpName === 'parent') !== [];
        if (($f->kind === 'constructor' && isWidget($this->gir, $n)) || $opensDialog
            || in_array($f->cid, NEEDS_DISPLAY, true)) {
            $lines[] = "  if (!check_display(\"$php::$phpName()\")) RETURN_THROWS();";
        }
        $callArgs = [];
        if ($f->kind === 'method') {
            $lines[] = $selfLine ?? "  {$n->ctype} *self = PHPGTK_SELF({$n->ctype}, $typeMacro);";
            array_push($lines, ...array_map(fn($l) => "  $l", $vfuncPre));
            $callArgs[] = 'self';
        }
        $iterSelf = $f->kind === 'method' && $n->qname() === 'Gtk.TextIter'
            && !in_array($f->cid, ITER_STALE_SELF, true);
        if ($iterSelf) {
            $lines[] = "  if (!phpgtk::check_text_iter_self(self, \"$phpName\")) RETURN_THROWS();";
        }
        // The callbacks are made after every check below, and what a callee takes over (a
        // transfer-full reference or copy, 'own') right before the call: neither can fail, and a
        // check that throws after them would have to give them back. What the other conversions
        // allocated, a later refusal releases itself ($released: the parameter's 'post', as the
        // normal path does after the call, and its 'abort', what the callee would have freed);
        // a parameter's own from the refusal on that its plan marks (Refusal::$releasesCleanup).
        $released = [];
        foreach ($ins as $p) {
            if ($p->callback !== null) {
                continue;
            }
            $cleanup = [...$p->post, ...$p->abort];
            foreach ($p->pre as $l) {
                $rendered = $l instanceof Refusal
                    ? $l->lines([...$released, ...($l->releasesCleanup ? $cleanup : [])])
                    : [$l];
                array_push($lines, ...array_map(fn(string $x): string => "  $x", $rendered));
            }
            array_push($released, ...$cleanup);
        }
        // a native vfunc_<slot>()'s cid (klass-><slot>) is the same in every class with that slot:
        // `<Ns>.<Type>.vfunc_<slot>` names one class's
        $typeKey = $n->qname() . '.' . $f->name;
        $preconditionKey = str_starts_with($f->cid, 'klass->') && isset(ARG_PRECONDITIONS[$typeKey])
            ? $typeKey : $f->cid;
        $preconditions = ARG_PRECONDITIONS[$preconditionKey] ?? [];
        // GtkUnit::None is no unit to convert a length with: GTK warns "Unsupported unit" and goes
        // on in points. A print operation's set_unit() is no conversion, and None its default.
        foreach ($visible as $i => $v) {
            if ($v->phpType === 'GtkUnit' && $f->cid !== 'gtk_print_operation_set_unit') {
                $preconditions[] = [$i + 1, "{$v->phpName}_v != GTK_UNIT_NONE", 'must not be GtkUnit::None'];
            }
            // GMenu, GMenuItem and GMenuModel store a menu; everything else shows or exports it
            if (ltrim($v->phpType, '?') === 'GMenuModel' && !str_starts_with($n->qname(), 'Gio.Menu')) {
                [$predicate, $wording] = MENU_WITHOUT_CYCLE;
                $preconditions[] = [$i + 1, sprintf($predicate, $v->phpName), $wording];
            }
        }
        // the same releases inside a top-level `if` block of the method
        $releasedInBlock = array_map(fn(string $l): string => "    $l", $released);
        // first, as emit() does: a check may ask the object, a menu walk its overrides, which call this again
        if ($f->kind === 'method' && $this->changesIterated($n, $phpName)) {
            $lines[] = '  if (!callback_allows_change(G_OBJECT(self))) {';
            array_push($lines, ...$releasedInBlock);
            $lines[] = '    RETURN_THROWS();';
            $lines[] = '  }';
        }
        foreach ($preconditions as $i => [$argNum, $predicate, $wording]) {
            // a named bool rather than `if (!(a || b))`: clang-tidy would rewrite the latter
            $lines[] = "  const bool precondition_$i = $predicate;";
            $lines[] = "  if (!precondition_$i) {";
            array_push($lines, ...$releasedInBlock);
            $lines[] = "    zend_argument_value_error($argNum, \"$wording\");";
            $lines[] = '    RETURN_THROWS();';
            $lines[] = '  }';
        }
        foreach ($f->kind === 'method' ? SELF_PRECONDITIONS[$f->cid] ?? [] : [] as $i => [$predicate, $wording]) {
            $holds = $i === 0 ? 'state_holds' : "state_holds_$i";
            $lines[] = "  const bool $holds = $predicate;";
            $lines[] = "  if (!$holds) {";
            array_push($lines, ...$releasedInBlock);
            // what a PHP answer inside the check threw (Rethrow mode) is the call's exception
            $lines[] = '    if (EG(exception) == nullptr) {';
            $lines[] = '      zend_throw_exception_ex(spl_ce_LogicException, 0, "%s(): ' . $wording . '",';
            $lines[] = '                              ZSTR_VAL(EX(func)->common.function_name));';
            $lines[] = '    }';
            $lines[] = '    RETURN_THROWS();';
            $lines[] = '  }';
        }
        $selfHook = STATEFUL_HANDLES[$n->qname()]['self'] ?? null;
        if ($f->kind === 'method' && $selfHook !== null) {
            $lines[] = "  if (!$selfHook(self, \"$phpName\")) {";
            array_push($lines, ...$releasedInBlock);
            $lines[] = '    RETURN_THROWS();';
            $lines[] = '  }';
        }
        if ($f->kind === 'method' && isset(SELF_UNPARENTED_OR[$f->cid])) {
            $parent = SELF_UNPARENTED_OR[$f->cid] . '_o';
            $lines[] = '  if (gtk_widget_get_parent(GTK_WIDGET(self)) != nullptr &&';
            $lines[] = "      gtk_widget_get_parent(GTK_WIDGET(self)) != GTK_WIDGET($parent)) {";
            array_push($lines, ...$releasedInBlock);
            $lines[] = '    zend_throw_exception_ex(spl_ce_LogicException, 0,';
            $lines[] = '                            "%s(): this %s already has a parent, and not the one given",';
            $lines[] = '                            ZSTR_VAL(EX(func)->common.function_name),';
            $lines[] = '                            G_OBJECT_TYPE_NAME(self));';
            $lines[] = '    RETURN_THROWS();';
            $lines[] = '  }';
        }
        if (($hook['pre']['code'] ?? '') !== '') {
            // after every generated check, before the callbacks are made; what the conversions
            // allocated is released before each RETURN_THROWS() of the hook
            $pre = $hook['pre']['code'];
            if ($released !== []) {
                if (hookLeaves(hookThrowsReplaced($pre, ''))) {
                    throw new \RuntimeException("{$n->qname()}.$phpName.pre.cpp: only RETURN_THROWS() can "
                        . 'leave a method whose conversions allocate (it releases them); write a full override');
                }
                $release = "{\n" . implode("\n", $released) . "\n  RETURN_THROWS();\n}";
                $pre = hookThrowsReplaced($pre, $release);
            }
            array_push($lines, ...array_map(fn($l) => "  $l", explode("\n", $pre)));
        }
        $owned = [];
        $posts = [];
        foreach ($ins as $p) {
            if ($p->callback !== null) {
                foreach ($p->pre as $l) {
                    $lines[] = '  ' . (is_string($l) ? $l : throw new \LogicException('a callable is never refused'));
                }
            }
            array_push($owned, ...$p->own);
            array_push($posts, ...$p->post);
        }
        // A native vfunc's empty-slot answer goes here, after every argument check: a slot GTK
        // left NULL is a no-op, but the arguments still have to be what the slot would take. It
        // returns early, so what the conversions allocated (a GError) is released there too.
        if ($vfuncChecked !== []) {
            $aborts = array_merge(...array_map(fn(ParamPlan $p): array => $p->abort, $ins));
            $releasedHere = array_map(fn(string $l): string => "  $l", [...$posts, ...$aborts]);
            $vfuncChecked = [$vfuncChecked[0], ...$releasedHere, ...array_slice($vfuncChecked, 1)];
        }
        array_push($lines, ...array_map(fn($l) => "  $l", $vfuncChecked));
        foreach ($outs as $o) {
            $lines[] = '  ' . $o->decl();
        }
        // The C call keeps GIR's parameter order: out parameters are not necessarily
        // trailing (gtk_text_view_get_iter_at_position(self, &iter, &trailing, x, y)).
        $ordered = array_merge(
            array_map(fn(ParamPlan $p): array => ['pos' => $p->pos, 'carg' => $p->carg], $ins),
            array_map(fn(OutPlan $o): array => ['pos' => $o->pos, 'carg' => "&{$o->name}"], $outs),
        );
        usort($ordered, fn($a, $b) => $a['pos'] <=> $b['pos']);
        foreach ($ordered as $e) {
            $callArgs[] = $e['carg'];
        }
        if ($f->throws) {
            $lines[] = '  GError *error = nullptr;';
            $callArgs[] = '&error';
        }
        // only a GObject class has PHP subclasses with GTypes of their own (records and
        // fundamentals are final)
        $subtype = $phpName === '__construct' && $posts === [] && $n->kind === 'class' && !$n->fundamental
            ? $this->subtypeCall($n, $f, $ins) : null;
        // What the callee takes over is taken right before it is called: on a PHP subclass the
        // constructor goes through g_object_new(), which copies or refs the values itself.
        // A pending Throwable (Rethrow mode, a callback threw inside the call) propagates by
        // itself once this method returns - Zend checks EG(exception) after every internal
        // call - so no explicit check; only parameter clean-up has to run right after the call.
        // A post hook follows the call and the parameter clean-up, before the generated result
        // handling; with a GError, after the check of it.
        $hookPost = isset($hook['post']) ? explode("\n", $hook['post']['code']) : [];
        if ($hookPost !== [] && $phpName === '__construct') {
            throw new \RuntimeException("{$n->qname()}.__construct.post.cpp: a constructor has no single "
                . 'call to follow (subtype_new() or the C constructor); write a full override');
        }
        if (hookLeaves($hook['post']['code'] ?? '')) {
            // the result handling after it frees a transferred result and the out parameters
            throw new \RuntimeException("{$n->qname()}.$phpName.post.cpp: a post hook cannot leave the "
                . 'method; write a full override');
        }
        $call = new CallSite(
            (TypeMap::isNotifiedSetter($f) ? "callback_install<{$f->cid}>" : $f->cid) . '(' . implode(', ', $callArgs) . ')',
            $f->ret->ctype,
            before: $owned,
            after: $f->throws ? $posts : [...$posts, ...$hookPost],
            subtype: $subtype,
            isRoot: $isRoot,
        );
        $body = $retMap->body($call);
        if ($f->throws && !in_array('  throw_gerror(error);', $body, true)) {
            // a return arm without throwCheck() answered a failure with null and leaked the GError
            throw new \LogicException("{$f->cid}: `throws`, but its return handling never checks the GError");
        }
        if ($hookPost !== [] && $f->throws) {
            // the top-level check throwCheck() emits, not one nested in a block of the result handling
            $at = array_search('  throw_gerror(error);', $body, true);
            if (!is_int($at) || ($body[$at + 2] ?? null) !== '}') {
                throw new \LogicException("{$f->cid}: no GError check to put the post hook after");
            }
            array_splice($body, $at + 3, 0, $hookPost);
        }
        foreach ($body as $l) {
            $lines[] = '  ' . $l;
        }
        $lines[] = '}';
        $trampolines = implode('', array_map(fn(ParamPlan $p): string => $p->trampoline, $ins));
        if ($hook !== []) {
            $this->hooksUsed[$n->qname() . '.' . $phpName] = true;
        }
        $needs = [
            ...array_merge([], ...array_map(fn(ParamPlan $p): array => $p->needs, $ins)),
            ...array_merge([], ...array_map(fn(OutPlan $o): array => $o->needs, $outs)),
            ...$retMap->needs,
            ...($subtype !== null ? [Header::Subtype] : []),
            ...($f->kind === 'method' && $selfHook !== null ? [Header::SnapshotStack] : []),
            ...($iterSelf ? [Header::Diagnostics] : []),
            ...($f->kind === 'method' && $this->changesIterated($n, $phpName) ? [Header::Callback] : []),
            // hand-written, so it declares nothing: searched like an override - the hooks and the
            // config.php predicates pasted into the method
            ...Header::usedBy(implode("\n", [
                $hook['pre']['code'] ?? '',
                $hook['post']['code'] ?? '',
                ...array_column($preconditions, 1),
                ...array_column($f->kind === 'method' ? SELF_PRECONDITIONS[$f->cid] ?? [] : [], 0),
            ])),
        ];
        return [$phpName, $stub, $trampolines . implode("\n", $lines) . "\n\n", $needs, $signature];
    }

    /**
     * The subtype_new() call for a constructor: every parameter must be a construct property of
     * the class (by name, `_` -> `-`) or mapped in gen/ctor-props.txt; otherwise a PHP subclass
     * of this class cannot be built through `new` (reported, plain wrapper subclass as before).
     *
     * @param list<ParamPlan> $ins
     */
    private function subtypeCall(Node $n, Func $f, array $ins): ?string
    {
        $props = [];
        for ($q = $n->qname(); $q !== null; $q = $this->gir->types[$q]->parent ?? null) {
            $node = $this->gir->types[$q] ?? null;
            if ($node === null) {
                break;
            }
            foreach ($node->props as $p) {
                $props[$p['name']] = true;
            }
            foreach ($node->implements as $i) {  // interface properties (GtkOrientable::orientation)
                foreach ($this->gir->types[$i]->props ?? [] as $p) {
                    $props[$p['name']] = true;
                }
            }
        }
        $args = [];
        foreach ($ins as $p) {
            $name = $p->phpName;
            $prop = $this->ctorProps[$n->qname()][$name] ?? str_replace('_', '-', $name);
            if (!isset($props[$prop])) {
                $this->skip($n, 'PHP subclasses', "constructor argument $name is not a construct property "
                    . '(map it in gen/ctor-props.txt); `new` on a PHP subclass builds a plain ' . phpClass($n));
                return null;
            }
            $args[] = "\"$prop\"";
            $args[] = $p->carg;
        }
        $args[] = 'nullptr';
        return 'subtype_new(ZEND_THIS, ' . implode(', ', $args) . ')';
    }
}
