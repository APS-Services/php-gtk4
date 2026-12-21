<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GError;
use Gtk4\GKeyFile;
use Gtk4\GtkPageSetup;
use Gtk4\GtkPaperSize;
use Gtk4\GtkUnit;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GLib's .ini-shaped file, which is how GTK's print settings, page setup and paper size are
 * stored and read back.
 */
final class KeyFileTest extends GtkTestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = sys_get_temp_dir() . '/php-gtk4-keyfile-' . getmypid() . '.ini';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function testValuesRoundTripThroughGroupsAndKeys(): void
    {
        $file = new GKeyFile();
        $file->set_string('Printer', 'name', 'Laser');
        $file->set_integer('Printer', 'copies', 3);
        $file->set_boolean('Printer', 'duplex', true);
        $file->set_double('Printer', 'scale', 1.5);

        self::assertSame('Laser', $file->get_string('Printer', 'name'));
        self::assertSame(3, $file->get_integer('Printer', 'copies'));
        self::assertTrue($file->get_boolean('Printer', 'duplex'));
        self::assertSame(1.5, $file->get_double('Printer', 'scale'));
        self::assertSame('Printer', $file->get_start_group());
        self::assertTrue($file->has_group('Printer'));
        self::assertTrue($file->has_key('Printer', 'copies'));
        self::assertFalse($file->has_key('Printer', 'nothing'));
        self::assertSame(['Printer'], $file->get_groups());
        self::assertSame(['name', 'copies', 'duplex', 'scale'], $file->get_keys('Printer'));
    }

    /** to_data() is the document as text, and load_from_data() reads it back. */
    public function testTheDocumentRoundTripsThroughItsText(): void
    {
        $file = new GKeyFile();
        $file->set_string('Section', 'key', 'value');

        $text = $file->to_data();
        self::assertStringContainsString('[Section]', $text);
        self::assertStringContainsString('key=value', $text);

        $again = new GKeyFile();
        $again->load_from_data($text, strlen($text), 0);
        self::assertSame('value', $again->get_string('Section', 'key'));
    }

    /**
     * The list getters answer with a PHP list, GLib's length out parameter having become its
     * `count()`. Each element type has its own conversion.
     */
    public function testListsComeBackAsPhpLists(): void
    {
        $file = new GKeyFile();
        $file->load_from_data(
            $data = "[L]\nstrings=a;b;c;\nnumbers=1;2;3;\nflags=true;false;\nsizes=1.5;2.5;\n",
            strlen($data),
            0,
        );

        self::assertSame(['a', 'b', 'c'], $file->get_string_list('L', 'strings'));
        self::assertSame([1, 2, 3], $file->get_integer_list('L', 'numbers'));
        self::assertSame([true, false], $file->get_boolean_list('L', 'flags'));
        self::assertSame([1.5, 2.5], $file->get_double_list('L', 'sizes'));
    }

    /** The setters take a PHP list and its length at once; the getters give it straight back. */
    public function testListsGoInAsPhpLists(): void
    {
        $file = new GKeyFile();
        $file->set_string_list('L', 'strings', ['a', 'b', 'c']);
        $file->set_integer_list('L', 'numbers', [1, 2, 3]);
        $file->set_boolean_list('L', 'flags', [true, false]);
        $file->set_double_list('L', 'sizes', [1.5, 2.5]);
        $file->set_locale_string_list('L', 'greeting', 'de', ['hallo', 'moin']);

        self::assertSame(['a', 'b', 'c'], $file->get_string_list('L', 'strings'));
        self::assertSame([1, 2, 3], $file->get_integer_list('L', 'numbers'));
        self::assertSame([true, false], $file->get_boolean_list('L', 'flags'));
        self::assertSame([1.5, 2.5], $file->get_double_list('L', 'sizes'));
        self::assertSame(['hallo', 'moin'], $file->get_locale_string_list('L', 'greeting', 'de'));
    }

    /** An element of the wrong type is a TypeError naming the argument, not a broken file. */
    public function testAListOfTheWrongTypeIsATypeError(): void
    {
        $file = new GKeyFile();

        /** @var list<int> $wrong an object where an int belongs, past the static analysis */
        $wrong = [1, new \stdClass(), 3];

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Argument #3 ($list) must be a list of int');
        $file->set_integer_list('L', 'numbers', $wrong);
    }

    /** @return iterable<string, array{string, list<mixed>, string}> */
    public static function numberListsAStrictCallerCannotPass(): iterable
    {
        yield 'text as int' => ['set_integer_list', ['abc'], 'must be a list of int, string given'];
        yield 'numeric text as int' => ['set_integer_list', ['12'], 'must be a list of int, string given'];
        yield 'fraction as int' => ['set_integer_list', [1.9], 'must be a list of int, float given'];
        yield 'text as float' => ['set_double_list', ['1.5'], 'must be a list of float, string given'];
        yield 'int as bool' => ['set_boolean_list', [1], 'must be a list of bool, int given'];
        yield 'text as bool' => ['set_boolean_list', ['yes'], 'must be a list of bool, string given'];
    }

    /**
     * Each element converts like an int or float parameter: under strict_types, only that type (or int for float).
     *
     * @param list<mixed> $list
     */
    #[DataProvider('numberListsAStrictCallerCannotPass')]
    public function testAStrictCallerPassesNumbersAsNumbers(string $method, array $list, string $message): void
    {
        $file = new GKeyFile();

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage($message);
        $file->$method('L', 'numbers', $list);
    }

    /** Without strict_types an element coerces like a parameter would: numeric text does, other text does not. */
    public function testAWeakCallerCoercesNumericTextAndNothingElse(): void
    {
        $file = new GKeyFile();
        $this->weakly('$file->set_integer_list(\'L\', \'i\', [\'12\', 3.0]);', ['file' => $file]);
        $this->weakly('$file->set_double_list(\'L\', \'d\', [\'1.5\', 2]);', ['file' => $file]);
        self::assertSame([12, 3], $file->get_integer_list('L', 'i'));
        self::assertSame([1.5, 2.0], $file->get_double_list('L', 'd'));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be a list of int, string given');
        $this->weakly('$file->set_integer_list(\'L\', \'i\', [\'abc\']);', ['file' => $file]);
    }

    /** A weak caller's bool list coerces scalars like a bool parameter; null is no bool there either. */
    public function testAWeakCallerCoercesScalarsToBoolButNotNull(): void
    {
        $file = new GKeyFile();
        $this->weakly('$file->set_boolean_list(\'L\', \'b\', [1, \'\', \'yes\', 0.0]);', ['file' => $file]);
        self::assertSame([true, false, true, false], $file->get_boolean_list('L', 'b'));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be a list of bool, null given');
        $this->weakly('$file->set_boolean_list(\'L\', \'b\', [true, null]);', ['file' => $file]);
    }

    /** GLib asserts on an empty localised list, so the binding refuses it first. */
    public function testAnEmptyLocaleStringListIsAValueError(): void
    {
        $file = new GKeyFile();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('Argument #4 ($list) must not be empty');
        $file->set_locale_string_list('L', 'greeting', 'de', []);
    }

    /** An empty group has no keys, and the list is empty rather than null. */
    public function testAGroupWithoutKeysHasAnEmptyKeyList(): void
    {
        $file = new GKeyFile();
        $file->load_from_data($data = "[Empty]\n", strlen($data), 0);

        self::assertSame(['Empty'], $file->get_groups());
        self::assertSame([], $file->get_keys('Empty'));
    }

    public function testItLoadsAndSavesAFile(): void
    {
        $file = new GKeyFile();
        $file->set_string('A', 'b', 'c');
        $file->save_to_file($this->path);

        $read = new GKeyFile();
        self::assertTrue($read->load_from_file($this->path, 0));
        self::assertSame('c', $read->get_string('A', 'b'));
    }

    /** A key that is not there is a GError, not a null. */
    /**
     * get_uint64() of a value above PHP_INT_MAX has no PHP int: it used to come back negative
     * (2**64 - 1 as -1). An OverflowException instead; PHP_INT_MAX still is an int.
     */
    public function testAnUnsignedValueAbovePhpIntMaxIsRefusedNotNegative(): void
    {
        $file = new GKeyFile();
        $file->set_value('Limits', 'top', (string) PHP_INT_MAX);
        $file->set_value('Limits', 'over', '18446744073709551615');
        self::assertSame(PHP_INT_MAX, $file->get_uint64('Limits', 'top'));

        $this->expectException(\OverflowException::class);
        $this->expectExceptionMessage('18446744073709551615 does not fit a PHP int');
        $file->get_uint64('Limits', 'over');
    }

    public function testAMissingKeyIsAGError(): void
    {
        $file = new GKeyFile();
        $file->set_string('A', 'b', 'c');

        $this->expectException(GError::class);
        $file->get_string('A', 'nothing');
    }

    /** load_from_data_dirs() looks the file up *in* the data dirs, so it takes a relative path. */
    public function testAnAbsolutePathForTheDataDirsIsAValueError(): void
    {
        $file = new GKeyFile();

        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('must be a relative path');
        $file->load_from_data_dirs('/etc/php-gtk4-nothing.ini', 0);
    }

    /**
     * A file the data dirs do not have is GLib's G_KEY_FILE_ERROR_NOT_FOUND, thrown: the
     * generated method used to answer null and drop (and leak) the GError.
     */
    public function testAFileMissingFromTheDataDirsIsAGError(): void
    {
        $file = new GKeyFile();

        $this->expectException(GError::class);
        $file->load_from_data_dirs('php-gtk4-no-such-file.ini', 0);
    }

    /** The path the file was found at was never freed: 5 000 calls kept 15 MB. */
    public function testThePathAKeyFileWasFoundAtIsNotLeaked(): void
    {
        $data = getenv('XDG_DATA_HOME');
        if ($data === false || !is_readable('/proc/self/statm')) {
            self::markTestSkipped('needs XDG_DATA_HOME (tests/run.sh) and /proc');
        }
        // a path of 3 000 bytes, so that a leak of it stands out
        $dirs = array_fill(0, 12, str_repeat('d', 249));
        $file = implode('/', $dirs) . '/found.ini';
        mkdir("$data/" . dirname($file), 0o700, true);
        file_put_contents("$data/$file", "[A]\nb=c\n");
        $resident = static fn(): int => (int) explode(' ', (string) file_get_contents('/proc/self/statm'))[1] * 4096;
        try {
            $keys = new GKeyFile();
            self::assertSame("$data/$file", $keys->load_from_data_dirs($file, 0));
            self::assertSame('c', $keys->get_string('A', 'b'));
            if (str_contains((string) getenv('LD_PRELOAD'), 'asan')) {
                return;   // it keeps freed memory for a while; LeakSanitizer sees the one call
            }
            $before = $resident();
            for ($i = 0; $i < 5_000; $i++) {
                $keys->load_from_data_dirs($file, 0);
            }
            self::assertLessThan(5_000_000, $resident() - $before);
        } finally {
            unlink("$data/$file");
            while ($dirs !== []) {
                rmdir("$data/" . implode('/', $dirs));
                array_pop($dirs);
            }
        }
    }

    /** What binding it was for: a page setup written to a key file and read back. */
    public function testAPageSetupRoundTripsThroughAKeyFile(): void
    {
        $setup = new GtkPageSetup();
        $setup->set_paper_size(GtkPaperSize::new_custom('php-gtk4', 'php-gtk4 test', 100.0, 200.0, GtkUnit::Mm));
        $setup->set_top_margin(7.5, GtkUnit::Mm);

        $file = new GKeyFile();
        $setup->to_key_file($file, 'Page Setup');

        $back = GtkPageSetup::new_from_key_file($file, 'Page Setup');
        self::assertSame('php-gtk4', $back->get_paper_size()->get_name());
        self::assertSame(7.5, $back->get_top_margin(GtkUnit::Mm));
    }
}
