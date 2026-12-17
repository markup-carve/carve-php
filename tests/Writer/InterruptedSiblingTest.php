<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\TestCase;

final class InterruptedSiblingTest extends TestCase
{
    public function testLossAfterIntactImageStillRefusesSource(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
        {"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[
          {"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"abc"},{"type":"image","src":"u","alt":"a\n\nb"}
        ]}]}
        JSON);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/2', $result->diagnostics[0]->path);
        $this->expectException(CarveWriteError::class);
        Carve::write($tree);
    }

    public function testCoalescedTextAndMiddleParagraphSurviveMultipleInterruptions(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
        {"type":"document","astVersion":"3.0","children":[{"type":"block_quote","children":[
          {"type":"paragraph","children":[{"type":"code","value":"c\n| d"},{"type":"text","value":"a"},
            {"type":"text","value":"b"},{"type":"image","src":"u","alt":"nice"}]},
          {"type":"paragraph","children":[{"type":"code","value":"c\n| d"},
            {"type":"image","src":"u","alt":"a\n\nb"},{"type":"image","src":"u","alt":"x\n\ny"}]},
          {"type":"paragraph","children":[{"type":"text","value":"foo"}]},
          {"type":"paragraph","children":[{"type":"strong","children":[
            {"type":"code","value":"c\n| d"},{"type":"image","src":"u","alt":"a\n\nb"}]}]}
        ]}]}
        JSON);
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame(['structure-unspellable', 'structure-unspellable', 'structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/1/children/1', $result->diagnostics[0]->path);
        self::assertSame('/children/0/children/1/children/2', $result->diagnostics[1]->path);
        self::assertSame('/children/0/children/3/children/0', $result->diagnostics[2]->path);
    }
}
