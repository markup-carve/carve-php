<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class SuppliedCarriageReturnTest extends TestCase
{
    public function testOmittedSiblingDoesNotDuplicateTaskLoss(): void
    {
        $blocks = WriterTree::of(Carve::parse("- [x] \r"))['children'];
        array_unshift($blocks, ['type' => NodeType::Paragraph, 'children' => []]);
        $written = Writer::writeBlocksWithDiagnostics($blocks);
        $counts = array_count_values(array_column($written->diagnostics, 'path'));
        self::assertSame(1, $counts['/children/1/children/0/task']);
    }

    public function testSuffixKeepsTheMarkerContent(): void
    {
        $heading = WriterTree::of(Carve::parse("= \r"))['children'];
        $heading[0]['children'][0]['lang'] = 'en';
        $task = WriterTree::of(Carve::parse("- [x] \r"))['children'];
        $task[0]['children'][0]['children'][0]['children'][0]['lang'] = 'en';
        foreach ([2 => $heading, 4 => $task] as $depth => $blocks) {
            $written = Writer::writeBlocksWithDiagnostics($blocks);
            self::assertSame([str_repeat('/children/0', $depth) . '/value'], array_column($written->diagnostics, 'path'));
        }
    }
}
