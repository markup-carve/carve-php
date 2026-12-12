<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlTextDiagnostic7333Test extends TestCase
{
    public function testWhitespaceLossNamesTheTextTokenBeforeASibling(): void
    {
        foreach (['<div> &amp;<p>after</p></div>', '<blockquote> &amp;<p>after</p></blockquote>'] as $html) {
            $result = Carve::importDocument($html);
            $entry = array_values(array_filter(
                $result->diagnostics,
                static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
            ));
            self::assertCount(1, $entry, $html);
            self::assertSame('#text', $entry[0]->foreignType, $html);
            $start = strpos($html, ' &amp;');
            self::assertSame([$start, $start + strlen(' &amp;')], [$entry[0]->range?->startOffset, $entry[0]->range?->endOffset], $html);
        }
    }

    public function testLineEndingLossNamesTheChangedTextNode(): void
    {
        $html = "<div> \n&amp;<p>after</p></div>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(2, $entries);
        self::assertSame(['#text', 5, 12], [
            $entries[0]->foreignType,
            $entries[0]->range?->startOffset,
            $entries[0]->range?->endOffset,
        ]);
        self::assertSame(['#text', 5, 12], [$entries[1]->foreignType, $entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    public function testFosterParentedTableTextRetainsItsInputRange(): void
    {
        $this->requiresHtml5();
        foreach ([' abc', ' &amp;'] as $text) {
            $html = '<table>' . $text . '<tr><td>x</td></tr></table>';
            $entries = array_values(array_filter(
                Carve::importDocument($html)->diagnostics,
                static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
            ));
            self::assertCount(1, $entries);
            self::assertSame('#text', $entries[0]->foreignType);
            self::assertSame([7, 7 + strlen($text)], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        }
    }

    public function testFosterParentedLineEndingNamesItsTextNodeTwice(): void
    {
        $this->requiresHtml5();
        $html = "<table> \nabc<tr><td>x</td></tr></table>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(2, $entries);
        foreach ($entries as $entry) {
            self::assertSame(['#text', 7, 12], [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset]);
        }
    }

    public function testMergedFosterTextSpansItsSourcePieces(): void
    {
        $this->requiresHtml5();
        $html = '<table> a <tr><td>x</td></tr> b <tr><td>y</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 7, 32], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testMergedFosterTextSkipsMatchingTextInsideACell(): void
    {
        $this->requiresHtml5();
        $html = '<table> a <tr><td> b </td></tr> b </table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(2, $entries);
        self::assertSame(['#text', 7, 34], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        self::assertSame(['#text', 18, 21], [$entries[1]->foreignType, $entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    public function testFosterTextSkipsMatchingScriptText(): void
    {
        $this->requiresHtml5();
        $html = '<table><script> abc</script> abc<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 28, 32], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testNestedTableTextCanBeFosteredFromInsideACell(): void
    {
        $this->requiresHtml5();
        $html = '<table><tr><td><table> abc<tr><td>x</td></tr></table></td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 22, 26], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testLiteralLessThanInFosteredTextHasItsSourceRange(): void
    {
        $this->requiresHtml5();
        $html = '<table> a < b<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 7, 13], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTrailingBreakDiagnosticNamesTheBreak(): void
    {
        $entries = array_values(array_filter(
            Carve::importDocument('<p>x<br></p>')->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['br', 4, 8], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testSemicolonlessReferenceInFosteredTextHasItsSourceRange(): void
    {
        $this->requiresHtml5();
        $html = '<table> &amp<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 7, 12], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testImplicitTableRowClosureKeepsFosterTextRange(): void
    {
        $this->requiresHtml5();
        $html = '<table><tr><td>x<tr> abc</table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 20, 24], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTagLikeScriptTextDoesNotCloseTheTableInTheSourceIndex(): void
    {
        $this->requiresHtml5();
        $html = '<table><script></table> abc</script> abc<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 36, 40], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTextBeforeATableAndFosteredTextShareTheFullRange(): void
    {
        $this->requiresHtml5();
        $html = "before<table> \nabc<tr><td>x</td></tr></table>";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 0, 18], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTableOwnsTrailingWhitespaceFosteredIntoEarlierText(): void
    {
        $this->requiresHtml5();
        $html = '<article>before<table> &amp; <tr><td>x</td></tr></table></article>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['table', 15, 56], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTextAfterImpliedHeadStartsAfterHeadContent(): void
    {
        $this->requiresHtml5();
        $html = '<!doctype html><title>x</title> leading <p>x</p>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 32, 40], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTextAfterDroppedRawElementOwnsEdgeLoss(): void
    {
        $html = '<p><script>abc</script> x</p>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 23, 25], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTextAfterDroppedTextareaOwnsEdgeLoss(): void
    {
        $entries = array_values(array_filter(
            Carve::importDocument('<div><textarea>x</textarea> y</div>')->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 27, 29], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testTextBeforeDroppedScriptOwnsTrailingEdgeLoss(): void
    {
        $entries = array_values(array_filter(
            Carve::importDocument('<p>x <script>abc</script></p>')->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 3, 5], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testLineEndingLossUsesTheTextThatChanged(): void
    {
        $html = "<em>a\nb</em> c \nd";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 12, 17], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testQuotedGreaterThanInTableAttributeDoesNotHideFosteredText(): void
    {
        $this->requiresHtml5();
        $html = '<table data-x=">"> abc<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 18, 22], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testLaterLineEndingLossWinsOverEarlierNestedLoss(): void
    {
        $html = "<em>a \nb</em> c \nd";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(2, $entries);
        self::assertSame(['#text', 4, 8], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        self::assertSame(['#text', 13, 18], [$entries[1]->foreignType, $entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    public function testHtmlScriptWithTrailingSlashStillKeepsItsTextOutOfTableFosterMatch(): void
    {
        $this->requiresHtml5();
        $html = '<table><script/> abc</script> abc<tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 29, 33], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testFosteredTextBeforeFosteredElementKeepsItsSourceRange(): void
    {
        $this->requiresHtml5();
        $html = '<table> a <em>z</em> b <tr><td>x</td></tr></table>';
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 7, 10], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testLineFeedBeforeBreakOwnsTheLossDespiteLaterLineFeeds(): void
    {
        $html = "x\n<br>y\nz";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(1, $entries);
        self::assertSame(['#text', 0, 2], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testNestedBreakDoesNotOwnLaterOuterLineEndingLoss(): void
    {
        $html = "<em>x\n<br></em> a \nb";
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        self::assertCount(2, $entries);
        self::assertSame(['#text', 4, 6], [$entries[0]->foreignType, $entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        self::assertSame(['#text', 15, 20], [$entries[1]->foreignType, $entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    private function requiresHtml5(): void
    {
        if (!class_exists('Dom\\HTMLDocument')) {
            $this->markTestSkipped('Foster parenting needs Dom\\HTMLDocument');
        }
    }
}
