<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7214: a Djot ordered list keeps its closing-parenthesis delimiter (C2-B-037, C2-H-031).
 */
final class DjotOrderedDelimiter7214Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lists(): iterable
    {
        yield 'decimal' => ["1) a\n2) b", '1)'];
        yield 'alpha' => ["a) a\nb) b", 'a)'];
        yield 'roman' => ["I) a\nII) b", 'I)'];
        yield 'quote' => ["> 1) a\n> 2) b", '1)'];
        yield 'nested' => ["- parent\n\n  1) a\n  2) b", '1)'];
    }

    #[DataProvider('lists')]
    public function testKeepsTheParenthesis(string $input, string $marker): void
    {
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString($marker . ' a', $source);
        self::assertStringContainsString('data-delim=")"', Carve::toHtml($source));
    }

    public function testTheReproductionReadsBackExactly(): void
    {
        $source = Carve::importDocument("1) a\n2) b\n", ...Opts::import(['from' => 'djot']))->source;

        self::assertSame("1) a\n2) b\n", $source);
        self::assertSame("<ol data-delim=\")\">\n  <li>a</li>\n  <li>b</li>\n</ol>", trim(Carve::toHtml($source)));
    }

    public function testOtherDelimitersTakeNoParenthesis(): void
    {
        self::assertStringNotContainsString('1) a', Carve::importDocument("1. a\n2. b", ...Opts::import(['from' => 'djot']))->source);
        self::assertStringNotContainsString('1) a', Carve::importDocument("(1) a\n(2) b", ...Opts::import(['from' => 'djot']))->source);
    }
}
