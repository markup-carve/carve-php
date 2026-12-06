<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ImportReadiness7379To7381Test extends TestCase
{
    public function testEscapedPipeInGfmTableCallResolvesToTheDecodedDefinition(): void
    {
        $input = "Para[^a|b]\n[^a|b]: Note.\n\n| T[^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("Para[^a%7Cb]\n\n|= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n", $source);
    }

    public function testEscapedPipeDefinitionStillResolvesInGfmTable(): void
    {
        $input = "Para[^a\\|b]\n[^a\\|b]: Note.\n\n| T[^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('T[^a\\|b]', $source);
    }

    public function testGfmCodeSpanInTableDoesNotReceiveTheFootnoteProtection(): void
    {
        $source = Carve::importDocument("| `[^a\\|b]` |\n|---|\n", ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("|= `[^a|b]` |\n", $source);
    }

    public function testDefinitionInsideGfmCodeFenceDoesNotActivateTheCall(): void
    {
        $input = "[^a|b]: Note\n\n```\n[^a\\|b]: fake\n```\n\n| [^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("```\n[^a\\|b]: fake\n```\n\n|= [^a%7Cb] |\n\n[^a%7Cb]: Note\n", $source);
    }

    public function testTableShapedLinesInsideGfmCodeFenceStayLiteral(): void
    {
        $input = "```\n| [^a\\|b] |\n|---|\n```\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame($input, $source);
    }

    public function testEscapedPipeCallInsideQuotedGfmTableResolves(): void
    {
        $input = "[^a|b]: Note.\n\n> | T[^a\\|b] |\n> |---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("> |= T[^a%7Cb] |\n\n[^a%7Cb]: Note.\n", $source);
    }

    public function testTableShapedRawHtmlAndIndentedCodeStayLiteral(): void
    {
        $html = "<div>\n| [^a\\|b] |\n|---|\n</div>\n";
        $source = Carve::importDocument($html, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('| [^a\\|b] |', $source);

        $code = "    | [^a\\|b] |\n    |---|\n";
        $source = Carve::importDocument($code, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('| [^a\\|b] |', $source);
    }

    public function testQuotedFenceEndsBeforeTheFollowingTable(): void
    {
        $input = "[^a|b]: Note.\n\n> ```\n> code\n\n| T[^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('|= T[^a%7Cb] |', $source);
    }

    public function testEscapedBacktickDoesNotHideTheFollowingTableCall(): void
    {
        $input = "[^a|b]: Note.\n\n| \\`[^a\\|b]` |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('|= \\`[^a%7Cb]\\` |', $source);
    }

    public function testIndentedTicksDoNotOpenAFenceOverTheFollowingTable(): void
    {
        $input = "[^a|b]: Note.\n\n    ```\n\n| T[^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('|= T[^a%7Cb] |', $source);
    }

    public function testUppercaseRawHtmlCloserEndsBeforeTheFollowingTable(): void
    {
        $input = "[^a|b]: Note.\n\n<script>\nx\n</SCRIPT>\n\n| T[^a\\|b] |\n|---|\n";
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertStringContainsString('|= T[^a%7Cb] |', $source);
    }

    public function testQuotedAttributePipeDoesNotMakeADjotTable(): void
    {
        $source = Carve::importDocument("| a{title=\"`x|y`\"} |\n", ...Opts::import(['from' => 'djot']))->source;
        self::assertSame("\\| [a]{title=\"`x|y`\"} |\n", $source);
    }

    public function testDjotDefinitionEndsBeforeTheListContinuation(): void
    {
        $source = Carve::importDocument("- [r]:/u_r`d\n  _tail\n\n[x][r]\n", ...Opts::import(['from' => 'djot']))->source;
        self::assertSame("- _tail\n\n[x](/u_r%60d)\n", $source);
    }

    public function testSingleCellWithoutQuotedPipeStaysATable(): void
    {
        $source = Carve::importDocument("| a |\n", ...Opts::import(['from' => 'djot']))->source;
        self::assertSame("| a |\n", $source);
    }
}
