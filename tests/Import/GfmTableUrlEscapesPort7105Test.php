<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

// Port of carve-js 0.1.17 test/markdown-table-backslash-runs.test.ts.
final class GfmTableUrlEscapesPort7105Test extends TestCase
{
    public function testBareUrlContinuesPastEscapedPipeInATable(): void
    {
        $source = Carve::importDocument("| https://e.com/a\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source;
        $this->assertSame("|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n", $source);
        $this->assertSame(
            "<table>\n  <thead>\n"
                . '    <tr><th scope="col"><a href="https://e.com/a%7Cb">https://e.com/a|b</a></th>'
                . "<th scope=\"col\">z</th></tr>\n  </thead>\n</table>",
            Carve::render($source),
        );
    }

    public function testOnlyAnAuthoredBareUrlIsRejoined(): void
    {
        $this->assertSame(
            "|= [https://e.com/a\\|b\\|c](https://e.com/a%7Cb%7Cc) |= z |\n",
            Carve::importDocument("| https://e.com/a\\|b\\|c | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a](https://e.com/a)\\|b |= z |\n",
            Carve::importDocument("| [https://e.com/a](https://e.com/a)\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= [https://e.com/a\\|bc](https://e.com/a%7Cbc) |\n",
            Carve::importDocument(
                "| https://e.com/a\\|b | https://e.com/a\\|bc |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testBalancedParenthesesStayInTheBareUrl(): void
    {
        $this->assertSame(
            "|= [https://e.com/a(b)\\|c](https://e.com/a(b)%7Cc) |= z |\n",
            Carve::importDocument("| https://e.com/a(b)\\|c | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |\n",
            Carve::importDocument("| https://e.com/a\\|b |\n|---|\n", ['from' => 'gfm'])->source,
        );
    }

    public function testUnrelatedCodeAndExplicitLinksAreUntouched(): void
    {
        $input = "```\nhttps://e.com/a\\|b\n```\n\n"
            . "| [https://e.com/a](https://e.com/a)\\|b | z |\n|---|---|\n";
        $this->assertSame(
            "```\nhttps://e.com/a\\|b\n```\n\n|= [https://e.com/a](https://e.com/a)\\|b |= z |\n",
            Carve::importDocument($input, ['from' => 'gfm'])->source,
        );
        $raw = "<pre>\n| https://e.com/a\\|b |\n|---|\n</pre>\n\n"
            . "| [https://e.com/a](https://e.com/a)\\|b | z |\n|---|---|\n";
        $this->assertSame(
            "```=html\n<pre>\n| https://e.com/a\\|b |\n|---|\n</pre>\n```\n\n"
                . "|= [https://e.com/a](https://e.com/a)\\|b |= z |\n",
            Carve::importDocument($raw, ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= [https://e.com/a](https://e.com/a)\\|b |\n",
            Carve::importDocument(
                "| https://e.com/a\\|b | [https://e.com/a](https://e.com/a)\\|b |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testBareUrlAfterLooseBracketStillContinues(): void
    {
        $this->assertSame(
            "|= [x [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument("| [x https://e.com/a\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= [x https://e.com/a\\|b](u) |= z |\n",
            Carve::importDocument("| [x https://e.com/a\\|b](u) | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
    }

    public function testRawHtmlAttributeIsNotTreatedAsABareUrl(): void
    {
        $this->assertSame(
            "|= `<a href=\"https://e.com/a|b\">`{=html}link`</a>`{=html} |= z |\n",
            Carve::importDocument(
                "| <a href=\"https://e.com/a\\|b\">link</a> | z |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testTableAfterAQuotedFenceAndPipeFreeBodyRow(): void
    {
        $this->assertSame(
            "> ```\n> foo\n> ```\n\n|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument(
                "> ```\n> foo\n\n| https://e.com/a\\|b | z |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "|= a |= b |\n| plain | |\n| [https://e.com/a\\|b](https://e.com/a%7Cb) | z |\n",
            Carve::importDocument(
                "| a | b |\n|---|---|\nplain\n| https://e.com/a\\|b | z |\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testIndentedCodeAndCompletedContainersStayOutsideTables(): void
    {
        $this->assertSame(
            "```\n| https://e.com/a\\|b | z |\n|---|---|\n```\n",
            Carve::importDocument(
                "    | https://e.com/a\\|b | z |\n    |---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "> |= a |= b |\n\n[https://e.com/a](https://e.com/a)|b\n",
            Carve::importDocument(
                "> | a | b |\n> |---|---|\nhttps://e.com/a\\|b\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "|= a |= b |\n\n***\n\n[https://e.com/a](https://e.com/a)|b\n",
            Carve::importDocument(
                "| a | b |\n|---|---|\n***\nhttps://e.com/a\\|b\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testOddBackslashRunsKeepThePipeInsideTheBareUrl(): void
    {
        foreach ([3, 5] as $slashes) {
            $expected = '|= [https://e.com/a' . str_repeat('\\', 2 * ($slashes - 1) + 1)
                . '|b](https://e.com/a' . str_repeat('%5C', $slashes - 1) . "%7Cb) |= z |\n";
            $input = '| https://e.com/a' . str_repeat('\\', $slashes) . "|b | z |\n|---|---|\n";
            $this->assertSame($expected, Carve::importDocument($input, ['from' => 'gfm'])->source);
        }
    }

    public function testPipeMarkerCannotConsumeFollowingUrlText(): void
    {
        foreach (['s1', 's999999999999999999999999999999'] as $tail) {
            $expected = '|= [https://e.com/a\\|' . $tail . '](https://e.com/a%7C' . $tail . ") |= z |\n";
            $input = '| https://e.com/a\\|' . $tail . " | z |\n|---|---|\n";
            $this->assertSame($expected, Carve::importDocument($input, ['from' => 'gfm'])->source);
        }
    }

    public function testOnlyMatchedUnescapedBackticksFormCodeSpans(): void
    {
        $this->assertSame(
            "|= ` [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument("| \\` https://e.com/a\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= `https://e.com/a|b` |= z |\n",
            Carve::importDocument("| `https://e.com/a\\|b` | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "|= ` [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument("| ` https://e.com/a\\|b | z |\n|---|---|\n", ['from' => 'gfm'])->source,
        );
    }

    public function testOneDashDelimitersAndColumnCounts(): void
    {
        $this->assertSame(
            "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument("| https://e.com/a\\|b | z |\n|-|-|\n", ['from' => 'gfm'])->source,
        );
        $this->assertSame(
            "\\| [https://e.com/a](https://e.com/a)|b | z |\n\\|-\\--|\n",
            Carve::importDocument("| https://e.com/a\\|b | z |\n|---|\n", ['from' => 'gfm'])->source,
        );
    }

    public function testHeaderAndDelimiterMustShareAContainer(): void
    {
        $this->assertSame(
            "\\| [https://e.com/a](https://e.com/a)|b | z |\n\n> \\|-\\--|-\\--|\n",
            Carve::importDocument(
                "| https://e.com/a\\|b | z |\n> |---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "- \\| [https://e.com/a](https://e.com/a)|b | z |\n  \\|-\\--|-\\--|\n",
            Carve::importDocument(
                "- | https://e.com/a\\|b | z |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testRawHtmlBlockAndQuoteBoundary(): void
    {
        $this->assertSame(
            "```=html\n<details>\n| https://e.com/a\\|b | z |\n|---|---|\n</details>\n```\n",
            Carve::importDocument(
                "<details>\n| https://e.com/a\\|b | z |\n|---|---|\n</details>\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "> ```=html\n> <pre>\n> ```\n\n|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n",
            Carve::importDocument(
                "> <pre>\n| https://e.com/a\\|b | z |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testCarriageReturnLineEndings(): void
    {
        $expected = "|= [https://e.com/a\\|b](https://e.com/a%7Cb) |= z |\n";
        foreach (["\r", "\r\n", "\n"] as $ending) {
            $input = '| https://e.com/a\\|b | z |' . $ending . '|---|---|' . $ending;
            $this->assertSame($expected, Carve::importDocument($input, ['from' => 'gfm'])->source);
        }
    }

    public function testInlineHtmlCanBeginAContinuingTableRow(): void
    {
        $this->assertSame(
            "|= a |= b |\n| `<span>`{=html}x`</span>`{=html} [https://e.com/a\\|b](https://e.com/a%7Cb) | z |\n",
            Carve::importDocument(
                "a | b\n---|---\n<span>x</span> https://e.com/a\\|b | z\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testFollowingListItemDoesNotInheritTableUrlHandling(): void
    {
        $this->assertSame(
            "|= a |= b |\n\n- [https://e.com/a](https://e.com/a)|b\n",
            Carve::importDocument(
                "| a | b |\n|---|---|\n- https://e.com/a\\|b\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testListItemDelimiterDoesNotTurnPrecedingParagraphIntoATable(): void
    {
        $this->assertSame(
            "\\| [https://e.com/a](https://e.com/a)|b | z |\n\n- \\|-\\--|-\\--|\n",
            Carve::importDocument(
                "| https://e.com/a\\|b | z |\n- |---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testUppercaseAutolinkPrefix(): void
    {
        $this->assertSame(
            "|= [HTTP://e.com/a\\|b](HTTP://e.com/a%7Cb) |= z |\n",
            Carve::importDocument(
                "| HTTP://e.com/a\\|b | z |\n|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }

    public function testCodeBlockLinesKeepLiteralEscapedPipes(): void
    {
        $this->assertSame(
            "```\n``` bogus\n| https://e.com/a\\|b | z |\n|---|---|\n```\n",
            Carve::importDocument(
                "```\n``` bogus\n| https://e.com/a\\|b | z |\n|---|---|\n```\n",
                ['from' => 'gfm'],
            )->source,
        );
        $this->assertSame(
            "```\n| https://e.com/a\\|b | z |\n|---|---|\n```\n",
            Carve::importDocument(
                "\t| https://e.com/a\\|b | z |\n\t|---|---|\n",
                ['from' => 'gfm'],
            )->source,
        );
    }
}
