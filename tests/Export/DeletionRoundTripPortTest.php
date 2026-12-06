<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.14 a_markdown_deletion_is_not_a_strike to the 0.2 GFM route.
 */
final class DeletionRoundTripPortTest extends TestCase
{
    public function testWhitespaceOnlyDeletionKeepsItsPriorHtmlFallback(): void
    {
        $source = 'a {- -} b';

        self::assertSame("a <del class=\"critic-delete\"> </del> b\n", Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testHardBreakFallbackKeepsDeletionClassAfterLeadingSpace(): void
    {
        $source = "a {- x\\\n -} b";

        self::assertStringContainsString(
            '~~x<br>~~',
            Carve::writeTo('markdown', Carve::parse($source)),
        );
    }

    public function testAdjacentDeletionsDoNotMergeIntoOneGfmRun(): void
    {
        $source = 'a {-x-}{-y-} b';

        self::assertSame(
            "a ~~x~~<del class=\"critic-delete\">y</del> b\n",
            Carve::writeTo('markdown', Carve::parse($source)),
        );
    }

    public function testUnflankableDeletionKeepsItsPriorHtmlFallback(): void
    {
        $source = 'a{-!x-}b';

        self::assertSame("a<del class=\"critic-delete\">!x</del>b\n", Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testDeletionReturnsFromGfmAsDeletion(): void
    {
        $source = 'delete {-del-} here';
        $markdown = Carve::writeTo('markdown', Carve::parse($source));

        self::assertSame("delete ~~del~~ here\n", $markdown);
        self::assertSame("delete {-del-} here\n", Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }
}
