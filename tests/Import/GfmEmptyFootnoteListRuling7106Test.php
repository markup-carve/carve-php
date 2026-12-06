<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7106, ruling of 2026-11-30 (supersedes the 0.1.18 MarkdownEmptyFootnoteDefinitionTest reading):
// a bare `+` body is an empty list item, a two-space continuation leaves the note, and the losing
// duplicate definition writes nothing. Bytes match carve-js main and GitHub's renderer.
final class GfmEmptyFootnoteListRuling7106Test extends TestCase
{
    public function testBareMarkerBodiesAndTwoSpaceParagraph(): void
    {
        $source = Carve::importDocument(
            "[^m]: +\n[^n]: +\n[^n]: +\n\n  para\n\nsee[^m][^n]\n",
            ...Opts::import(['from' => 'gfm']),
        )->source;
        $this->assertSame("para\n\nsee[^m][^n]\n\n[^m]: - %%\n\n[^n]: - %%\n", $source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function continuationProvider(): array
    {
        return [
            'shallower lazy line keeps its text' => [
                "[^n]:\n\n      para\n     more\n\nsee[^n]\n",
                "see[^n]\n\n[^n]: para\n  more\n",
            ],
            'paragraph stays in the list item' => [
                "[^a]: + x\n\n      para\n\nsee[^a]\n",
                "see[^a]\n\n[^a]: - x\n\n        para\n",
            ],
            'nested list in an empty item' => [
                "[^n]: +\n      - item\n\nsee[^n]\n",
                "see[^n]\n\n[^n]: - - item\n",
            ],
        ];
    }

    #[DataProvider('continuationProvider')]
    public function testContinuationStripsFourColumns(string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }
}
