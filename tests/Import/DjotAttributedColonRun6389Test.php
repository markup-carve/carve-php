<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6389: djot.js opens a div only on a class word, so `:::{.note}` is an attributed span.
 */
final class DjotAttributedColonRun6389Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'class' => [":::{.note}\nx\n:::\n", "[:::]{.note}\nx\n\\:::\n"],
            'quote' => ["> :::{.note}\n> x\n> :::\n", "> [:::]{.note}\n> x\n> \\:::\n"],
            'list item id' => ["- :::{#i}\n  x\n  :::\n", "- [:::]{#i}\n  x\n  \\:::\n"],
            'spaced block' => ["::: {.note}\nx\n:::\n", "\\:::\nx\n\\:::\n"],
            'class word stays a div' => ["::: note\nx\n:::\n", "{.note}\n:::\nx\n:::\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testDivOpener(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
