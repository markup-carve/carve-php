<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Port of carve-php 0.1.18 tests/DjotMultilineCommentBoundariesTest.php (carve#7042).
final class DjotQuotedCommentPort7042Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function rows(): array
    {
        return [
            'quoted literal quote mark' => ["> {% a\n> b %}\n", "> \\{% a\n> > b %}\n"],
            'quote in a list item' => ["- > {% a\n > b %}\n", "- > \\{% a\n  > > b %}\n"],
            'refused comment under a shallower quote' => ["> > inner\n> {% c %\n> tail\n", "> > inner\n>\n> {% c %\n> > tail\n"],
            'mixed-case roman is text' => ["Iv. > {% c %\n> next\n", "Iv. > {% c %\n> next\n"],
        ];
    }

    #[DataProvider('rows')]
    public function testQuotedRefusedCommentsKeepTheirText(string $djot, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testTheLiteralQuoteMarkRenders(): void
    {
        $source = Carve::importDocument("> {% a\n> b %}\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame("<blockquote><p>{% a\n&gt; b %}</p></blockquote>", Carve::render($source));
    }

    public function testTheOuterQuoteKeepsTheRefusedLines(): void
    {
        $source = Carve::importDocument("> > inner\n> {% c %\n> tail\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertSame(
            "<blockquote>\n  <blockquote><p>inner</p></blockquote>\n  <p>{% c %\n&gt; tail</p>\n</blockquote>",
            Carve::render($source),
        );
    }
}
