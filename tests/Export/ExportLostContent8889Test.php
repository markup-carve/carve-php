<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Empty code lines in plain text; a destination that ends in a backslash and long item numbers in Markdown (carve#8889).
 */
final class ExportLostContent8889Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function code(): array
    {
        return [
            'behind a paragraph' => ["x\n\n```\n\na\n\n\nb\n```", "x\n\n\na\n\n\nb\n"],
            'between lines' => ["```txt\nA\n\n\nB\n```", "A\n\n\nB\n"],
            'at both ends' => ["a\n\n```\n\n\n  A\n\n\n```\n\n\nb", "a\n\n\n\n  A\n\n\n\nb\n"],
            'list item' => ["- ```\n  A\n\n\n  B\n  ```", "- A\n\n\nB\n"],
            'block quote' => ["> ```\n> A\n>\n>\n> B\n> ```", "\"A\n\n\nB\"\n"],
            'footnote' => ["x[^n]\n\n[^n]: ```\n  A\n\n\n  B\n  ```", "x[n]\n\n[^n]: A\n\n\nB\n"],
        ];
    }

    #[DataProvider('code')]
    public function testKeepsTheEmptyLinesOfCode(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('plain', Carve::parse($source)));
    }

    public function testIndentsNoEmptyCodeLineOfALaterBlockInAnItem(): void
    {
        $source = "- a\n\n  - b\n\n    ```\n    A\n\n\n    B\n    ```";
        $plain = Carve::writeTo('plain', Carve::parse($source));
        self::assertStringContainsString("A\n\n\n", $plain);
        self::assertDoesNotMatchRegularExpression('/^ +$|\x7f/m', $plain);
    }

    public function testFoldsACodeBlockOfATableCellIntoOneLine(): void
    {
        $tree = str_replace(
            '{"children":[{"type":"text","value":"x"}],"type":"cell_paragraph"}',
            '{"type":"code_block","value":"A\n\n\nB\n"}',
            Carve::encodeTree(Carve::parse('| x |', positions: false)),
            $count,
        );
        self::assertSame(1, $count);
        self::assertSame("A B\n", Carve::writeTo('plain', Carve::decodeTree($tree)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function destinations(): array
    {
        return [
            'definition' => ['[a]: \\\\', "[a]: \\\\\n"],
            'link' => ['[f](dir\\\\)', "[f](dir\\\\)\n"],
            'image' => ['![f](dir\\\\)', "![f](dir\\\\)\n"],
            'title' => ['[f](dir\\\\ "t")', "[f](dir\\\\ \"t\")\n"],
        ];
    }

    #[DataProvider('destinations')]
    public function testClosesADestinationThatEndsInABackslash(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testKeepsListItemsPastTheNineDigitsOfAMarker(): void
    {
        self::assertSame(
            "999999999. one\n1. two\n1. three\n",
            Carve::writeTo('markdown', Carve::parse("999999999. one\n. two\n. three")),
        );
    }
}
