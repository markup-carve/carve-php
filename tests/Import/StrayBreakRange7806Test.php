<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve-php#7806: the parser makes the `br` of a stray `</br>`, which has no range. Its loss at the end of a
 * block names the range of the block (C2-M-081).
 */
final class StrayBreakRange7806Test extends TestCase
{
    /**
     * @return array<string, array{string, int, int}>
     */
    public static function cases(): array
    {
        return [
            'paragraph' => ['<p>a</br></p>', 0, 13],
            'cell' => ['<table><tr><td>a</br></td></tr></table>', 11, 26],
            'div' => ['<div>a</br></div>', 0, 17],
            'a break with a tag keeps its own range' => ['<p>a<br></p>', 4, 8],
        ];
    }

    #[DataProvider('cases')]
    public function testRange(string $input, int $start, int $end): void
    {
        $entries = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => 'html']))->diagnostics as $diagnostic) {
            $entries[] = [
                $diagnostic->code->value, $diagnostic->foreignType,
                $diagnostic->range?->startOffset, $diagnostic->range?->endOffset,
            ];
        }

        self::assertSame([['import-whitespace-normalized', 'br', $start, $end]], $entries);
    }
}
