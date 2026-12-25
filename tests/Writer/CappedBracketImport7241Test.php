<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

final class CappedBracketImport7241Test extends TestCase
{
    public function testSplitRunWritesTheFirstReadingBackForm(): void
    {
        $input = str_repeat('[', 150) . "\n" . str_repeat('[', 100) . '[a](x)';
        $escaped = [0 => true, 49 => true, 50 => true, 52 => true];
        for ($at = 54; $at < 100; $at++) {
            $escaped[$at] = true;
        }
        $line = '';
        for ($at = 0; $at < 100; $at++) {
            $line .= (isset($escaped[$at]) ? '\\' : '') . '[';
        }
        $expected = '\\' . str_repeat('[', 150) . "\n" . $line . '[a](x)' . "\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        WrittenAs::assert($expected, $result->source);
        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(
            TreeEquality::fingerprint((new ReadonlyInput())->tree($result->tree)),
            TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($result->source, null, false))),
        );
    }

    public function testLargerSplitRunStaysWithinTheRepairBudget(): void
    {
        $input = str_repeat('[', 1024) . "\n" . str_repeat('[', 1024) . '[a](x)';

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(Carve::render($result->tree), Carve::render($result->source));
    }

    public function testCodeSpanClosersDoNotHideTheBracketCap(): void
    {
        $input = str_repeat('[`]`', 205) . '[a](x)';
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertSame(str_repeat('\\[`]`', 205) . "[a](x)\n", $result->source);
        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(
            TreeEquality::fingerprint((new ReadonlyInput())->tree($result->tree)),
            TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($result->source, null, false))),
        );
    }

    public function testCodeSpanRunsDoNotCrossBlankBlocks(): void
    {
        $input = "`\n\n" . str_repeat('[', 205) . '`[a](x)';
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertSame($input . "\n", str_replace('\\', '', $result->source));
        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(
            TreeEquality::fingerprint((new ReadonlyInput())->tree($result->tree)),
            TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($result->source, null, false))),
        );
    }

    public function testPossibleCodeSpanAcrossBlockMarkerGetsReadBackCheck(): void
    {
        $input = "`\n# " . str_repeat('[', 205) . '`[a](x)';
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(
            TreeEquality::fingerprint((new ReadonlyInput())->tree($result->tree)),
            TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($result->source, null, false))),
        );
    }
}
