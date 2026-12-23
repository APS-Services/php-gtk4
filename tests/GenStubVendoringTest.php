<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use PHPUnit\Framework\TestCase;

/**
 * gen/gen_stub.php is php-src's generator with two fenced local blocks. Without composer's PHP-Parser it
 * fell back to downloading another version from GitHub, and update-deps.sh called it in sync with php-src
 * whenever the diff had two hunks, whatever they contained.
 */
final class GenStubVendoringTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    private string $dir = '';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('update-deps.sh is a bash script; the Linux legs cover both');
        }
        $this->dir = sys_get_temp_dir() . '/gtk4-genstub-' . bin2hex(random_bytes(4));
        mkdir("$this->dir/gen", 0o777, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array{int, string} gen_stub.php's exit status and output in the copy, without vendor/ */
    private function runGenStub(string $args): array
    {
        // a PATH without wget or curl, so not even a regression downloads
        is_dir("$this->dir/empty") || mkdir("$this->dir/empty");
        exec(sprintf(
            'cd %s && env -i PATH=%s %s -n gen/gen_stub.php %s 2>&1',
            escapeshellarg($this->dir),
            escapeshellarg("$this->dir/empty"),
            escapeshellarg(PHP_BINARY),
            $args,
        ), $out, $code);
        return [$code, implode("\n", $out)];
    }

    private function copyGenerator(): void
    {
        copy(self::ROOT . '/gen/gen_stub.php', "$this->dir/gen/gen_stub.php");
        mkdir("$this->dir/src");
        $stub = "<?php\n\n/** @generate-class-entries */\n\nfunction x(): void {}\n";
        file_put_contents("$this->dir/src/x.stub.php", $stub);
    }

    public function testWithoutVendorItStopsBeforeFetchingOrWritingAnything(): void
    {
        $this->copyGenerator();
        [$code, $out] = $this->runGenStub('-f src/x.stub.php');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('run `composer install`', $out);
        self::assertFileDoesNotExist("$this->dir/src/x_arginfo.h");
        self::assertSame([], glob("$this->dir/gen/PHP-Parser-*") ?: []);

        // a vendor/ without PHP-Parser (composer install --no-dev) is no different
        mkdir("$this->dir/vendor");
        file_put_contents("$this->dir/vendor/autoload.php", "<?php\n");
        [$code, $out] = $this->runGenStub('-f src/x.stub.php');
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('without --no-dev', $out);
        self::assertFileDoesNotExist("$this->dir/src/x_arginfo.h");
    }

    /** What a build from the committed headers runs (Makefile.frag, no -f): no parser while the hash matches. */
    public function testACurrentHeaderNeedsNoParser(): void
    {
        $this->copyGenerator();
        $hash = sha1((string) file_get_contents("$this->dir/src/x.stub.php"));
        $header = "/* This is a generated file, edit the .stub.php file instead.\n * Stub hash: $hash */\n";
        file_put_contents("$this->dir/src/x_arginfo.h", $header);
        [$code, $out] = $this->runGenStub('src/x.stub.php');
        self::assertSame(0, $code, $out);
        self::assertSame($header, file_get_contents("$this->dir/src/x_arginfo.h"));
    }

    /** @return array{int, string} update-deps.sh's genstub section against $upstream (null: the file as it is) */
    private function genstub(?string $upstream): array
    {
        if ($upstream !== null) {
            file_put_contents("$this->dir/gen/upstream.php", $upstream);
        }
        $cmd = sprintf(
            'env -u LD_PRELOAD GENSTUB_UPSTREAM=%s %s --only=genstub 2>&1',
            escapeshellarg("$this->dir/gen/upstream.php"),
            escapeshellarg(self::ROOT . '/update-deps.sh'),
        );
        exec($cmd, $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testUpdateDepsComparesContentNotHunkCount(): void
    {
        $ours = (string) file_get_contents(self::ROOT . '/gen/gen_stub.php');
        $upstream = (string) preg_replace('#^ *// php-gtk4 begin.*?^ *// php-gtk4 end\n#ms', '', $ours);
        self::assertSame(3, preg_match_all('#^ *// php-gtk4 begin#m', $ours), 'the fences moved: update this test');

        [$code, $out] = $this->genstub($upstream);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('in sync', $out);

        // upstream changed a line next to the initPhpParser() block: the diff still has exactly two
        // hunks, the old criterion for "only our patch differs"
        $moved = str_replace('"The \"tokenizer\" extension is not available"', '"tokenizer missing"', $upstream);
        self::assertNotSame($upstream, $moved, 'the line this test changes is gone: pick another next to the fence');
        [$code, $out] = $this->genstub($moved);
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('outside its php-gtk4 fences', $out);
        self::assertStringContainsString('tokenizer missing', $out);

        // a copy diff cannot read is no "in sync"
        chmod("$this->dir/gen/upstream.php", 0);
        if (is_readable("$this->dir/gen/upstream.php")) {
            self::markTestSkipped('root reads any file');
        }
        [$code, $out] = $this->genstub(null);
        self::assertSame(1, $code, $out);
        self::assertStringNotContainsString('in sync', $out);
    }
}
