<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\TestCase;

final class FormatLossRangeTest extends TestCase
{
    public function testFormattingReportsTheOriginalTextRange(): void
    {
        $result = Carve::formatWithDiagnostics("a\r");
        self::assertSame("a\r\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/value', $result->diagnostics[0]->path);
        self::assertEquals(new ByteRange(0, 2), $result->diagnostics[0]->range);
        $written = Carve::writeWithDiagnostics(Carve::parse("a\r"));
        self::assertNull($written->diagnostics[0]->range);
    }

    public function testFormattingExceptionLocatesTheTextAfterAnInline(): void
    {
        try {
            Carve::format("> *é* 猫\r");
            self::fail('Expected the loss of the final carriage return.');
        } catch (CarveWriteError $error) {
            self::assertEquals(new ByteRange(6, 11), $error->diagnostics[0]->range);
        }
    }

    public function testPromotionAndTextLossHaveSeparateRanges(): void
    {
        $result = Carve::formatWithDiagnostics("![]()\r");
        self::assertCount(2, $result->diagnostics);
        self::assertEquals(new ByteRange(0, 6), $result->diagnostics[0]->range);
        self::assertEquals(new ByteRange(5, 6), $result->diagnostics[1]->range);
    }

    public function testSharedExtensionTreeKeepsOffsetsByOccurrence(): void
    {
        $prefix = str_repeat("abcdefghij\n", 12);
        $options = Opts::of(['extensions' => ['carve.wiki']]);
        $result = Carve::formatWithDiagnostics($prefix . "z\r", $options);
        self::assertSame(['field-unspellable'], $result->codes());
        self::assertEquals(new ByteRange(strlen($prefix), strlen($prefix) + 2), $result->diagnostics[0]->range);
    }

    public function testDefinitionLossCoversOnlyTheAuthoredDestination(): void
    {
        foreach (['[k]: ' => "u\r", "{.x}\n[a\\]b]:   " => "猫\\)b\r"] as $prefix => $destination) {
            $result = Carve::formatWithDiagnostics($prefix . $destination);
            self::assertSame(['field-unspellable'], $result->codes());
            self::assertSame('/children/0/href', $result->diagnostics[0]->path);
            self::assertEquals(new ByteRange(strlen($prefix), strlen($prefix . $destination)), $result->diagnostics[0]->range);
        }
    }

    public function testLossSpansOmitTheFieldMarkers(): void
    {
        $cases = [
            "*[ABC]: abcd\r" => "abcd\r",
            "text %% hi\r" => "hi\r",
            "{.x}\n```php\nx\r" => "x\r",
            "```=html\nhello\r" => "hello\r",
            "> ```\r\n> x\r\n> y\r" => "x\r\n> y\r",
            "%%%\nhello\r" => "hello\r",
        ];
        foreach ($cases as $source => $value) {
            $result = Carve::formatWithDiagnostics($source);
            $last = $result->diagnostics[count($result->diagnostics) - 1];
            self::assertSame('field-unspellable', $last->code->value);
            self::assertEquals(new ByteRange(strlen($source) - strlen($value), strlen($source)), $last->range);
        }
    }

    public function testResolvedLossUsesTheWinningDefinitionInEitherOrder(): void
    {
        foreach (["[hi][k]\n\n[k]: u\r" => 14, "[k]: u\r \n\n[hi][k]" => 5] as $source => $start) {
            $result = Carve::formatWithDiagnostics($source);
            self::assertCount(2, $result->diagnostics);
            foreach ($result->diagnostics as $entry) {
                self::assertEquals(new ByteRange($start, $start + 2), $entry->range);
            }
        }
    }
}
