<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7527: a GFM comment after a nested list. Ports carve-js import/test/gfm-comment-nested-list-7527.test.ts.
 */
final class GfmCommentNestedList7527Test extends TestCase
{
    public function testGoesIntoTheInnermostLastItem(): void
    {
        self::assertSame(
            "- a\n  - t\n\n    %% tocstop\n\n= H\n",
            self::import("- a\n  - t\n\n<!-- tocstop -->\n\n# H\n"),
        );
    }

    public function testABlockCommentStaysInTheOuterItem(): void
    {
        self::assertSame("- a\n  - t\n\n  %%%\n  b\n  c\n  %%%\n", self::import("- a\n  - t\n\n<!-- b\nc -->\n"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function comments(): iterable
    {
        yield 'line' => ['<!-- c -->'];
        yield 'block' => ["<!-- c\nd -->"];
        yield 'two lines' => ["<!-- c -->\n\n<!-- e -->"];
        yield 'block and line' => ["<!-- c\nd -->\n\n<!-- e -->"];
    }

    #[DataProvider('comments')]
    public function testKeepsEveryCommentAtEachDepthAndSpacing(string $comment): void
    {
        foreach ([1, 2, 3, 4] as $depth) {
            foreach (['', "\n"] as $loose) {
                foreach (['', "\n"] as $gap) {
                    $items = '';
                    for ($level = 0; $level < $depth; $level++) {
                        $items .= str_repeat('  ', $level) . '- x' . $level . "\n" . $loose;
                    }
                    $input = $items . $gap . $comment . "\n\np\n";
                    $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

                    self::assertNotContains('structure-unspellable', array_column($result->diagnostics, 'code'), $input);
                    self::assertSame(1, preg_match_all('/%%%?\s+c/u', $result->source), $input);
                    self::assertSame($result->source, Carve::format($result->source), $input);
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotedLists(): iterable
    {
        yield 'one blank line' => ["> - a\n>   - t\n>\n> - z\n", "> - a\n>\n>   - t\n>\n> - z\n"];
        yield 'two blank lines' => ["> - a\n>   - t\n>\n>\n> - z\n", "> - a\n>\n>   - t\n>\n> - z\n"];
        yield 'comment' => ["> - a\n>   - t\n>\n>     <!-- c -->\n>\n> - z\n", "> - a\n>\n>   - t\n>\n>     %% c\n>\n> - z\n"];
        yield 'paragraph behind the list' => ["> - a\n>   - t\n>\n> p\n", "> - a\n>   - t\n>\n> p\n"];
    }

    #[DataProvider('quotedLists')]
    public function testReadsAQuotedListAsOutsideAQuote(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input));
    }

    private static function import(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }
}
