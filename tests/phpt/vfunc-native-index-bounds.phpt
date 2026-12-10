--TEST--
A native vfunc_*() bounds its index: one outside the menu or past the text is a ValueError, not a crash
--EXTENSIONS--
gtk4
--SKIPIF--
<?php require __DIR__ . '/skipif-display.inc'; ?>
--FILE--
<?php
// A .phpt, not PHPUnit: without the checks these calls end the process (GMenu read past its
// item array, SIGSEGV, or reached g_assert_not_reached(); GtkEntryBuffer inserted past the end of
// its text, SIGSEGV), and run-tests.php survives that where the suite would not.
use Gtk4\GMenu;
use Gtk4\Gtk;
use Gtk4\GtkEntryBuffer;

Gtk::init();

$menu = new class extends GMenu {};
$menu->append('One', 'app.one');
$buffer = new class ('hello', -1) extends GtkEntryBuffer {};
// the bound is the native item count: an override that claims more items reaches no further
$claiming = new class extends GMenu {
    public function vfunc_get_n_items(): int
    {
        return 5;
    }
};
$claiming->append('One', 'app.one');

$calls = [
    'link, one past the end' => fn() => $menu->vfunc_get_item_link(1, 'section'),
    'link, negative' => fn() => $menu->vfunc_get_item_link(-1, 'section'),
    'attribute, one past the end' => fn() => $menu->vfunc_get_item_attribute_value(1, 'label', null),
    'attribute, negative' => fn() => $menu->vfunc_get_item_attribute_value(-1, 'label', null),
    'link, past the items an override claims' => fn() => $claiming->vfunc_get_item_link(3, 'section'),
    'insert past the end of the text' => fn() => $buffer->vfunc_insert_text(6, 'x', 1),
];
foreach ($calls as $label => $call) {
    try {
        $call();
        echo "$label: accepted\n";
    } catch (\ValueError $e) {
        echo "$label: {$e->getMessage()}\n";
    }
}

// what fits still reaches the slot
var_dump($menu->vfunc_get_item_attribute_value(0, 'label', null));
var_dump($menu->vfunc_get_item_link(0, 'section'));
$buffer->vfunc_insert_text(5, '!', 1);
var_dump($buffer->get_text());
?>
--EXPECTF--
link, one past the end: %SGMenuModel::vfunc_get_item_link(): Argument #1 ($item_index) must be the position of an item the menu stores (parent::vfunc_get_n_items())
link, negative: %SGMenuModel::vfunc_get_item_link(): Argument #1 ($item_index) must be the position of an item the menu stores (parent::vfunc_get_n_items())
attribute, one past the end: %SGMenuModel::vfunc_get_item_attribute_value(): Argument #1 ($item_index) must be the position of an item the menu stores (parent::vfunc_get_n_items())
attribute, negative: %SGMenuModel::vfunc_get_item_attribute_value(): Argument #1 ($item_index) must be the position of an item the menu stores (parent::vfunc_get_n_items())
link, past the items an override claims: %SGMenuModel::vfunc_get_item_link(): Argument #1 ($item_index) must be the position of an item the menu stores (parent::vfunc_get_n_items())
insert past the end of the text: %SGtkEntryBuffer::vfunc_insert_text(): Argument #1 ($position) must be a position in the text, from 0 to its length
string(3) "One"
NULL
string(6) "hello!"
