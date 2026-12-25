<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Test\Support\Opts;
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
        $this->assertSame("[https://x/?a=< b](https://x/?a=<%20b)\n", $this->gfm("<https://x/?a=&lt;&#32;b>\n"));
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
        $this->assertSame("[a](a\\<)\n", $this->gfm("[a](a\\\\&lt;)\n"));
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

    // Port of 0.1.14 carve-rs tests/a_task_box_is_read_only_where_the_extension_reaches.rs (carve#7080), with the
    // container scope ruled out by carve-js#6112 (carve#7418): a box is read on a list item in any container.

    public function testATaskBoxIsReadOnAListItemInAnyContainer(): void
    {
        $boxes = [
            "> - [ ] foo\n" => "> - [ ] foo\n",
            "> - [x] foo\n" => "> - [x] foo\n",
            "- - [ ] foo\n" => "- - [ ] foo\n",
            "- - [x] foo\n" => "- - [x] foo\n",
            "> - a\n>   - [ ] foo\n" => "> - a\n>   - [ ] foo\n",
            "1. - [ ] foo\n" => ". - [ ] foo\n",
            "> 1. [x] foo\n" => "> . [x] foo\n",
            "- > - [x] foo\n" => "- > - [x] foo\n",
            "-\n  [x] foo\n" => "- [x] foo\n",
            "> - [x] a\n> - [ ] b\n" => "> - [x] a\n> - [ ] b\n",
            "- > 1. [x] a\n" => "- > . [x] a\n",
        ];
        foreach ($boxes as $input => $source) {
            $this->assertSame($source, $this->gfm($input), $input);
            $this->assertStringContainsString(self::BOX, $this->html($input), $input);
        }
        $text = [
            "- [ ]\n  foo\n" => "- [ ]\n  foo\n",
            "> - [ ]\n>   foo\n" => "> - [ ]\n>   foo\n",
            "> - [\t] foo\n" => "> - [\t] foo\n",
            "- a\n\n  [x] foo\n" => "- a\n\n  [x] foo\n",
        ];
        foreach ($text as $input => $source) {
            $this->assertSame($source, $this->gfm($input), $input);
            $this->assertStringNotContainsString(self::BOX, $this->html($input), $input);
        }
        $this->assertSame(
            "<blockquote>\n  <ul class=\"task-list\">\n    <li data-task-state=\"x\" class=\"task\" style=\"list-style: none\">"
            . "<input type=\"checkbox\" checked disabled aria-label=\"foo\"> foo</li>\n  </ul>\n</blockquote>",
            $this->html("> - [x] foo\n"),
        );
        $leads = ['> - ', '> > - ', '- - ', '1. - ', '- - - ', '- > - ', '* + ', '>  - ', '> 1. ', '- > 1) ', '- '];
        for ($i = 0; $i < 550; $i++) {
            $lead = $leads[$i % 11];
            $state = [' ', 'x', 'X'][$i % 3];
            $checked = $state === ' ' ? '' : ' checked';
            $this->assertStringContainsString(
                self::BOX . $checked . ' disabled aria-label="w' . $i . '">',
                $this->html($lead . '[' . $state . '] w' . $i . "\n"),
            );
            $this->assertStringContainsString(self::BOX, $this->html($lead . '[' . $state . "]\tw" . $i . "\n"));
            $this->assertStringNotContainsString(self::BOX, $this->html($lead . '[' . $state . ']w' . $i . "\n"));
            $this->assertStringNotContainsString(self::BOX, $this->html($lead . "[\t] w" . $i . "\n"));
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
        $result = Carve::importDocument("<a href=\"foo  \nbar\">\n", ...Opts::import(['from' => 'gfm']));
        $this->assertSame("`<a href=\"foo\nbar\">`{=html}\n", $result->source);
        $trimmed = array_values(array_filter(
            $result->diagnostics,
            static fn ($d): bool => $d->code->value === 'raw-span-whitespace-trimmed',
        ));
        $this->assertCount(1, $trimmed);
        $this->assertSame(
            [Severity::Warning, Channel::RenderLoss, 'htmlText'],
            [$trimmed[0]->severity, $trimmed[0]->channel, $trimmed[0]->foreignType],
        );
        $strict = Carve::importDocument("<a href=\"foo  \nbar\">\n", ...Opts::import(['from' => 'gfm', 'strictLosses' => true]));
        $strictTrimmed = array_filter($strict->diagnostics, static fn ($d): bool => $d->code->value === 'raw-span-whitespace-trimmed');
        $this->assertSame(['error'], array_values(array_map(static fn ($d): string => $d->severity->value, $strictTrimmed)));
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

    // The same result with league/commonmark 2.11.1 and 2.11.2, which strips the form feeds (carve-php#7750).

    public function testATrailingFormFeedIsKeptAfterEveryInline(): void
    {
        $this->assertSame("= a\f\n", $this->gfm("# a\f\n"));
        $this->assertSame("= a\f\n", $this->gfm("a\f\n===\n"));
        $this->assertSame("a  \f\f\n", $this->gfm("a  \f\f \n"));
        $this->assertSame("/e/\f\n", $this->gfm("*e*\f\n"));
        $this->assertSame("`c`\f\n", $this->gfm("`c`\f\n"));
        $this->assertSame("[l](u)\f\n", $this->gfm("[l](u)\f\n"));
        $this->assertSame("*[AB]: [l](u \"t\\\"\")\f\n", $this->gfm("*[AB]: [l](u \"t\\\"\")\f\n"));
        $this->assertSame("|= a |\n| b\v |\n", $this->gfm("| a |\n|---|\n| b\v\f |\n"));
        $this->assertSame("- [ ] a\f\n", $this->gfm("- [ ] a\f\n"));
        $this->assertSame("a\f\n", Carve::importDocument("a\f\n", ...Opts::import(['from' => 'markdown']))->source);
    }

    public function testATaskBoxBeforeOnlyAFormFeedStaysATask(): void
    {
        $this->assertSame("- [ ] %%\n", $this->gfm("- [ ] \f\n"));
        $this->assertSame("- [x] %%\n", $this->gfm("- [x] \f\n"));
        $this->assertSame("- [x] %%\n", $this->gfm("- [X] \f\n"));
        $this->assertSame("- [ ]\f\n", $this->gfm("- [ ]\f\n"));
    }

    private function gfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }

    private function html(string $input): string
    {
        return Carve::render(Opts::doc($this->gfm($input)));
    }
}
