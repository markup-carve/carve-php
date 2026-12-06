<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// GFM import reads a footnote call in a table cell as 0.1.18 and carve-js main do: league/commonmark
// parses a cell before the cell joins the document.
final class GfmTableNoteCallsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function callProvider(): array
    {
        return [
            'call in a table cell' => [
                "| h |\n|---|\n| c[^z] [^a] |\n\n[^z]: Z\n\n[^a]: A\n",
                "|= h |\n| c[^z] [^a] |\n\n[^z]: Z\n\n[^a]: A\n",
            ],
            'call in a header cell' => [
                "| h[^a] |\n|---|\n| c |\n\n[^a]: A\n",
                "|= h[^a] |\n| c |\n\n[^a]: A\n",
            ],
        ];
    }

    #[DataProvider('callProvider')]
    public function testCallsResolve(string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }
}
