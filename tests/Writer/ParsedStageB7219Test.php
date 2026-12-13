<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParsedStageB7219Test extends TestCase
{
    #[DataProvider('cases')]
    public function testParsedTreeUsesStageB(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::format($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'braced symbol' => ['hi \\{k=\\"a :smile:\\"}', "hi \\{k=\\\"a :smile:\\\"}\n"];
        yield 'caption heading' => ["![]()\n^ #1 \\# x\n", "![]()\n^ \\#1 \\# x\n"];
        yield 'attribute punctuation' => ['a {x-y---=#i=} b', "a {x-y---=#i=} b\n"];
    }

    public function testRepeatedSoftBreakLinesKeepTheStageBForm(): void
    {
        $source = str_repeat("hi \\{k=\\\"a :smile:\\\"}\n", 40);
        self::assertSame($source, Carve::format($source));
        self::assertSame(Carve::write(Carve::parse($source)), Carve::format($source));
    }

    public function testCrossLinePairMarkersUseWholeParagraphStageB(): void
    {
        $source = "a+_:\na_\n";
        self::assertSame(Carve::write(Carve::parse($source)), Carve::format($source));
    }

    public function testEscapedBracesWithPairMarkersUseWholeParagraphStageB(): void
    {
        $source = "a \\{~=}\na \\{=}\n";
        $formatted = Carve::format($source);
        self::assertSame(Carve::write(Carve::parse($source)), $formatted);
        self::assertSame($formatted, Carve::format($formatted));
    }
}
