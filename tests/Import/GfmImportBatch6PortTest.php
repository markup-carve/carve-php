<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmImportBatch6PortTest extends TestCase
{
    /**
     * @var string
     */
    private const BOX = '<input type="checkbox"';

    // Port of 0.1.18 tests/TestCase/Converter/AMarkdownAutolinkKeepsItsMeaningTest.php (carve#7111).

    public function testAnAngleAutolinkDecodesItsReferencesOnce(): void
    {
        $this->assertSame("[https://x/?a=&](https://x/?a=&)\n", $this->gfm("<https://x/?a=&amp;>\n"));
        $this->assertSame("[https://x/?a=< b](https://x/?a=< b)\n", $this->gfm("<https://x/?a=&lt;&#32;b>\n"));
        $this->assertSame('<p><a href="https://x/?a=&amp;">https://x/?a=&amp;</a></p>', $this->html("<https://x/?a=&amp;>\n"));
        for ($i = 0; $i < 500; $i++) {
            $url = 'https://x' . ($i % 7) . '.test/p' . $i . '?a=' . $i . '&amp;b=' . ($i % 10);
            $host = 'https://x' . ($i % 7) . '.test/p' . $i;
            $this->assertSame(
                '<p><a href="' . $url . '">' . $url . '</a></p>',
                $this->html('<' . $host . '?a=' . $i . '&amp;b=&#' . (48 + $i % 10) . ";>\n"),
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function escapedEntityDestinations(): iterable
    {
        yield 'angle' => ["[a](<a\\&lt;b>)\n"];
        yield 'plain' => ["[a](a\\&lt;b)\n"];
    }

    // Port of 0.1.18 tests/AMarkdownDestinationKeepsWhatCarveReadsLiterallyTest.php, the escaped ampersand rows (carve#7028).
    #[DataProvider('escapedEntityDestinations')]
    public function testAnEscapedAmpersandInADestinationStaysLiteral(string $input): void
    {
        $this->assertSame("[a](a&lt;b)\n", $this->gfm($input));
        $this->assertSame('<p><a href="a&amp;lt;b">a</a></p>', $this->html($input));
    }

    public function testEscapesAndReferencesInADestinationAreReadInOnePass(): void
    {
        $this->assertSame('<p><a href="a&amp;#38;">a</a></p>', $this->html("[a](a&\\#38;)\n"));
        $this->assertSame('<p><a href="a%5C%3C">a</a></p>', $this->html("[a](a\\\\&lt;)\n"));
        $this->assertSame('<p><a href="/u" title="a&amp;lt;">a</a></p>', $this->html("[a](/u \"a\\&lt;\")\n"));
        for ($i = 0; $i < 500; $i++) {
            $this->assertSame(
                '<p><a href="/u' . $i . '&amp;lt;b">w' . $i . '</a></p>',
                $this->html('[w' . $i . '](' . ($i % 2 === 0 ? '<' : '') . '/u' . $i . '\\&lt;b' . ($i % 2 === 0 ? '>' : '') . ")\n"),
            );
        }
    }

    // Port of 0.1.14 carve-rs tests/a_markdown_link_with_an_empty_destination_is_its_text.rs (carve#7071).

    public function testAnExplicitEmptyLinkTitleIsKept(): void
    {
        $this->assertSame("[q]( \"\")\n", $this->gfm("[q](<> \"\")\n"));
        $this->assertSame("> [a](/u \"\")\n", $this->gfm("> [a](/u\n>\"\")\n"));
        $this->assertSame('<p><a href="" title="">q</a></p>', $this->html("[q](<> \"\")\n"));
        $this->assertSame('<blockquote><p><a href="/u" title="">a</a></p></blockquote>', $this->html("> [a](/u\n>\"\")\n"));
        $this->assertStringNotContainsString('title', $this->html("[q](\"\")\n"));
        for ($i = 0; $i < 500; $i++) {
            $image = $i % 2 === 0 ? '!' : '';
            $title = ['""', "''", '()'][$i % 3];
            $link = $image . '[w' . $i . '](/u' . $i;
            $this->assertSame($link . " \"\")\n", $this->gfm($link . ' ' . $title . ")\n"));
        }
    }

    // Port of 0.1.14 carve-rs tests/a_task_box_is_read_only_where_the_extension_reaches.rs (carve#7080).

    public function testATaskBoxIsReadOnlyWhereTheExtensionReaches(): void
    {
        $text = [
            "> - [ ] foo\n" => "> - \\[ ] foo\n",
            "> - [x] foo\n" => "> - \\[x] foo\n",
            "- - [ ] foo\n" => "- - \\[ ] foo\n",
            "> - a\n>   - [ ] foo\n" => "> - a\n>   - \\[ ] foo\n",
            "1. - [ ] foo\n" => ". - \\[ ] foo\n",
            "- [ ]\n  foo\n" => "- [ ]\n  foo\n",
            "-\n  [ ] foo\n" => "- \\[ ] foo\n",
        ];
        foreach ($text as $input => $source) {
            $this->assertSame($source, $this->gfm($input), $input);
            $this->assertStringNotContainsString(self::BOX, $this->html($input), $input);
        }
        $this->assertSame("<blockquote>\n  <ul>\n    <li>[ ] foo</li>\n  </ul>\n</blockquote>", $this->html("> - [ ] foo\n"));
        $boxes = ["- [ ] foo\n", "   - [ ] foo\n", "- a\n  - [ ] foo\n", "- - a\n    - [ ] foo\n", "1. a\n   - [ ] foo\n", "- [ ]\tfoo\n"];
        foreach ($boxes as $input) {
            $this->assertStringContainsString(self::BOX . ' disabled aria-label="foo">', $this->html($input), $input);
        }
        $leads = ['> - ', '> > - ', '- - ', '1. - ', '- - - ', '- > - ', '* + ', '>  - '];
        for ($i = 0; $i < 500; $i++) {
            $state = [' ', 'x', 'X'][$i % 3];
            $this->assertStringNotContainsString(self::BOX, $this->html($leads[$i % 8] . '[' . $state . '] w' . $i . "\n"));
            $this->assertStringContainsString(self::BOX, $this->html(str_repeat(' ', $i % 4) . '- [' . $state . '] w' . $i . "\n"));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function alertBoundaries(): iterable
    {
        yield 'escaped marker' => ["> \\[!NOTE]\n> x\n", "> [!NOTE]\n> x\n"];
        yield 'hard break after the marker' => ["> [!TIP]  \n> x\n", "> [!TIP]\\\n> x\n"];
        yield 'empty body' => ["> [!NOTE]\n", "> [!NOTE]\n"];
        yield 'marker after a blank quote line' => [">\n> [!NOTE]\n> x\n", "> [!NOTE]\n> x\n"];
        yield 'nested marker' => ["> > [!NOTE]\n> > x\n", "> > [!NOTE]\n> > x\n"];
        yield 'marker in a list' => ["- > [!NOTE]\n  > x\n", "- > [!NOTE]\n  > x\n"];
        yield 'text after the marker' => ["> [!NOTE] y\n> x\n", "> [!NOTE] y\n> x\n"];
        yield 'two spaces before the marker' => [">  [!NOTE]\n> x\n", "::: note\nx\n:::\n"];
        yield 'tab after the marker' => ["> [!TIP]\t\n> x\n", "::: tip\nx\n:::\n"];
        yield 'lazy body line' => ["> [!NOTE]\nx\n", "::: note\nx\n:::\n"];
    }

    // Port of 0.1.18 tests/TestCase/Converter/AMarkdownGithubAlertImportsAsAnAdmonitionTest.php and 0.1.17
    // carve-js test/a-markdown-github-alert-imports-as-an-admonition.test.ts (carve#7027).
    #[DataProvider('alertBoundaries')]
    public function testAnAlertIsRecognizedOnlyAtItsBoundary(string $input, string $source): void
    {
        $this->assertSame($source, $this->gfm($input));
    }

    public function testAnEscapedAlertMarkerRendersAsAQuote(): void
    {
        $this->assertSame("<blockquote><p>[!NOTE]\nx</p></blockquote>", $this->html("> \\[!NOTE]\n> x\n"));
        $this->assertSame("<blockquote><p>[!TIP]<br>\nx</p></blockquote>", $this->html("> [!TIP]  \n> x\n"));
    }

    // Port of 0.1.18 tests/MarkdownEscapedFootnoteCloserTest.php (carve-php#6246).

    public function testAnEscapedFootnoteCloserIsText(): void
    {
        $this->assertSame('<p>see [^].</p>', $this->html("see [^\\].\n"));
        $this->assertSame('<p>see [^foo].</p>', $this->html("see [^foo\\].\n"));
        $this->assertSame('<p>see <code>[^\]</code>.</p>', $this->html("see `[^\\]`.\n"));
        $this->assertStringContainsString('role="doc-noteref"', $this->html("a[^1]\n\n[^1]: n\n"));
        $this->assertSame("a\\[^foo] b\n\n\\[^foo]: hi\n", $this->gfm("a[^foo\\] b\n\n[^foo\\]: hi\n"));
        for ($i = 0; $i < 500; $i++) {
            $this->assertSame('<p>see [^w' . $i . '].</p>', $this->html('see [^w' . $i . "\\].\n"));
        }
    }

    // Port of 0.1.14 carve-rs tests/a_raw_span_ending_a_line_in_whitespace_is_degraded.rs (carve#7088).

    public function testARawSpanEndingALineInWhitespaceIsTrimmedAndReported(): void
    {
        $result = Carve::importDocument("<a href=\"foo  \nbar\">\n", ['from' => 'gfm']);
        $this->assertSame("`<a href=\"foo\nbar\">`{=html}\n", $result->source);
        $trimmed = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code === 'raw-span-whitespace-trimmed'));
        $this->assertCount(1, $trimmed);
        $this->assertSame(['warning', 'render-loss', 'htmlText'], [$trimmed[0]->severity, $trimmed[0]->channel, $trimmed[0]->foreignType]);
        $strict = Carve::importDocument("<a href=\"foo  \nbar\">\n", ['from' => 'gfm', 'strictLosses' => true]);
        $strictTrimmed = array_filter($strict->diagnostics, static fn ($d): bool => $d->code === 'raw-span-whitespace-trimmed');
        $this->assertSame(['error'], array_values(array_map(static fn ($d): string => $d->severity, $strictTrimmed)));
        $this->assertSame("x `<a href=\"foo  bar\">`{=html} y\n", $this->gfm("x <a href=\"foo  bar\"> y\n"));
        for ($i = 0; $i < 500; $i++) {
            $pad = str_repeat(' ', 1 + $i % 3) . ($i % 2 === 0 ? '' : "\t");
            $lead = str_repeat('> ', $i % 3);
            $this->assertSame(
                $lead . 'w' . $i . ' `<a title="t' . $i . "\n" . $lead . 'u' . $i . "\">`{=html}\n",
                $this->gfm($lead . 'w' . $i . ' <a title="t' . $i . $pad . "\n" . $lead . 'u' . $i . "\">\n"),
            );
        }
    }

    // Port of 0.1.14 carve-rs tests/a_markdown_line_keeps_a_trailing_form_feed.rs (carve#7076).

    public function testATrailingFormFeedIsKept(): void
    {
        $this->assertSame("a\f\n", $this->gfm("a\f\n"));
        $this->assertSame("- a\f\n- b\f\n", $this->gfm("- a\f\n- b\f\n"));
        $this->assertSame("> a\f\n", $this->gfm("> a\f\n"));
        $this->assertSame("<p>a\f</p>", $this->html("a\f\n"));
        $this->assertSame("|= a |= b |\n", $this->gfm("| a\f | b |\n|---|---|\n"));
        $leads = ['' => '', '> ' => '> ', '- ' => '- ', '> - ' => '> - ', '1. ' => '. '];
        for ($i = 0; $i < 500; $i++) {
            $lead = array_keys($leads)[$i % 5];
            $ff = str_repeat("\f", 1 + $i % 2);
            $this->assertSame($leads[$lead] . 'w' . $i . $ff . "\n", $this->gfm($lead . 'w' . $i . $ff . "\n"));
        }
    }

    private function gfm(string $input): string
    {
        return Carve::importDocument($input, ['from' => 'gfm'])->source;
    }

    private function html(string $input): string
    {
        return Carve::render($this->gfm($input));
    }
}
