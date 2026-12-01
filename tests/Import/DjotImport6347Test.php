<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotImport6347Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function preservedDjot(): iterable
    {
        yield 'unreferenced note' => ['[^f]: t', "[^f]: t\n"];
        yield 'empty unreferenced note' => ['[^f]:', "[^f]: %%\n"];
        yield 'note order before a referenced note' => ["t[^b]\n\n[^a]: one\n\n[^b]: two", "t[^b]\n\n[^a]: one\n\n[^b]: two\n"];
        yield 'later definition wins once' => ["[^a]: one\n\n[^a]: two", "[^a]: two\n"];
        yield 'note before an undefined note' => ['[^f]: a [^z]', "[^f]: a [^z]\n\n[^z]: %%\n"];

        yield 'undefined flow note before an unreferenced definition' => [
            "x[^a]\n\n[^f]: one\n\n[^f]: two",
            "x[^a]\n\n[^a]: %%\n\n[^f]: two\n",
        ];

        yield 'collapsed link' => ['[a][]', "[a][]\n"];
        yield 'collapsed image' => ['![a *b*][]', "![a b][]\n"];
        yield 'blank label' => ['[x][ ]', "[x][ ]\n"];
        yield 'empty term and bullet' => [': +', ":: %%\n: - %%\n"];
        yield 'empty term in a quote' => ['> : -', "> :: %%\n> : - %%\n"];
    }

    #[DataProvider('preservedDjot')]
    public function testDjotImportKeepsTheReferenceContent(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ['from' => 'djot']);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
