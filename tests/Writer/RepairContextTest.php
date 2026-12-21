<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class RepairContextTest extends TestCase
{
    private function assertStable(string $input, string $expected, ?string $extension = null): void
    {
        $options = $extension === null ? null : Opts::of(['extensions' => [$extension]]);
        $result = Carve::formatWithDiagnostics($input, $options);
        self::assertSame($expected, $result->source);
        self::assertSame($expected, Carve::format($result->source, $options));
        self::assertNotContains('writer-refused', $result->codes());
    }

    public function testCaptionRepairKeepsTheLeadingBlank(): void
    {
        $this->assertStable(" ---\n---\n# x\n^ x", "\n---\n---\n# x\n\\^ x\n");
    }

    public function testDefinitionShapedContinuationGetsItsLintEscape(): void
    {
        $this->assertStable(" ---\n---\n[a]: *x", "\n---\n---\n[a]: \\*x\n");
    }

    public function testDetailsKeepTheDocumentAbbreviation(): void
    {
        $this->assertStable("*[a]: x\n:::details\na\n:::\n\\\"", "*[a]: x\n\n::: details\na\n:::\n\n\\\"\n", 'carve.details');
    }

    public function testTermWithAnAbbreviationAllowsSiblingEscapes(): void
    {
        $this->assertStable("*[x]: y\n\n^ a :term[x]", "*[x]: y\n\n\\^ a :term[x]\n", 'carve.term');
        $this->assertStable("*[x]: y\n\n{x :term[x]", "*[x]: y\n\n\\{x :term[x]\n", 'carve.term');
    }

    public function testFootnotePrefixUsesUnicodeColumns(): void
    {
        $this->assertStable("[^é]: +\n- b", "[^é]: +\n  \\- b\n");
    }

    public function testRepairKeepsTheFenceOpenBeforeAComment(): void
    {
        $this->assertStable("- ^ x\n %%%\n%%", "- \\^ x\n\n  %%%\n%%\n");
        $this->assertStable("- *x\n %%%\n%%", "- \\*x\n\n  %%%\n%%\n");
    }

    public function testStrongKeepsItsBracesWhenTheTagIsEscaped(): void
    {
        $this->assertStable("*`^`\\*x*<x>\n\nx", "{*`^`*x*}\\<x>\n\nx\n");
    }

    public function testEscapedDashesNoLongerNeedALeadingBlank(): void
    {
        $this->assertStable("\\---\n^ x\n", "\\---\n\\^ x\n");
    }

    public function testJoiningCharactersKeepAnInteriorStarLiteral(): void
    {
        foreach (["\u{FE0F}\u{20E3}", "\u{200D}", "\u{0301}"] as $suffix) {
            $strong = "*a\n*{$suffix} icon*";
            $this->assertStable($strong . "\n\n^ x", $strong . "\n\n\\^ x\n");
        }
    }
}
