<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockImport6519Test extends TestCase
{
    public function testRemovedLineFeedAfterBreakReportsItsOwnTextNode(): void
    {
        $html = "<p>x <em>a<br>\n<u>b</u>\nc</em></p>";
        $result = Carve::importDocument($html);

        self::assertSame("x /a\\\n{_b_}\nc/\n", $result->source);
        self::assertSame(['import-whitespace-normalized'], array_column($result->diagnostics, 'code'));
        self::assertSame([14], array_column(array_column($result->diagnostics, 'range'), 'startOffset'));
        self::assertSame([15], array_column(array_column($result->diagnostics, 'range'), 'endOffset'));
    }

    public function testRemovedCarriageReturnAfterBreakReportsItsOwnTextNode(): void
    {
        foreach (["\r" => 15, "\r\n" => 16] as $break => $end) {
            $html = '<p>x <em>a<br>' . $break . '<u>b</u>' . $break . 'c</em></p>';
            $diagnostics = Carve::importDocument($html)->diagnostics;

            self::assertSame([14], array_column(array_column($diagnostics, 'range'), 'startOffset'));
            self::assertSame([$end], array_column(array_column($diagnostics, 'range'), 'endOffset'));
        }
    }

    public function testLaterWhitespaceLossKeepsItsOwnSource(): void
    {
        $html = "<p><em>a<br>\nb</em> c \nd</p>";
        $diagnostics = Carve::importDocument($html)->diagnostics;

        self::assertSame([12, 19], array_column(array_column($diagnostics, 'range'), 'startOffset'));
        self::assertSame([14, 24], array_column(array_column($diagnostics, 'range'), 'endOffset'));
    }

    public function testAuthoredNoBreakSpaceInsideFirstInlineElementStays(): void
    {
        $html = '<div class="line-block" data-carve-line-block><p>x<br><em>&nbsp;a</em></p></div>';

        self::assertSame("::: |\nx\n{/\u{00A0}a/}\n:::\n", Carve::importDocument($html)->source);
        $strong = '<div class="line-block" data-carve-line-block><p>x<br><strong>&nbsp;a</strong></p></div>';
        self::assertSame("::: |\nx\n{*\u{00A0}a*}\n:::\n", Carve::importDocument($strong)->source);
        $bare = '<div class="line-block" data-carve-line-block><p>x<br>&nbsp;a</p></div>';
        self::assertSame("::: |\nx\n a\n:::\n", Carve::importDocument($bare)->source);
    }
}
