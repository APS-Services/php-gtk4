--TEST--
GApplication::run(): an argv element whose __toString() throws stops run() before it starts
--EXTENSIONS--
gtk4
--FILE--
<?php
// run() used to convert argv with zval_get_string(), which answers "" when __toString()
// throws: the application then ran with the exception pending, where no handler can run PHP,
// and GIO tried to open "" as a file. If that comes back, the warning GIO prints breaks the
// expected output here; inside PHPUnit it would be lost, because Zend does not call a user
// error handler while an exception is pending.
use Gtk4\GApplication;
use Gtk4\GApplicationFlags;

$thrower = new class {
    public function __toString(): string
    {
        throw new RuntimeException('no string today');
    }
};
$app = new GApplication('org.phpgtk4.phpt.argv' . getmypid(), GApplicationFlags::NON_UNIQUE);
$app->connect('startup', static function (): void {
    echo "startup ran\n";
});
try {
    $app->run(['prog', $thrower]);
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
echo "done\n";
?>
--EXPECT--
no string today
done
