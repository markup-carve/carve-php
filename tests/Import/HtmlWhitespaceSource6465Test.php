<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class HtmlWhitespaceSource6465Test extends TestCase
{
    public function testChangedTextOwnsLineEndingLossInsideContainers(): void
    {
        foreach (["<p>a \nb</p>", "<div><p>a \nb</p></div>", "<blockquote><p>a \nb</p></blockquote>", "<p><em>a \nb</em></p>"] as $html) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized',
            ));
            self::assertCount(1, $entries, $html);
            $start = strpos($html, "a \nb");
            self::assertSame(['#text', $start, $start + 4], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testFirstChangedTextOwnsTheReportWhenSiblingsAlsoChange(): void
    {
        foreach ([["<p>a \nb <em>x</em> c \nd</p>", 8], ["<p>a \nb<br>c \nd</p>", 7]] as [$html, $end]) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            self::assertSame(['#text', 3, $end], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testSeparatedRunsChooseTheirOwnChangedText(): void
    {
        foreach (
            [
                ["<div>a \nb<p>x \ny</p></div>", [[5, 9], [12, 16]]],
                ["<div>a \nb<p>x</p>c \nd</div>", [[5, 9], [17, 21]]],
            ] as [$html, $expected]
        ) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertSame($expected, array_map(
                static fn ($entry): array => [$entry->range?->startOffset, $entry->range?->endOffset],
                $entries,
            ), $html);
            foreach ($entries as $entry) {
                self::assertSame('#text', $entry->foreignType, $html);
            }
        }
    }

    public function testPreservedCodeDoesNotOwnLaterMathTextLoss(): void
    {
        $html = "<p><code>a \nb</code><math><mi>c \nd</mi></math></p>";
        $result = Carve::importDocument($html);
        $entries = array_values(array_filter(
            $result->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 30, 34], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
        self::assertStringNotContainsString('_htmlSource', json_encode(ImportTree::array($result)));
    }

    public function testEarlierOrdinaryTextOwnsLossBeforeLaterMathText(): void
    {
        $html = "<p>a \nb<math><mi>c \nd</mi></math></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 3, 7], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testOrdinaryTextSpaceBeforeMathLineFeedOwnsLoss(): void
    {
        $html = "<p>a <math><mi>\nb</mi></math></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 3, 5], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testMathTextSpaceAfterOrdinaryLineFeedOwnsLoss(): void
    {
        $html = "<p>a\n<math><mi> b</mi></math></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 15, 17], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testShortTextBeforeSplitLineFeedOwnsItsTrailingSpaceLoss(): void
    {
        foreach (["<p>a <!--x-->\nb</p>", "<p>a <span></span>\nb</p>"] as $html) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            self::assertSame(['#text', 3, 5], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testCoalescedTextUsesTheLastActualSource(): void
    {
        foreach (
            [
                ["<p>a\nb<!--c--> c <!--d-->\nd</p>", 14],
                ["<p>a\nb<span></span> c <span></span>\nd</p>", 19],
            ] as [$html, $start]
        ) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            self::assertSame(['#text', $start, $start + 3], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testSourceReferencesNeverReachRubyOrCoalescedText(): void
    {
        foreach (
            [
                '<p>a<!--x-->' . str_repeat('b', 33) . '</p>',
                '<ruby>' . str_repeat('a', 33) . " \nb<rt>r</rt></ruby>",
            ] as $html
        ) {
            $result = Carve::importDocument($html);
            self::assertStringNotContainsString('_htmlSource', json_encode(ImportTree::array($result)), $html);
        }
    }

    public function testEarlierBreakLossWinsOverLaterSplitTextLoss(): void
    {
        $html = "<p>a\n<br>b <!--x-->\nc</p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 3, 5], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testRetainedInlineElementBlocksSplitTextAttribution(): void
    {
        foreach (["<p>a <br>\nb c \nd</p>", "<p>a <img src=x>\nb c \nd</p>"] as $html) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            $start = strpos($html, "\nb c \nd");
            self::assertSame(['#text', $start, $start + 7], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testNestedRetainedBreakBlocksSplitTextAttribution(): void
    {
        $html = "<p>a <span><br></span>\nb c \nd</p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        $start = strpos($html, "\nb c \nd");
        self::assertSame(['#text', $start, $start + 7], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testSynthesizedMathTextUsesFirstChangedDescendant(): void
    {
        $html = "<p><math><mi>a \nb</mi>c \nd</math></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        $start = strpos($html, "a \nb");
        self::assertSame(['#text', $start, $start + 4], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testLaterBreakLossIgnoresEarlierNormalizedInlineElement(): void
    {
        $html = "<p><em>a \nb</em>c\n<br></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(2, $entries);
        self::assertSame(['#text', 16, 18], [
            $entries[1]->foreignType,
            $entries[1]->range?->startOffset,
            $entries[1]->range?->endOffset,
        ]);
    }

    public function testSynthesizedMathTextChoosesTheSpaceBeforeASplitLineFeed(): void
    {
        $html = "<p><math><mi>a </mi><mi>\nb</mi></math></p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(1, $entries);
        $start = strpos($html, 'a ');
        self::assertSame(['#text', $start, $start + 2], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
    }

    public function testLaterSplitLossIgnoresEarlierNormalizedInlineElement(): void
    {
        $html = "<p><em>a \nb</em>c <!--x-->\nd</p>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                && $diagnostic->message === 'HTML whitespace around a line ending removed',
        ));
        self::assertCount(2, $entries);
        $start = strpos($html, 'c ');
        self::assertSame(['#text', $start, $start + 2], [
            $entries[1]->foreignType,
            $entries[1]->range?->startOffset,
            $entries[1]->range?->endOffset,
        ]);
    }

    public function testRawContentBoundaryFollowsTheImportOption(): void
    {
        foreach (
            [
                ["<p>a <!--x-->\nb c \nd</p>", true, 13, 20],
                ["<p>a <script>x</script>\nb</p>", false, 3, 5],
            ] as [$html, $rawHtml, $start, $end]
        ) {
            $entries = array_values(array_filter(
                Carve::importDocument($html, Opts::of(['rawHtml' => $rawHtml]))->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            self::assertSame(['#text', $start, $end], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testSpaceAfterSplitLineFeedNamesTheLaterTextNode(): void
    {
        foreach (["<p>a\n<!--x--> b</p>", "<p><math><mi>a\n</mi><mi> b</mi></math></p>"] as $html) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            $start = strpos($html, ' b');
            self::assertSame(['#text', $start, $start + 2], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }

    public function testEmptyAttributedElementUsesItsActualImportResultAsBoundary(): void
    {
        foreach (
            [
                ["<p>a <em class=x></em>\nb</p>", 3, 5],
                ["<p>a <span class=x></span>\nb c \nd</p>", 26, 33],
            ] as [$html, $start, $end]
        ) {
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized'
                    && $diagnostic->message === 'HTML whitespace around a line ending removed',
            ));
            self::assertCount(1, $entries, $html);
            self::assertSame(['#text', $start, $end], [
                $entries[0]->foreignType,
                $entries[0]->range?->startOffset,
                $entries[0]->range?->endOffset,
            ], $html);
        }
    }
}
