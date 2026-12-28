<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Writer\Check\Check;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\TestCase;

/**
 * A line comment in a cell takes the text of its continuation row, so the write reports losses for each row; the
 * marked write of the table is prepared once for all of them (C2-W-088).
 */
final class CommentCellContinuationLinearityTest extends TestCase
{
    public function testWritesTheJoinedRowAndNamesBothValues(): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse("|= A |= B |\n| %% c |\n+ z | w |\n"));

        $this->assertSame("|= A |= B |\n| %% c z | w |\n", $written->source);
        $cell = '/children/0/children/1/children/0/children/0/children/0/children/';
        $this->assertSame(
            [['field-unspellable', $cell . '0/value'], ['field-unspellable', $cell . '1/value']],
            array_map(static fn (Diagnostic $entry): array => [(string)$entry->code, $entry->path], $written->diagnostics),
        );
    }

    public function testBlocksOfOneComparisonShareTheTrace(): void
    {
        $check = new Check(new WriterState(new TreeSpell()));
        $write = ['source' => "a\n", 'ranges' => ['/children/0/children/0' => [0, 1]], 'nodeTypes' => ['text', 'link']];

        $trace = $check->markedTrace($write, "\na\n");
        $this->assertSame(1, $trace->shift);
        $this->assertSame(['text' => 0, 'link' => 1], $trace->types);
        $this->assertSame($trace, $check->markedTrace($write, "\na\n"));

        $this->assertSame(0, $check->markedTrace($write, "a\n")->shift);
        $this->assertNull($check->markedTrace(['source' => "b\n"] + $write, "a\n")->shift);
    }

    public function testCostGrowsWithTheCellsOfALossyTable(): void
    {
        $head = "|= A |= B |\n| %% c |\n+ z | w |\n";
        $row = "| x | y | x | y | x | y | x | y |\n";
        $small = Carve::parse($head . str_repeat($row, 20));
        $large = Carve::parse($head . str_repeat($row, 160));

        $excess = Linearity::excess(
            static fn () => Carve::writeWithDiagnostics($small),
            static fn () => Carve::writeWithDiagnostics($large),
            8,
            1,
            3,
            2.0,
        );
        // A copy of the ranges per cell reads about 3.2 here, the shared trace about 0.9.
        $this->assertLessThanOrEqual(2.0, $excess);
    }
}
