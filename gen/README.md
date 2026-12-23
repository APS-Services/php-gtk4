# gen/

- `gen_stub.php` — vendored from php-src (`/usr/lib/php/<api>/build/gen_stub.php`, PHP 8.5). Turns every
  `*.stub.php` into its `*_arginfo.h`. The local lines are fenced by `// php-gtk4 begin` and `// php-gtk4
  end`: the licence header, `reportFilePutContents()` failing on a file it cannot write, and `initPhpParser()`
  taking composer's `nikic/php-parser` (`vendor/`, the version `composer.lock` pins) instead of php-src's
  download of its own PHP-Parser. Without `vendor/` it stops with "run `composer install`" before it parses or
  writes anything; a header whose stub hash still matches needs no parser, so building from the committed
  headers needs neither. `./update-deps.sh --only=genstub` compares the file without its fences with php-src's
  copy line for line.
- `ide-stub.php` — derives `stubs/gtk4.php` (dummy bodies) from the stub source.
- `method-comments.php` — writes the comment block above every `ZEND_METHOD` from the stub's
  signature/docblock; `--check` also reports any other C++ function without a comment.
- `map-status.php` — rewrites the status column and the summary counts of `docs/GTK3-MAP.md`
  from the stub files (a row is ✅/🟡/❌ by whether its GTK 4 classes are declared; 🚫/⛔/🧩 rows,
  non-class rows and rows without a php-gtk3 counterpart stay as written, notes are never touched).
  A 🚫 row must name its excluded class first, no declared class and only classes GTK 4's GIR deprecates,
  a ⛔ row no class the GIR has, else the run fails. Run by `gir.php --install`; `--check` only reports,
  `--map=F` reads and rewrites F instead (`MapStatusTest` runs it on a copy).
- Hand-written and generated files share directories: `src/Gtk/Gtk.cpp` is the hand-written `Gtk4\Gtk`
  class, `src/Gtk/Gtk.stub.php` the *generated* per-namespace stub (same in `src/Gdk/`); the
  `GENERATED` header is the only distinction. An enum-only namespace (`src/Pango/`) has just the
  stub and its arginfo, no `.cpp`.
