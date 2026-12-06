<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Port of carve-rs 0.1.14 tests/djot_multiline_comment_boundaries.rs a_comment_in_a_footnote_body_is_inline (carve#7040).
final class DjotCommentSpacePort7040Test extends TestCase
{
    public function testTheSpaceAfterABracedCommentStays(): void
    {
        $result = Carve::importDocument("{% x %} z\n", ...Opts::import(['from' => 'djot']));
        $this->assertSame("{%%} z\n", $result->source);
        $this->assertSame('<p> z</p>', Carve::render($result->source));
        $this->assertSame([], $result->diagnostics);
    }

    public function testACommentInAFootnoteBodyKeepsTheSpace(): void
    {
        $source = Carve::importDocument("t[^n]\n\n[^n]: text\n {% x %} z\n", ...Opts::import(['from' => 'djot']))->source;
        $this->assertStringContainsString("<p>text\n z<a href=\"#fnref1\"", Carve::render($source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blocks(): array
    {
        return [
            'quote' => ["> {% x %} z\n", '<blockquote><p> z</p></blockquote>'],
            'heading' => ["# {% x %} z\n", '<h1> z</h1>'],
            'caption' => ["| a |\n^ {% x %} z\n", '<caption> z</caption>'],
            'hard break' => ["a\\\n{% c %}  z\n", "<p>a<br>\n  z</p>"],
            'marker letter in the text' => ["{% x %} Q z\n", '<p> Q z</p>'],
        ];
    }

    #[DataProvider('blocks')]
    public function testEveryBlockStartKeepsTheSpace(string $djot, string $html): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertStringContainsString($html, Carve::render($result->source));
        $this->assertStringNotContainsString("\u{E000}", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inlineContainers(): array
    {
        return [
            'strong' => ['*{% x %} z*', "{* z*}\n"],
            'link' => ['[{% x %} z](foo)', "[ z](foo)\n"],
            'no comment before the space' => ["[ a](url)\n\n{% x %}", "[ a](url)\n"],
            'trailing blank after the comment' => ["a\n{% x %}  ", "a\n"],
            'caption blanks without a comment' => ["| a |\n^  cap\n\n{% x %}", "| a |\n^ cap\n"],
        ];
    }

    #[DataProvider('inlineContainers')]
    public function testInlineContainersAndTrailingBlanksTakeNoComment(string $djot, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
    }
}
