<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\SimpleGfm;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class SimpleGfm7202Test extends TestCase
{
    public function testTableAndPipeRowsAcrossColumnsAndInlineContent(): void
    {
        $values = ['alpha', 'Beta 42', '*v0*', '`code1`', 'foo *bar* baz', 'n9 `x`'];
        for ($columns = 1; $columns <= 7; $columns++) {
            for ($count = 1; $count <= 12; $count++) {
                $header = self::row(array_map(static fn (int $at): string => 'Column ' . $at, range(0, $columns - 1)));
                $body = [];
                for ($at = 0; $at < $count; $at++) {
                    $body[] = self::row(array_map(
                        static fn (int $index): string => $values[($at + $index + $count) % count($values)],
                        range(0, $columns - 1),
                    ));
                }
                $native = $header . "\n" . self::row(array_fill(0, $columns, '---')) . "\n" . implode("\n", $body) . "\n";
                $pipe = $header . "\n" . implode("\n", $body) . "\n";
                foreach ([$native, $pipe] as $input) {
                    self::sameAsHub($input, true);
                }
            }
        }
    }

    public function testOtherSyntaxAndContainersStayOnHubPath(): void
    {
        foreach (
            [
                "> | A | B |\n> | --- | --- |\n> | x | *y* |\n",
                "- | A | B |\n  | --- | --- |\n  | x | *y* |\n",
                "| A | B |\n| --- | --- |\n| x | *y* |\n\nSibling.\n",
                "| A | B |\n| --- | --- |\n| x |\n",
                "| A | B |\n| --- | --- |\n| x | y | z |\n",
                "| A | B |\n| :--- | ---: |\n| x | y |\n",
                "| A | B |\n| --- | --- |\n| [link](https://example.test) | y |\n",
                "| a\n| b\n", "|*a*\n|x\n", "|= a\n", "|=c=|\n", "| a=b |\n",
                "> - quoted\n> - list\n", "1. ordered\n2. list\n", "- first\n\n- second\n",
                "- first\n    - deeper\n", "- first\n  paragraph continuation\n", "- a\n-  b\n",
                "- a\n-     b\n", "- a\n  -  b\n", "- first\n\nSibling.\n",
                "- *strong*\n", "- first [link](https://example.test)\n",
            ] as $input
        ) {
            self::sameAsHub($input);
        }
    }

    public function testLongPipeParagraphKeepsInlineCandidateLimit(): void
    {
        $input = "|= Key |= Name |\n" . str_repeat("| r0 | alpha | *v0* | `c` |\n", 5000);
        $this->expectException(ImportInputError::class);
        $this->expectExceptionMessage('inline candidate positions');
        Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
    }

    public function testLongTableRowKeepsInlineCandidateLimit(): void
    {
        $input = "| Value |\n| --- |\n| " . str_repeat('*a* ', 6000) . "|\n";
        self::assertNull(SimpleGfm::import($input));
        $this->expectException(ImportInputError::class);
        $this->expectExceptionMessage('inline candidate positions');
        Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
    }

    private static function row(array $cells): string
    {
        return '| ' . implode(' | ', $cells) . ' |';
    }

    private static function sameAsHub(string $input, bool $directExpected = false): void
    {
        if ($directExpected) {
            self::assertNotNull(SimpleGfm::import($input), $input);
        }
        $direct = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        $hub = Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'strictLosses' => false]));
        self::assertSame($hub->source, $direct->source, $input);
        self::assertEquals(ImportTree::array($hub), ImportTree::array($direct), $input);
        self::assertEquals($hub->diagnostics, $direct->diagnostics, $input);
    }
}