- `gir.php` — the GIR generator (gen/README.md), one program in eleven files: `gir.php`
  itself (`Generator`'s state, the pipeline and the CLI) plus `gir/config.php` (what is read, what
  is in scope, the per-member tables), `gir/model.php` (`Type`/`Param`/`Func`/`Node` and the naming
  helpers), `gir/loader.php` (the .gir files parsed into that model, `Gir::locate()`),
  `gir/type-map.php` (`TypeSet`: what is in scope; `TypeMap`: what a GIR type becomes in PHP, the
  ZPP line, the conversions both ways), `gir/plan.php` (what the type map hands the emitters, as
  readonly values: a `ParamPlan` per parameter with its conversion, its early returns as
  `Refusal`s and what the callee takes over, an `OutPlan` per out parameter, a `ReturnPlan` that
  places the call - a `CallSite` - into the result handling, the `Header`s each one's code uses,
  and a stub method's `Signature`), `gir/writer.php` (clang-format, write-only-on-change, the
  file list `report.md` prints), and the four emitters as traits of `Generator`:
  `gir/emit-class.php` (a GObject class, a GIR *fundamental* class onto `core/fundamental` -
  `emitFundamental()` - and the shared `method()`), `gir/emit-record.php` (boxed
  records, enums and flags), `gir/emit-vfunc.php` (thunks, installers and the native
  `vfunc_*()`), `gir/emit-tests.php` (the smoke test and the example skeleton). The emitters
  assemble plans and never edit the C they get back; a class includes the core headers its plans
  declare, and only hand-written overrides are searched for the identifiers that need one.
  `GeneratorTypeMapTest` pins the mappings and `GeneratorPlanTest` the plans one at a time; the
  `gen` stage proves the whole output.
  `gir.php` is still where a member's *fate* is decided - skip, override, emit. `php gen/gir.php --install` (what
  `./ci.sh --only=gen` runs and checks) reads the installed GIR files (`gir1.2-gtk-4.0`), takes
  `allowlist.txt` (+ parents, and the enums kept signatures use), and writes per GIR namespace
  `src/<Ns>/<Ns>.stub.php` and one `src/<Ns>/<Class>.cpp` per class, `src/gen_minit.inc` (the
  registration block, parents first), `src/gen_prototypes.h` + `src/gen_arginfo.h`,
  `src/gen_emit_guards.h` (`EMIT_GUARDS` from `gir/config.php`: what `emit()` refuses), an
  `examples/<Class>.php` skeleton for every class that has none yet (never overwritten) plus
  `examples/generated-sections.inc`, and `report.md` here (every skipped member with its reason).
  `--out=gen/out` previews the same into a scratch directory. Output is clang-formatted (`CLANG_FORMAT`,
  else the newest installed; none is an error, never unformatted output). Inputs:
  - `allowlist.txt` — `Ns.Name` per line, the classes/enums of the wave;
  - `handwritten.txt` — types the generator must know as parents/parameter types but never
    emits (`GObject.Object`, the boxed and fundamental handles);
  - `skip.txt` — `Ns.Type.member reason`: members deliberately not exposed; `Ns.Type.__construct`
    on an abstract class keeps its constructor private (no PHP subtypes: `GdkTexture` needs state
    only its factories set); `Ns.Type.vfuncs` emits no thunks, and on an interface it also means PHP
    cannot implement it - the PHP interface declares every method and `core/subtype` refuses a class
    that declares it without inheriting a native implementation (`GtkAccessible`: GTK needs a
    `GtkATContext` only it builds);
  - `ctor-props.txt` — `Ns.Type.param property`: constructor arguments that are construct
    properties under another name (`Gtk.Label.str label`), so `new MyLabel('x')` on a PHP subclass
    (its own GType, `src/core/subtype`) can apply them through `g_object_new()`; arguments that are
    no property at all are reported and leave that class without the subtype path;
  - `overrides/<Ns>.<Type>.<method>.cpp` — a complete `ZEND_METHOD` preceded by a docblock whose
    first line is the stub declaration (`public function x(...): T`); replaces the generated
    method or adds one GIR does not have (`Gtk.Box.get_children.cpp`). On an interface
    (`Gio.Action.activate.cpp`) it replaces the one shared implementation.
  - `overrides/<Ns>.<Type>.<method>.pre.cpp` / `.post.cpp` — code spliced into the *generated*
    method, for a guard or a bookkeeping line that needs no copy of the body (and so keeps every
    generated check, `check_display()` included). `.pre` runs after argument parsing and every
    generated check, before the callbacks are made and the C function is called; it sees the
    parsed and converted parameters (`self`, `<param>_o` for an object). When the conversions
    allocated something, the generator releases it before each `RETURN_THROWS()` of the hook, and
    refuses any other way out of it. `.post` runs right after the C call and the parameters'
    clean-up, before the generated result handling (so it tests the C result, `call_result` or
    the local the generated method names, for NULL itself); for a `GError` function only after
    the error check. Locals `.pre` declares are in scope there (`Pango.GlyphString.set_size`).
    `.post` is refused on `__construct` (no single call to follow). An optional leading docblock
    (in either file) replaces GIR's summary as the method's doc, and may be all there is in it
    (`Gtk.ListBox.set_sort_func.pre.cpp`). A hook next to a full override
    of the same method, or one for a method nothing generates, stops the generator.
    (`Gio.Task.return_int.pre.cpp` + `.post.cpp`, `Gtk.Popover.popup.pre.cpp`.)
  - `overrides/<Ns>.<Type>.cpp` — the class prelude: includes and file-static helpers (callback
    trampolines) emitted verbatim before the methods (`Gtk.CustomSorter.cpp`);
  - `NULLABLE_RETURNS` in `gir/config.php` — C identifier -> reason, for returns GIR calls
    non-null that really do answer NULL (`gtk_event_controller_get_widget()` before the
    controller is added to a widget). The declared return type is a promise the engine never
    verifies, so `TypeDeclarationTest` is what finds these;
  - `NON_NULLABLE_PARAMS` — `<C identifier>.<param>` -> reason, the same from the other side: a
    parameter GIR marks nullable that the function refuses with a `g_return_if_fail()` (the
    `GAsyncReadyCallback` of `gdk_clipboard_read_async()` and friends). Dropping the `?` makes
    null an ordinary TypeError;
  - `ARG_PRECONDITIONS` — what GLib asserts about the *arguments* after the type check (a position
  past the end, a minimum above the maximum, a name nothing answers to): a C predicate over the
  parsed parameters and `$this`, emitted before the call as a `ValueError` naming the argument.
  One rule needs no entry: a `GtkUnit` parameter refuses `GtkUnit::None` (but for
  `GtkPrintOperation::set_unit()`), which GTK cannot convert a length with.
