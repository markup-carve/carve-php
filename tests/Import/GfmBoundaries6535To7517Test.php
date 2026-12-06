<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmBoundaries6535To7517Test extends TestCase
{
    public function testIndentedFootnoteTextStaysAParagraph(): void
    {
        foreach (["[^x]:     code\n", "[^x]: \tcode\n"] as $definition) {
            self::assertSame(
                "X[^x]\n\n[^x]: code\n",
                Carve::importDocument("X[^x]\n\n" . $definition, ...Opts::import(['from' => 'gfm']))->source,
            );
        }
    }

    public function testCodeIndentedTableDelimiterDoesNotOpenATable(): void
    {
        self::assertSame(
            "\\| a | b |\n\\| - | - |\n",
            Carve::importDocument("| a | b |\n    | - | - |\n", ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testBareMailtoSchemeIsPartOfTheLink(): void
    {
        self::assertSame(
            "see [mailto:a@b.c](mailto:a@b.c) now\n",
            Carve::importDocument("see mailto:a@b.c now\n", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "[mailto:a@b_c.d](mailto:a@b_c.d)\n",
            Carve::importDocument("mailto:a@b_c.d\n", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "mailto:a@b.c-\n",
            Carve::importDocument("mailto:a@b.c-\n", ...Opts::import(['from' => 'gfm']))->source,
        );
    }
}
