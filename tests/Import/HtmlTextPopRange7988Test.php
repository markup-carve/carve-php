<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// markup-carve/carve#7988: a head or colgroup popped by text or a tag the parser does not keep in it ends at that token.
final class HtmlTextPopRange7988Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string, int, int}>
     */
    public static function cases(): array
    {
        return [
            'text' => ['<!DOCTYPE html><head onclick=2>a', 'import-element-dropped', 'head', 15, 31],
            'space then text' => ['<!DOCTYPE html><head onclick=2> x', 'import-element-dropped', 'head', 15, 32],
            'spaces then text then tag' => ['<!DOCTYPE html><head onclick=2>  xyz<p>y</p>', 'import-element-dropped', 'head', 15, 33],
            'text then ignored end tag' => ['<!DOCTYPE html><head onclick=2>a</em>', 'import-element-dropped', 'head', 15, 31],
            'comment then text' => ['<!DOCTYPE html><head onclick=2><!--c-->b', 'import-element-dropped', 'head', 15, 39],
            'whitespace reference then text' => ['<!DOCTYPE html><head onclick=2>&#32;x', 'import-element-dropped', 'head', 15, 36],
            'non-whitespace numeric reference' => ['<!DOCTYPE html><head onclick=2>&#97;x', 'import-element-dropped', 'head', 15, 31],
            'non-whitespace hex reference' => ['<!DOCTYPE html><head onclick=2>&#x9a;x', 'import-element-dropped', 'head', 15, 31],
            'lowercase named reference' => ['<!DOCTYPE html><head onclick=2>&tab;x', 'import-element-dropped', 'head', 15, 31],
            'unterminated comment' => ['<!DOCTYPE html><head onclick=2> <!--oops', 'import-element-dropped', 'head', 15, 40],
            'unterminated bogus comment' => ['<!DOCTYPE html><head onclick=2><?oops', 'import-element-dropped', 'head', 15, 37],
            'colgroup unterminated comment' => ['<table><colgroup onclick=x><!--oops', 'import-attribute-dropped', 'colgroup', 7, 35],
            'unterminated tag' => ['<!DOCTYPE html><head onclick=2><a b', 'import-element-dropped', 'head', 15, 35],
            'ignored end tag in head' => ['<!DOCTYPE html><head onclick=2> </em> x', 'import-element-dropped', 'head', 15, 38],
            'title child then text' => ['<!DOCTYPE html><head onclick=2><title>a b</title> c', 'import-element-dropped', 'head', 15, 50],
            'start tag dropped in body' => ['<!DOCTYPE html><head onclick=2><col>c', 'import-element-dropped', 'head', 15, 31],
            'end head after text' => ['<!DOCTYPE html><head onclick=2>a</head>', 'import-element-dropped', 'head', 15, 31],
            'mathml colgroup keeps its text' => ['<math><colgroup onclick=x> abc', 'import-whitespace-normalized', '#text', 26, 30],
            'colgroup text' => ['<table><colgroup onclick=x>a</table>', 'import-attribute-dropped', 'colgroup', 7, 27],
            'colgroup space then text' => ['<table><colgroup onclick=x> a</table>', 'import-attribute-dropped', 'colgroup', 7, 28],
            'colgroup end tag' => ['<table><colgroup onclick=x> </em>', 'import-attribute-dropped', 'colgroup', 7, 28],
            'colgroup col then text' => ['<table><colgroup onclick=x><col> d</table>', 'import-attribute-dropped', 'colgroup', 7, 33],
        ];
    }

    #[DataProvider('cases')]
    public function testRange(string $input, string $code, string $type, int $start, int $end): void
    {
        $ranges = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => 'html']))->diagnostics as $diagnostic) {
            if ($diagnostic->code->value === $code && $diagnostic->foreignType === $type) {
                $ranges[] = [$diagnostic->range?->startOffset, $diagnostic->range?->endOffset];
            }
        }

        self::assertSame([[$start, $end]], $ranges);
    }
}
