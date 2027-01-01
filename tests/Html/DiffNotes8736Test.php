<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-158, C2-H-219, C2-H-220: the footnote section of a diff, at its place and marked only where a note changed.
 */
final class DiffNotes8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, \MarkupCarve\Carve\Options, string, string}>
     */
    public static function annotations(): iterable
    {
        yield 'a snippet number' => [
            "{\$v}: k\n\na[^1]\n\n[^1]: {{ \$v }}",
            "{\$v}: k\n\nn {{ \$v }} a[^1]\n\n[^1]: {{ \$v }}",
            new Options(roundtrip: true),
            ' data-carve-footnote-label="1"',
            '<p data-carve-snippet="2:block:$v">k',
        ];

        yield 'a source line' => [
            "a[^1]\n\n[^1]: n",
            "new\n\na[^1]\n\n[^1]: n",
            new Options(sourceLines: true),
            '',
            '<p data-source-line="5">n',
        ];

        yield 'a label' => [
            "x a[^a]\n\n[^a]: n",
            "n x a[^b]\n\n[^b]: n",
            new Options(roundtrip: true),
            ' data-carve-footnote-label="b"',
            '<p>n',
        ];
    }

    #[DataProvider('annotations')]
    public function testAnAnnotationIsNoChangeOfTheNotes(
        string $before,
        string $after,
        Options $options,
        string $label,
        string $text,
    ): void {
        $html = $this->diff($before, $after, $options);

        self::assertStringEndsWith("</p>\n" . $this->section('<li id="fn1"' . $label . '>', $text), $html);
        self::assertSame(1, substr_count($html, '<section'));
    }

    public function testTheDirectivePlacesTheNotes(): void
    {
        $rest = "\n\n::: footnotes\n:::\n\nb\n\n[^1]: n";

        self::assertSame(
            '<p><ins class="carve-diff">n </ins>a<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>' . "\n"
            . $this->section('<li id="fn1">', '<p>n') . "\n<p>b</p>",
            $this->diff('a[^1]' . $rest, 'n a[^1]' . $rest, null),
        );
    }

    public function testAMovedSectionIsMarkedAtBothPlaces(): void
    {
        $html = $this->diff("a[^1]\n\n::: footnotes\n:::\n\nb\n\n[^1]: n", "a[^1]\n\nb\n\n[^1]: n", null);

        self::assertMatchesRegularExpression(
            '~<del class="carve-diff">\s*<section.*</del>\s*<p>b</p>\s*<ins class="carve-diff">\s*<section~s',
            $html,
        );
        self::assertSame(1, substr_count($html, 'id="fn1"'));
        self::assertStringNotContainsString('class="footnotes"', $html);
    }

    /**
     * C2-H-215: the number of a use before the note stands on the mark moved out of its copy too.
     */
    public function testTheNumberOfAMovedMarkIsNoChangeOfTheNotes(): void
    {
        $rest = "a[^1]\n\n[^1]: [x {{ \$w }}](/u)\n\n[^2]: two\n\n{\$v}: v\n\n{\$w}: k[^2]";
        $html = $this->diff("b\n\n" . $rest, "b {{ \$v }}\n\n" . $rest, new Options(roundtrip: true));

        self::assertStringNotContainsString('<del', $html);
        self::assertSame(2, substr_count($html, '<ins'), $html);
        self::assertStringContainsString(' data-carve-snippet-mark="2"', $html);
    }

    /**
     * C2-H-220: the blocks of a placing directive are compared as those of any other container.
     */
    public function testAnEditInThePlacingDirective(): void
    {
        $document = static fn (string $text): string => "a[^1]\n\n::: footnotes\n" . $text . "\n\nsame\n:::\n\n[^1]: n";

        self::assertSame(
            '<p>a<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>' . "\n"
            . '<p><ins class="carve-diff">n </ins>x</p>' . "\n<p>same</p>\n" . $this->section('<li id="fn1">', '<p>n'),
            $this->diff($document('x'), $document('n x'), null),
        );
    }

    /**
     * C2-H-158: with the first note a plain div becomes the placed section, and back.
     */
    public function testADirectiveThatStartsOrStopsPlacing(): void
    {
        $with = "a[^1]\n\n::: footnotes\nx\n:::\n\n[^1]: n";
        $without = "a\n\n::: footnotes\nx\n:::";
        $div = "<div class=\"footnotes\">\n    <p>x</p>\n  </div>";

        self::assertMatchesRegularExpression(
            '~<del class="carve-diff">\s*' . $div . '\s*</del>\s*<ins class="carve-diff">\s*<p>x</p>\s*<section.*</section>\s*</ins>$~s',
            $this->diff($without, $with, null),
        );
        self::assertMatchesRegularExpression(
            '~<del class="carve-diff">\s*<p>x</p>\s*<section.*</section>\s*</del>\s*<ins class="carve-diff">\s*' . $div . '\s*</ins>$~s',
            $this->diff($with, $without, null),
        );
    }

    private function section(string $item, string $text): string
    {
        return "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    " . $item . "\n      " . $text
            . '<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>' . "\n    </li>\n  </ol>\n</section>";
    }

    private function diff(string $before, string $after, ?Options $options): string
    {
        return Carve::renderDiff(Carve::parse($before), Carve::parse($after), $options);
    }
}