- `PARAM_VALIDATOR_RULES` / `PARAM_VALIDATORS` / `SELF_PRECONDITIONS` — a string parameter GLib
  validates with a predicate of its own: by rule where the parameter means the same everywhere (a
  `g_dbus_*` `object_path`, any `detailed_action`), else per function (an application id, an absolute
  resource path): a `ValueError` naming the argument; a method whose object must be in a state
  (registered): a `LogicException`.
- `EMIT_GUARDS` — signals `emit()` refuses with a `LogicException` or `ValueError` because emitting them by
  hand ended the process: the ones GTK runs itself while it changes state (`realize`, `map`, `startup`),
  keybinding signals outside the state their handler needs, and arguments a class handler trusts (an iterator
  of another buffer). Filled from what `RobustnessTest`'s signal sweep finds.
- `SYNTHETIC_GTYPES` / `TYPE_MACROS` — a record GIR gives no GType (`GskRoundedRect`): the class is written by
  hand on `core/boxed` with a boxed GType of its own, and these tables let generated signatures use it.
- `ITERATED_BY_CALLBACKS` — the objects GTK iterates while a sort, filter, create or foreach callback
  runs (a `GtkListBox`, a `GtkCustomSorter`, the list models under them), and a `GMenuModel` while it
  answers for one of its items (or a menu around it does), and a list model or menu while a PHP handler of its
  `items-changed` runs ahead of a view connected after it: every method the class, a
  subclass or an implementer of a listed interface declares that is not a reader
  (`ITERATION_READERS`) asks `callback_allows_change()` (`src/core/callback.cpp`) first, a
  `LogicException` while such a callback runs, and a callback one of their methods takes marks `$this`
  busy (`callback_new(..., G_OBJECT(self))`, and a `BusyRun` in the trampoline until it returns to
  GTK). An override of such a method asks itself; the generator fails when it does not, or when the
  `BusyRun` is missing. Property writes ask in `core/action`.
- `ITERATING_VFUNCS` — the vfuncs GTK calls on a PHP subclass in the middle of an iteration (a PHP
  `GtkFilter`'s `vfunc_match()`, a `GMenu` subclass's `vfunc_get_item_link()`): their thunks hold a
  `BusyRun` for `$this`, as the trampolines do; `answered_table()` holds one for a menu's two table slots,
  and a busy menu refuses changes to every menu but one it built, and to no list model.
- `COUNTING_VFUNCS` — the slots GTK counts a model's items with: their thunks note the answer
  (`model_counted()`, `src/core/model.h`), so an `items-changed` that takes away more items than GTK
  was told of is refused, and on a list model one that leaves any view off the model's count now
  (`list_change_made()`). A binding call that asks for the count itself uses `model_count()`.
- `LINKING_VFUNCS` — the slot whose PHP answer GTK follows to another menu: its thunk drops one that
  leads back (`link_ends()`, `src/core/model.h`) and reports a `ValueError`.
- `MENU_WITHOUT_CYCLE` — emitted for every `GMenuModel` parameter outside `GMenu` and its items: a
  `ValueError` for a menu whose links lead back to itself. Property writes and GtkBuilder documents
  ask the same function (`menu_is_endless()`, `src/core/model.h`).
