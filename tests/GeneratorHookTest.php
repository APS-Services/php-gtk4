<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use function PhpGtk4\Gen\hookLeaves;
use function PhpGtk4\Gen\hookThrowsReplaced;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * gen/overrides/*.pre.cpp / .post.cpp: the generator refuses a hook that leaves its method past
 * the clean-up it emits (gen/README.md). The scan ignores comments and literals, and a literal
 * must never hide a real way out, or the hook leaks what the conversions allocated.
 */
final class GeneratorHookTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../gen/gir/model.php';
    }

    /** @return array<string, array{string, bool}> */
    public static function hooks(): array
    {
        return [
            'return' => ['if (x) return;', true],
            'RETURN macro' => ['RETURN_NULL();', true],
            'return_value is no return' => ['ZVAL_NULL(return_value);', false],
            'line comment' => ["// the C return value\nmark(self);", false],
            'block comment' => ['/* RETURN_NULL() */ mark(self);', false],
            'string' => ['g_message("cannot return \\"here\\"");', false],
            '// in a string hides nothing' => ['g_message("see http://x"); RETURN_FALSE;', true],
            '/* in a string hides nothing' => ["const char *p = \"a/*b\";\nRETURN_NULL();\n/* note */", true],
            'quote char hides nothing' => ["if (c == '\"') {\n  RETURN_FALSE;\n}\ng_message(\"x\");", true],
            'no fusing across a comment' => ['re/**/turn;', false],
        ];
    }

    #[DataProvider('hooks')]
    public function testAWayOutIsFoundOutsideCommentsAndLiterals(string $code, bool $leaves): void
    {
        self::assertSame($leaves, hookLeaves($code));
    }

    /** @return array<string, array{string, string}> */
    public static function throwingHooks(): array
    {
        return [
            'statement' => ["if (bad) RETURN_THROWS();\nmark(self);", "if (bad) {X}\nmark(self);"],
            'spaced' => ['RETURN_THROWS ( ) ;', '{X}'],
            'line comment' => ["// RETURN_THROWS(); here\nmark(self);", "// RETURN_THROWS(); here\nmark(self);"],
            'block comment' => ['/* RETURN_THROWS(); */ RETURN_THROWS();', '/* RETURN_THROWS(); */ {X}'],
            'string' => ['g_message("RETURN_THROWS();"); RETURN_THROWS();', 'g_message("RETURN_THROWS();"); {X}'],
        ];
    }

    /**
     * The clean-up a pre hook gets before each of its RETURN_THROWS() is spliced into code only: in a
     * comment it would turn into live lines after the comment's first one, in a string into newlines.
     */
    #[DataProvider('throwingHooks')]
    public function testOnlyACodeReturnThrowsGetsTheCleanUp(string $code, string $expected): void
    {
        self::assertSame($expected, hookThrowsReplaced($code, '{X}'));
    }
}
