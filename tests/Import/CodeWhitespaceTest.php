<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CodeWhitespaceTest extends TestCase
{
    public function testIndentedCodeAfterFootnoteText(): void
    {
        $result = Carve::importDocument("<p>a[^n]\r\r[^n]: x\r\r  <code>\r  y\r  </code>\r—yaml\rk: v\r—\r</p>");
        self::assertSame("a\\[^n]\n\\[^n]: x\n`   y   `\n—yaml\nk: v\n—\n", $result->source);
        $losses = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value === 'field-unspellable') {
                $losses[] = $entry->path;
            }
        }
        self::assertSame(['/children/0/children/4/value'], $losses);
    }

    public function testJoinedLinesDoNotOpenATable(): void
    {
        $result = Carve::importDocument("<p><code>a\n|x\n y|\nz</code></p>");
        self::assertSame("`a\n|x  y| z`\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testJoinedContinuationBeforeAnExternalPipe(): void
    {
        $result = Carve::importDocument("<p><code>a\n|x\n y</code>|</p>");
        self::assertSame("`a\n|x  y`\\|\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testJoinedCommentDoesNotBecomeARow(): void
    {
        $result = Carve::importDocument("<p><code>a\n|x\n y\n%% z|\nb</code></p>");
        self::assertSame("`a\n|x  y %% z| b`\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testBreakProbeIsNotChargedTwice(): void
    {
        $result = Carve::importDocument("<p>Some text <code>a\n b\n***\nc</code> trailing text</p>");
        self::assertSame("Some text `a  b ***\nc` trailing text\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testConsecutiveJoinedRowsStayInsideCode(): void
    {
        $result = Carve::importDocument("<p><code>a\n|x\n|z\n y|\n|k\n q|\nb</code></p>");
        self::assertSame("`a\n|x |z  y| |k  q| b`\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testAdjacentMarkersAfterIndentation(): void
    {
        $result = Carve::importDocument("<p><code>a\n b\n***\n***\nc</code></p>");
        self::assertSame("`a  b\n*** ***\nc`\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
    }

    public function testReadableBreaksRemain(): void
    {
        $result = Carve::importDocument("<p><code>a\n b\nc\t\nd</code></p>");
        self::assertSame("`a  b\nc\t d`\n", $result->source);
    }
}
