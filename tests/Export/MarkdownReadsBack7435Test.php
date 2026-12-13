<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-js#6590: Markdown that reads back as the tree (markup-carve/carve-php#7435).
 */
final class MarkdownReadsBack7435Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function rows(): array
    {
        return [
            'bang before a link' => ["\\![foo](/url \"t\")\n", "\\![foo](/url \"t\")\n"],
            'bang after a word' => ["a\\![b](/u)\n", "a\\![b](/u)\n"],
            'escaped backslash and bang' => ["a \\\\\\![b](/u)\n", "a \\\\\\![b](/u)\n"],
            'bang with a space' => ["a\\! [b](/u)\n", "a! [b](/u)\n"],
            'break starting a dash item' => ["- Foo\n- ***\n", "- Foo\n- ***\n"],
            'break starting an ordered item' => ["1. ***\n", "1. ---\n"],
            'backslash before punctuation' => ["[a](/bar\\/)\n", "[a](/bar\\\\/)\n"],
            'backslash before a letter' => ["[a](foo\\bar)\n", "[a](foo\\bar)\n"],
            'backslash before an underscore' => ["[a](a\\_b)\n", "[a](a\\\\_b)\n"],
            'comment before a paragraph' => ["- %% c\n  para\n- %% d\n  more\n", "- para\n- more\n"],
            'comment-only paragraph' => ["- ```\n  a\n  ```\n\n  {% c %}\n- ```\n  b\n  ```\n", "- ```\n  a\n  ```\n- ```\n  b\n  ```\n"],
            'include first' => ["- {{ a.crv }}\n  ```\n  x\n  ```\n  para\n", "- {{ a.crv }}\n  ```\n  x\n  ```\n  para\n"],
            'comment before code' => ["- %% c\n  ```\n  code\n  ```\n  para\n", "- ```\n  code\n  ```\n\n  para\n"],
            'paragraph after code' => ["1. ```\n   foo\n   ```\n\n   bar\n", "1. ```\n   foo\n   ```\n\n   bar\n"],
            'first paragraph stays tight' => ["- foo\n\n  ```\n  bar\n  ```\n", "- foo\n  ```\n  bar\n  ```\n"],
        ];
    }

    #[DataProvider('rows')]
    public function testExport(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
