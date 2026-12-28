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
    public function testTheTaskStaysBesideAnOmittedSibling(): void
    {
        $blocks = WriterTree::of(Carve::parse("- [x] \r"))['children'];
        array_unshift($blocks, ['type' => NodeType::Paragraph, 'children' => []]);
        $written = Writer::writeBlocksWithDiagnostics($blocks);
        self::assertSame("- [x] %%\n", $written->source);
        self::assertSame(
            ['/children/0', '/children/1/children/0', '/children/1/children/0/children/0/children/0'],
            array_column($written->diagnostics, 'path'),
        );
    }

    public function testALanguageIsLostBesideTheMarkerContent(): void
    {
        $heading = WriterTree::of(Carve::parse("= \r"))['children'];
        $task = WriterTree::of(Carve::parse("- [x] \r"))['children'];
        $changed = [$heading, $task];
        $changed[0][0]['children'][0]['lang'] = 'en';
        $changed[1][0]['children'][0]['children'][0]['children'][0]['lang'] = 'en';
        foreach ([$heading, $task] as $at => $blocks) {
            $plain = Writer::writeBlocksWithDiagnostics($blocks);
            $written = Writer::writeBlocksWithDiagnostics($changed[$at]);
            $added = array_values(array_diff(array_column($written->diagnostics, 'path'), array_column($plain->diagnostics, 'path')));
            self::assertSame($plain->source, $written->source);
            self::assertCount(count($plain->diagnostics) + 1, $written->diagnostics);
            self::assertSame([str_repeat('/children/0', $at === 0 ? 2 : 4) . '/lang'], $added);
        }
    }
}
