<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class MarkerBodyLossTest extends TestCase
{
    public function testMarkerLosesItsOnlyTextNode(): void
    {
        foreach (['[^n]: ' => 3, '- ' => 4, '[^key]: - ' => 5] as $marker => $depth) {
            $written = Carve::formatWithDiagnostics($marker . "\r");
            self::assertSame($marker . "\r\n", $written->source);
            self::assertCount(1, $written->diagnostics);
            self::assertSame('structure-unspellable', $written->diagnostics[0]->code->value);
            self::assertSame(str_repeat('/children/0', $depth), $written->diagnostics[0]->path);
        }
    }

    public function testSurvivingBodyLosesOnlyItsValue(): void
    {
        $written = Carve::formatWithDiagnostics("[^n]: x\r");
        self::assertSame('field-unspellable', $written->diagnostics[0]->code->value);
        self::assertSame('/children/0/children/0/children/0/value', $written->diagnostics[0]->path);
    }

    public function testATaskOfOnlyACrKeepsItsMarkerBesideAnOmittedSibling(): void
    {
        $blocks = WriterTree::of(Carve::parse("- [x] \r"))['children'];
        array_unshift($blocks, ['type' => NodeType::Paragraph, 'children' => []]);
        $written = Writer::writeBlocksWithDiagnostics($blocks);
        self::assertSame("- [x] %%\n", $written->source);
        self::assertContains('/children/1/children/0/children/0/children/0', array_column($written->diagnostics, 'path'));
    }

    public function testAnAttributedParagraphOfOnlyACrIsLostBesideAnOmittedSibling(): void
    {
        $blocks = WriterTree::of(Carve::parse("- {.c}\n  \r"))['children'];
        array_unshift($blocks, ['type' => NodeType::Paragraph, 'children' => []]);
        $written = Writer::writeBlocksWithDiagnostics($blocks);
        self::assertSame("- %%\n", $written->source);
        self::assertContains('/children/1/children/0/children/0', array_column($written->diagnostics, 'path'));
    }
}
