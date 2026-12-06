<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports refused-comment cases from 0.1.18 tests/DjotMultilineCommentBoundariesTest.php.
 */
final class DjotRefusedCommentPort6240Test extends TestCase
{
    public function testUnindentedRefusalEndsTheList(): void
    {
        $source = Carve::importDocument("- a\n{% x\ny %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("- a\n\n\\{% x\ny %}\n", $source);
        $this->assertSame("<ul>\n  <li>a</li>\n</ul>\n<p>{% x\ny %}</p>", Carve::toHtml($source));
    }

    public function testRefusalInsideAnItemRemainsLiteral(): void
    {
        $source = Carve::importDocument("- {% x\n  y %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("- \\{% x\n  y %}\n", $source);
        $this->assertStringContainsString('{% x', Carve::toHtml($source));
        $this->assertStringContainsString('y %}', Carve::toHtml($source));
    }

    public function testIndentedContinuationStillMakesAComment(): void
    {
        $source = Carve::importDocument("{% x\n  y %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("\n", $source);
    }

    public function testInlineCommentInAnOpenParagraphStaysHidden(): void
    {
        foreach (
            [
                "a\n{% x\ny %}\n", "para\n# not a heading\n{% x\ny %}\n",
                "- a\n {% x\n y %}\n", "- a\n  {% x\n  y %}\n",
            ] as $input
        ) {
            $source = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
            $this->assertStringNotContainsString('x', $source, $input);
        }
    }

    public function testValidBlockCommentDoesNotOwnTheNextRefusedRun(): void
    {
        $source = Carve::importDocument("{% a\n  b %}\n{% x\ny %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertStringNotContainsString('a', $source);
        $this->assertStringContainsString('{% x', $source);
        $this->assertStringContainsString('y %}', $source);
    }

    public function testCommentTextInsideCodeFenceIsNotEscaped(): void
    {
        $source = Carve::importDocument("```\n{% x\ny %}\n```\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertStringContainsString("{% x\ny %}", $source);
        $this->assertStringNotContainsString('\\{%', $source);
    }

    public function testRejectedSingleLineCommentStaysText(): void
    {
        $list = Carve::importDocument("- a\n{% 50% off %}\n", ...Opts::import(['from' => 'djot']))->source;
        $heading = Carve::importDocument("# a\n{%50%off%}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("- a\n  \\{% 50% off %}\n", $list);
        $this->assertSame("= a\n  \\{%50%off%}\n", $heading);
    }

    public function testRefusalAfterLooseListStaysOutsideTheList(): void
    {
        $source = Carve::importDocument("- a\n\n  b\n{% x\ny %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("- a\n\n  b\n\n\\{% x\ny %}\n", $source);
    }

    public function testRefusalEndsAQuotedLazyParagraphAndQuotedList(): void
    {
        $lazy = Carve::importDocument("> a\nb\n{% x\ny %}\n", ...Opts::import(['from' => 'djot']))->source;
        $list = Carve::importDocument("> - a\n> {% x\n> y %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("> a\n> b\n\n\\{% x\ny %}\n", $lazy);
        $this->assertSame("> - a\n>\n> \\{% x\n> > y %}\n", $list);
    }

    public function testRefusalInQuoteKeepsLaterCommentMarksAsText(): void
    {
        $source = Carve::importDocument("> a\n> {% x\n> b\n> c {% d %} e\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("> a\n> \\{% x\n> b\n> c \\{% d %} e\n", $source);
    }

    public function testPlainQuoteKeepsTheRefusedLinePrefixAsText(): void
    {
        $source = Carve::importDocument("> {% x\n> y %}\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame("> \\{% x\n> > y %}\n", $source);
        $this->assertSame("<blockquote><p>{% x\n&gt; y %}</p></blockquote>", Carve::toHtml($source));
    }

    public function testNestedQuoteAndListBoundaries(): void
    {
        $cases = [
            "> - {% x\n> - %}\n" => "> - {% x\n> - %}\n",
            "> > {% x\n> y %}\n" => "> > {% x\n>\n> y %}\n",
            "- > {% x\n  > y %}\n" => "- > \\{% x\n  > > y %}\n",
        ];
        foreach ($cases as $input => $expected) {
            $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
        }
    }
}
