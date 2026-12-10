<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportLosses;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 PHP assertion tests/MarkdownImportFixedPointTest.php::testImportUsesWriterSpellings.
 */
final class GfmAbbreviationPortTest extends TestCase
{
    public function testGfmAbbreviationDefinitionsAndTagsKeepTheirSemantics(): void
    {
        $input = "*[HTML]: Hyper Text Markup Language\n\n<abbr title=\"Custom\">HTML</abbr>\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[HTML]: Hyper Text Markup Language\n\n[HTML]{abbr=Custom}\n", $result->source);
        self::assertSame([], ImportLosses::codes($result));
        self::assertSame('abbreviation_def', ImportTree::array($result)['children'][0]['type']);
        self::assertSame('span', ImportTree::array($result)['children'][1]['children'][0]['type']);

        $duplicate = Carve::importDocument("*[A]: a\n\n*[A]: b\n\n<abbr title=\"b\">A</abbr> here.\n", ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[A]: a\n\n*[A]: b\n\n[A]{abbr=b} here.\n", $duplicate->source);
        self::assertSame([], ImportLosses::codes($duplicate));
    }

    public function testAdjacentAndCrLfDefinitionsAreSeparateBlocks(): void
    {
        $adjacent = Carve::importDocument("*[A]: a\n*[B]: b\nprose\n", ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[A]: a\n\n*[B]: b\n\nprose\n", $adjacent->source);

        $crlf = Carve::importDocument("*[A]: a  \r\n", ...Opts::import(['from' => 'gfm']));
        self::assertSame("*[A]: a\n", $crlf->source);
    }

    public function testEscapedLiteralCannotBorrowDefinitionFromCodeFence(): void
    {
        $input = "```\n*[A]: a\n```\n\n\\*[A]: a\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertSame($input, $result->source);
        self::assertSame('paragraph', ImportTree::array($result)['children'][1]['type']);
    }

    public function testNestedDefinitionsFollowReleasedHoisting(): void
    {
        // The 0.1.18 MarkdownToCarve importer hoists these definitions after their host.
        self::assertSame(
            "> x\n\n*[A]: a\n",
            Carve::importDocument("> *[A]: a\n> x\n", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "- %%\n- x\n\n*[A]: a\n",
            Carve::importDocument("- *[A]: a\n- x\n", ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testDefinitionLineInsideAParagraphFollowsTheParagraph(): void
    {
        // carve-js main import/test/port-abbreviation-7065.test.ts: the paragraph's text lines stay together.
        $result = Carve::importDocument("hello\n*[A]: a\nworld\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame("hello\nworld\n\n*[A]: a\n", $result->source);
        self::assertSame('paragraph', ImportTree::array($result)['children'][0]['type']);
    }

    public function testAbbreviationTagWithQuotedAngleBracketKeepsItsCloser(): void
    {
        $result = Carve::importDocument('<abbr title="A > B">X</abbr>', ...Opts::import(['from' => 'gfm']));

        self::assertSame("[X]{abbr=\"A > B\"}\n", $result->source);
        self::assertSame([], ImportLosses::codes($result));
    }

    public function testIndentedFollowerKeepsTheReleasedSeparateParagraphReading(): void
    {
        // MarkdownToCarve 0.1.18 writes "*[A]: a\nb\n" for this input. Its parser gives expansion "a" and a "b" paragraph.
        $result = Carve::importDocument("*[A]: a\n  b\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame("*[A]: a\n\nb\n", $result->source);
        self::assertSame('a', ImportTree::array($result)['children'][0]['expansion']);
        self::assertSame('paragraph', ImportTree::array($result)['children'][1]['type']);
    }
}
