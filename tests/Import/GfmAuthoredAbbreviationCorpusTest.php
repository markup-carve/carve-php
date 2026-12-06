<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmAuthoredAbbreviationCorpusTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function authoredAbbreviations(): array
    {
        return [
            '177-two-abbreviation-definitions.md' => [
                "*[HTML]: HyperText Markup Language\n\n*[CSS]: Cascading Style Sheets\n\n"
                    . '<abbr title="HyperText Markup Language">HTML</abbr> and '
                    . "<abbr title=\"Cascading Style Sheets\">CSS</abbr>.\n",
                "*[HTML]: HyperText Markup Language\n\n*[CSS]: Cascading Style Sheets\n\n"
                    . "[HTML]{abbr=\"HyperText Markup Language\"} and [CSS]{abbr=\"Cascading Style Sheets\"}.\n",
            ],
            '43-abbreviations.md' => [
                "The <abbr title=\"HyperText Markup Language\">HTML</abbr> spec is essential reading.\n\n"
                    . "*[HTML]: HyperText Markup Language\n",
                "The [HTML]{abbr=\"HyperText Markup Language\"} spec is essential reading.\n\n"
                    . "*[HTML]: HyperText Markup Language\n",
            ],
        ];
    }

    #[DataProvider('authoredAbbreviations')]
    public function testAuthoredAbbreviationTitleSurvivesGfmImport(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
