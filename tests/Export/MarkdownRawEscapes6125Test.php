<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MarkdownRawEscapes6125Test extends TestCase
{
    private static function markdown(string $source): string
    {
        return Carve::writeTo('markdown', Carve::parse($source));
    }

    public function testTableShapedParagraphTextStaysAParagraph(): void
    {
        $cases = [
            ["\\| a \\|\n\\| \\-\\-\\- \\|", "\\| a |\n\\| --- |\n"],
            ["a \\| b\n\\-\\-\\-\\|\\-\\-\\-", "a | b\n---\\|---\n"],
            ["a\n\\:-:", "a\n\\:-:\n"],
            ["a\n\\-\\-\\-\\|", "a\n---\\|\n"],
            ["\\| a \\| b\n\\| \\-\\-\\- \\| \\-\\-\\- \\|", "\\| a | b\n\\| --- | --- |\n"],
        ];
        foreach ($cases as [$source, $expected]) {
            self::assertSame($expected, self::markdown($source), $source);
            $readback = Carve::importDocument($expected, ...Opts::import(['from' => 'gfm']))->source;
            self::assertSame(Carve::render($source), Carve::render(Opts::doc($readback)), $source);
        }
    }

    public function testRawHtmlBlockEscapesMarkdown(): void
    {
        self::assertSame("&lt;p&gt;\n\\# x\n\\- y\n&lt;/p&gt;\n", self::markdown("```=html\n<p>\n# x\n- y\n</p>\n```"));
    }

    public function testRawHtmlEscapesRulesPipesAndEmphasis(): void
    {
        self::assertSame("\\*\\*\\*\n\\| a |\n\\*x\\*\n", self::markdown("```=html\n***\n| a |\n*x*\n```"));
        self::assertSame("a | b\n---\\|---\n", self::markdown("```=html\na | b\n---|---\n```"));
    }

    public function testRawHtmlEscapesLoneMarkersAfterBlankLines(): void
    {
        self::assertSame("a\n\n\\+\nb\n", self::markdown("```=html\na\n\n+\nb\n```"));
        self::assertSame("a\n\n\\+\n", self::markdown("```=html\na\n \t\n+\n```"));
        self::assertSame("\\+\n", self::markdown("```=html\n    +\n```"));
    }

    public function testLiteralLoneListMarkersInParagraphsStayEscaped(): void
    {
        self::assertSame("\\+\n", self::markdown("\\+\n"));
        self::assertSame("\\-\n", self::markdown("\\-\n"));
    }

    public function testLonePlusAsFirstListItemContentKeepsLineProtection(): void
    {
        self::assertSame("- a\n  - \\+\n", self::markdown("- a\n  - ``` =html\n   +\n\n"));
        self::assertSame("- \\+\n", self::markdown("- \\+\n"));
    }

    public function testLeadingPipeIsProtectedWithoutDelimiterRow(): void
    {
        self::assertSame("\\| a |\n", self::markdown("| a \\|\n"));
        self::assertSame("\\| a |\n", self::markdown("```=html\n| a |\n```"));
    }

    public function testInlineRawHtmlEscapesEmphasis(): void
    {
        self::assertSame("a \\*x\\* b\n", self::markdown('a `*x*`{=html} b'));
        self::assertSame("a \\_x\\_ b\n", self::markdown('a `_x_`{=html} b'));
        $source = 'a `\\_x`{=html} b_';
        $markdown = self::markdown($source);
        self::assertSame('a \\\\_x b\\_' . "\n", $markdown);
        self::assertSame(
            Carve::render($source),
            Carve::render(Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source),
        );
    }

    public function testRawHtmlBlockInsideTaskItem(): void
    {
        $source = "- [ ] task\n\n  ```=html\n  <p>\n  # x\n  - y\n  </p>\n  ```";
        self::assertSame("- [ ] task\n\n  &lt;p&gt;\n  \\# x\n  \\- y\n  &lt;/p&gt;\n", self::markdown($source));
    }

    public function testFourSpaceRawLineDoesNotOpenCodeBlock(): void
    {
        self::assertSame("indented\n", self::markdown("```=html\n    indented\n```"));
    }
}
