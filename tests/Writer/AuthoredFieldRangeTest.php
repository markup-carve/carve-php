<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use PHPUnit\Framework\TestCase;

final class AuthoredFieldRangeTest extends TestCase
{
    public function testDestinationExcludesOnlyTheLineTerminator(): void
    {
        $result = Carve::formatWithDiagnostics("[k]: u\r\r\n {.a}");
        self::assertSame("{.a}\n[k]: u\r\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
        self::assertSame('/children/0/href', $result->diagnostics[0]->path);
        self::assertEquals(new ByteRange(5, 7), $result->diagnostics[0]->range);
    }

    public function testRangeSurvivesFoldingAndReplacement(): void
    {
        $cases = [
            "*[ABC]: ab\n  cd\r" => [8, 16],
            "*[ABC]: \0abc\r" => [8, 13],
            "```\n\0a\r" => [4, 7],
            "```\nx\r\r\n\n```" => [4, 8],
            "`abc\r\r\nxyz`{title=\"xyz\"}" => [1, 10],
            "%%% hi\r" => [4, 7],
            "%%% hi\r\r\n%%%" => [4, 7],
            "> `a\r\r\n> >`" => [3, 10],
            "`a\r\r\nx``y`" => [1, 9],
            "!`a\r\r\nx`" => [2, 7],
            "$`a\r\r\nx`" => [2, 7],
            "`a\r\r\nx`{=html}" => [1, 6],
            "---\nx\r\r\n---" => [4, 6],
            "{% \nx\r\r\ny %}" => [2, 9],
            "{% abc\r\r\n %}" => [3, 9],
            "`a\r  \nb`" => [1, 7],
        ];
        foreach ($cases as $input => [$start, $end]) {
            $result = Carve::formatWithDiagnostics($input);
            $loss = $result->diagnostics[count($result->diagnostics) - 1];
            self::assertSame('field-unspellable', $loss->code->value);
            self::assertEquals(new ByteRange($start, $end), $loss->range, bin2hex($input));
        }
    }
}
