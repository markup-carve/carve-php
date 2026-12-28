<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\TestCase;

final class SmartArrowBoundaryTest extends TestCase
{
    public function testLiteralAnglePreservesFollowingSmartNodes(): void
    {
        foreach (['--', '---', '-->', '--->', '==>', '===>'] as $run) {
            $text = '\\<' . $run;
            $this->assertSpelling($text, $text);
            $this->assertSpelling('{*' . $text . '*}', '*' . $text . '*');
        }
    }

    public function testOverlongSmartRunKeepsItsAuthoredSpelling(): void
    {
        foreach (['----', '-----', '------'] as $run) {
            $input = '\\<' . $run . "\n";
            self::assertSame($input, Carve::format($input));
        }
    }

    public function testPlainTextShaftUsesTheArrowLimits(): void
    {
        foreach (['<-', '<=>', '<---->', '<====', '<====>'] as $text) {
            $this->assertSpelling('\\' . $text, $text);
        }
        foreach (['\\<=', '\\<==', '\\<==='] as $text) {
            $this->assertSpelling($text, $text);
        }
    }

    public function testComparisonBeforeASplitShaftInsideAMark(): void
    {
        foreach (['*', '/'] as $mark) {
            $source = $mark . '!=<-\\---' . $mark . "\n";
            $formatted = Carve::formatWithDiagnostics($source);
            self::assertSame([], $formatted->codes());
            self::assertSame($source, $formatted->source);
        }
    }

    public function testEscapingTheAngleAlsoSeparatesThePrecedingComparison(): void
    {
        $this->assertSpelling('!=<\\---', '\\!=\\<\\---');
        $this->assertSpelling('>=<\\--->', '\\>=\\<\\--->');
    }

    public function testEqualsAtTheBoundaryOfARightArrow(): void
    {
        $this->assertSpelling('<\\===>', '\\<\\===>');
        $this->assertSpelling('x\\===>', 'x\\===>');
        foreach (['<', 'x'] as $prefix) {
            $input = $prefix . '\\====>';
            self::assertSame($input . "\n", Carve::format($input));
            $written = Carve::writeWithDiagnostics(Carve::parse($input));
            WrittenAs::assert($input . "\n", $written->source);
            self::assertSame([], $written->codes());
        }
    }

    private function assertSpelling(string $input, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics($input);
        $written = Carve::writeWithDiagnostics(Carve::parse($input));
        foreach ([$formatted, $written] as $result) {
            self::assertSame([], $result->codes(), $input);
            self::assertSame($expected . "\n", $result->source, $input);
        }
        self::assertSame($expected . "\n", Carve::format($expected . "\n"), $input);
    }
}