- `NEEDS_DISPLAY` — functions that need GTK's default display without being a widget's constructor
  or a dialog object's method that takes the parent window (`GtkBuilder`'s `add_*()`, what asks GDK
  about a portal). They and those two call `check_display()` (`src/php_gtk4.h`) right after argument
  parsing: an `\Error` before `Gtk::init()` or after one that returned false, where GTK would
  dereference a NULL `GtkSettings` or abort. A full override of one of them calls it itself (the
  generator cannot add it there); a pre hook keeps the generated call.
- `CHILD_PARAMS` / `SELF_UNPARENTED_OR` — widget parameters GTK requires in a place (a child of
  `$this`, a page of the notebook, a child of another parameter; `$this` unparented or under the
  given parent): a `LogicException` naming the argument, where GTK would CRITICAL and do nothing.
- `NOT_PLACED_PARAMS` / `SELF_PLACED_UNDER` — every widget parameter of a widget's method is refused
  (`LogicException`) when it is `$this` or one of its ancestors, since GTK hangs or crashes on a widget
  inside itself; the first table names the parameters that only point at a widget elsewhere (a mnemonic
  widget, a switcher's stack) or ask whether it is a child (`get_page()`, `page_num()`, `remove_child()`),
  the second the methods that put `$this` under the parameter (`set_parent()`), checked the other way
  round. Property writes and GtkBuilder documents refuse only the properties that place the widget
  (`phpgtk::property_places_widget()`).
- `ITER_BUFFERS` / `ITER_PARAMS` — the buffer a `GtkTextIter` argument has to belong to, by class, and the
  parameters that differ: a `ValueError` for another buffer's iterator or a stale one. A new class whose
  methods take an iterator needs a row; the generator fails without one. A stale `$this` is a
  `LogicException` in every `GtkTextIter` method but `ITER_STALE_SELF`'s. A vfunc thunk hands GTK's own
  iterator back what the override left in its copy (`phpgtk::text_iter_back()`).
- `STATEFUL_HANDLES` — a type whose object is in a state GTK asserts on but cannot be asked about
  (`GtkSnapshot`'s push/pop stack): hand-written hooks the generator calls before every method of
  the class, for every parameter of the type (checked, and lent for the C call), and around every
  vfunc that is handed one (`src/Gtk/GtkSnapshotStack.h`); a `LogicException` where GTK would abort.
- `PARAM_DOMAINS` — `<C identifier>.<param>` -> `[min, max]` (`null` for an open end, a float
    bound for a float check), for parameters whose function accepts less than their type
    (`gtk_calendar_set_month()`: 0..11). GTK states these as `g_return_if_fail()` — a CRITICAL and
    a call that silently does nothing — so the generator emits `check_domain()` /
    `check_domain_double()` after the type's own `check_range<T>()`, a `ValueError` naming the
    argument. Every bound is copied from the assertion GTK printed under `RobustnessTest`
    (`tests/robustness-criticals.txt`), never from documentation alone;
  - `RETURNS_HOLD_SELF` — C identifier -> reason, for members whose returned object keeps a bare
    pointer to the object it came from (`gtk_stack_get_pages()`, `gtk_widget_get_first_child()`
    on a composite widget). The emitted `object_hold_owner(return_value, ZEND_THIS)` makes the
    returned *handle* keep `$this`'s handle alive - the object counterpart of `BOXED_OWNERS`,
    held between handles so a parent already owning its child is not turned into a leak.
  - `RETURNS_OWNED_BY_SELF` — the same for a final class `$this` holds a reference on
    (`webkit_web_view_get_find_controller()`): `object_borrow_from_owner()` also gives the handle a
    plain reference instead of the toggle one, so the owner's GObject never holds the handle and
    no cycle runs through C.
  Every emitted parameter carries its argument checks: a `utf8` string gets
  `phpgtk::check_utf8()` (no embedded NUL, valid UTF-8 - a `filename` does not, it is bytes and
  `Z_PARAM_PATH_STR` already refuses the NUL), and an integer narrower than `zend_long` or
  unsigned gets `phpgtk::check_range<T>()`; both throw `ValueError` naming the argument.
  A boxed **record** (`glib:get-type`) in the allow-list becomes a value handle on `core/boxed`:
  public scalar fields are PHP properties (`@property` tags, read/write through the field table),
  GIR methods and constructors are emitted like a class's (`copy`/`free`/`ref`/`unref` are the
  handle's business and skipped), a plain struct without a `new` constructor gets one built from
  its fields; the registration `register_<Class>()` is generated too. **Out parameters** of scalar,
  string, object, enum and (caller-allocated) record type are returned - one out is the return
  value, several a list, a `gboolean` return with outs means "or null". **Callback parameters**
  with GIR scope `async` (released after one invocation) or `call` (released after the call) whose
  arguments convert become `callable` parameters with a generated trampoline (`GAsyncReadyCallback`
  of every `*_async`/`choose()`-style method). So does the callback of a `notified`-scope setter that
  takes null to drop it (`set_sort_func()`, `set_draw_func()`), also one that answers GTK with a bool,
  a comparison or a string: `callback_install()` (`src/core/callback.h`) installs, tracks and clears it.
  Any other `notified` callback, and one with untyped arguments (`GCompareDataFunc`), needs an override
  (its owner's clear function, its trampoline). An **interface** with vfuncs (`GListModel`, `GAction`)
  can be implemented from
  PHP: its PHP interface declares only the vfunc-backed methods, `core/subtype` adds the GTK
  interface to the implementing class' GType and generated thunks call the PHP methods of the same
  name; a thunk converts strings, scalars, enums, objects, registered boxed records, `GVariant`
  (a plain value) and `GVariantType` (a type string) in both directions, a `GVariant` return
  against the type the object declares for it where the interface has one (`VFUNC_VARIANT_TYPE`
  in `gen/gir/config.php`), and a borrowed return (`get_name()`'s `const char *`) is kept by the
  instance. The interface's *properties* (`GAction`'s `name`, `state`, ...) are overridden on the
  GType and routed to the PHP accessors of the same name (`GtkOrientable`, all property, is
  implementable for that reason alone; `GtkActionable`'s `action-target` goes to the
  `get/set_action_target_value()` the interface declares).
  Every GIR `<virtual-method>` of a non-final class whose types are in the closure becomes a
  thunk + installer (`vfunc_thunk_x`/`vfunc_install_x`, registered by `register_vfuncs_<Class>()`
  from `gen_minit.inc`) and a native `vfunc_x()` method for `parent::` chaining; the rest is
  reported. Interfaces in the allow-list are emitted once (`<Iface>.cpp`) and aliased into implementors
  with `@implementation-alias`; interfaces not in the allow-list are not declared on the class.
  Methods whose types fall outside the closure, callbacks, varargs, deprecated and post-4.14 API
  are skipped and reported, never emitted with a placeholder. Classes are never `abstract` in PHP
  (`wrap()` must instantiate them for whatever GTK hands back); a GIR-abstract class gets a public
  constructor that only works on a PHP subclass (`Error` on the native class) — a `skip.txt` entry
  for its `__construct` makes it private instead (`GdkTexture`).

## Conditional namespaces

A namespace whose library is a configure option - WebKit, JavaScriptCore and Soup behind
`--enable-gtk4-webkit` - is listed in `CONDITIONAL_NAMESPACES` (`gir/config.php`) with its feature
name, its config.h macro and the header its C API lives in. The generator treats it like any other
namespace (its `.gir` must be installed: `gir1.2-webkit-6.0` comes with `libwebkitgtk-6.0-dev`),
and gates what it emits: every `.cpp` of the namespace includes that header after `php_gtk4.h`,
its `#include` in `gen_arginfo.h` and its registration block in `gen_minit.inc` (with the
namespace's header, through `gen_prototypes.h`) sit under `#ifdef <macro>`, and its smoke tests
call `Features::requires()` so they skip in a build without the feature. What the generator cannot
do is leave the files out of the build: `config.m4` and `config.w32` exclude the directories from
their source glob without the flag, and `ci.sh` skips them in clang-tidy when the headers are
absent - `FeatureGateTest` keeps the five places in step.

## The GIR flow in one picture

```text
/usr/share/gir-1.0/*.gir          allowlist.txt  handwritten.txt  skip.txt  smoke-skip.txt  overrides/
            |                            |              |            |            |            |
            +----------------------------+--------------+------------+------------+------------+
                                         |
                              php gen/gir.php --install            (ci.sh --only=gen: no diff allowed)
                                         |
   src/<Ns>/<Ns>.stub.php   src/<Ns>/<Class>.cpp   src/gen_minit.inc   src/gen_prototypes.h   src/gen_arginfo.h
   tests/Generated/<Class>SmokeTest.php   examples/<Class>.php (skeleton, once)   examples/generated-sections.inc
   gen/report.md   docs/GTK3-MAP.md (status column, via map-status.php)   docs/INVENTORY.md
                                         |
                              ./ci.sh --only=stubs --fix           (gen_stub.php -> <Ns>_arginfo.h,
                                         |                          ide-stub.php -> stubs/gtk4.php)
                              ./ci.sh --only=build,test            (config.m4/config.w32 glob src/**/*.cpp)
```

Everything under the first line is committed with a `GENERATED by gen/gir.php` header and never
edited; `src/gtk4.cpp` only `#include`s `gen_minit.inc` after the hand-written registrations
(plus `gen_minit_defs.inc` at file scope, which holds one `register_<feature>_classes()` per
conditional namespace so MINIT does not grow a whole feature's registrations), and
`wrap()` finds generated classes through the GType registry like any other. Hand code lives in
`src/core/` (runtime) and `overrides/` (per method/class) — never in a generated file — so a rerun is
idempotent, down to the mtimes: the generator compares content and writes only what actually
changed, because rewriting identical files makes `make` recompile them (`GeneratorIdempotenceTest`
guards it).

Adding a class (a "wave"):

1. add `Ns.Type` to `allowlist.txt`, run `php gen/gir.php --install`;
2. read `report.md`: every skipped member is either accepted (`skip.txt`, with a reason) or gets an
   override;
3. `./ci.sh --only=stubs --fix`, then `./ci.sh --only=build,test`; a smoke round-trip GTK genuinely
   refuses goes to `smoke-skip.txt`, and a class whose default instance writes into the user's
   data (a persistent WebKit session) gets a factory in `SMOKE_FACTORIES` (`gir/config.php`);
4. turn the `examples/<Class>.php` skeleton into a visual page and list it in `Demo::SECTIONS`,
   write `tests/<Class>Test.php` for behaviour beyond the smoke test;
5. commit inputs and outputs together.

## Constructor ownership rule (for the generator)

Which `attach*()` a generated constructor emits is decided by the return type, not by GIR's
`transfer` (which is `none` for both `gtk_window_new()` and `gtk_button_new()`):

| constructor returns                              | emit          | why                                  |
|--------------------------------------------------|---------------|--------------------------------------|
| a `GInitiallyUnowned` subclass (floating)        | `attach_new()` | sinks the floating ref, handle owns it |
| a `GtkRoot` implementor (`GtkWindow`, …)         | `attach()`     | GTK's toplevel list owns the initial ref |
| a plain `GObject`, `transfer="full"`             | `attach_new()` | adopts the returned ref              |
| anything else                                    | error          | hand-write it in `overrides/`        |

`GtkRoot` is read from GIR (`implements`), never from a name list; `attach_new()` also catches a
root at runtime with a `diagnostic()`.

A static factory (`GtkButton::new_with_label()`) and every `transfer="full"` object result or out
parameter go through `wrap_new()`, which sinks a floating reference; everything else the caller does
not own (`transfer="none"` results, signal arguments) goes through `wrap()`, which only adds a plain
reference and leaves a floating one to whoever created the object.

Run everything via `./ci.sh --only=stubs [--fix]`.
