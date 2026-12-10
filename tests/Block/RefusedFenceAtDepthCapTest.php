<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\TestCase;

final class RefusedFenceAtDepthCapTest extends TestCase
{
    public function testRefusedFenceLinesRemainInTheirParagraphUntilARealCloser(): void
    {
        $source = '';
        for ($run = 206; $run >= 7; $run--) {
            $source .= str_repeat(':', $run) . "\n";
        }
        $source .= "::::::\n:::::\n::::\n+\n\n::::\n:::::\n::::::\n";
        for ($run = 7; $run <= 206; $run++) {
            $source .= str_repeat(':', $run) . "\n";
        }
        $tree = Carve::parse($source);
        $node = $tree->children[0];
        for ($depth = 0; $depth < 199; $depth++) {
            self::assertSame('div', $node->type()->value);
            $node = $node->children[0];
        }

        self::assertSame('div', $node->type()->value);
        self::assertCount(2, $node->children);
        self::assertSame('paragraph', $node->children[0]->type()->value);
        self::assertSame('paragraph', $node->children[1]->type()->value);
        self::assertCount(7, $node->children[0]->children);
        self::assertStringContainsString(
            "\\::::::\n\\:::::\n\\::::\n\\+\n\n\\::::\n\\:::::\n\\::::::\n",
            Carve::formatWithDiagnostics($source)->source,
        );
    }

    public function testAncestorDivCloserInterruptsQuoteAtTheDepthCap(): void
    {
        $source = '';
        for ($run = 202; $run >= 7; $run--) {
            $source .= str_repeat(':', $run) . "\n";
        }
        $source .= ":::::\n::::\n:::\n> x\n\n::::\n:::::\n::::::\n";
        for ($run = 7; $run <= 202; $run++) {
            $source .= str_repeat(':', $run) . "\n";
        }

        $written = Carve::formatWithDiagnostics($source);
        self::assertSame([], $written->diagnostics);
        self::assertStringContainsString("> x\n:::\n", $written->source);

        $original = WriterTree::of(Carve::parse($source, null, false));
        $readBack = WriterTree::of(Carve::parse($written->source, null, false));
        unset($original['srcByteLength'], $readBack['srcByteLength']);
        self::assertSame($original, $readBack);
    }

    public function testRefusedFenceInsideTwoHundredQuotesNeedsNoEscape(): void
    {
        $prefix = str_repeat('> ', 200);
        $source = $prefix . "x\n" . $prefix . "::::\n" . $prefix . "tail\n";

        $written = Carve::formatWithDiagnostics($source);
        self::assertSame([], $written->diagnostics);
        self::assertSame($source, $written->source);
    }

    public function testUncountedLeafFencesStillInterruptAtTheDepthCap(): void
    {
        $prefix = str_repeat('> ', 200);
        foreach (['```' => 'code_block', '%%%' => 'comment'] as $mark => $type) {
            $source = $prefix . "x\n" . $prefix . $mark . "\n" . $prefix . "body\n" . $prefix . $mark . "\n";
            $node = Carve::parse($source);
            for ($depth = 0; $depth < 200; $depth++) {
                $node = $node->children[0];
            }
            self::assertSame(['paragraph', $type], array_map(static fn ($child) => $child->type()->value, $node->children));
        }
    }

    public function testFenceTextInsideCappedQuoteKeepsAncestorFenceEscapes(): void
    {
        $lines = [];
        for ($run = 204; $run >= 7; $run--) {
            $lines[] = '> ' . str_repeat(':', $run);
        }
        array_push($lines, '> ::::::', '> ::::', '> :::', '> +', '', '> ::::', '> :::::', '> ::::::');
        for ($run = 7; $run <= 204; $run++) {
            $lines[] = '> ' . str_repeat(':', $run);
        }
        $source = implode("\n", $lines) . "\n";

        $written = Carve::formatWithDiagnostics($source);
        self::assertSame(array_fill(0, 200, 'unclosed-container-fence'), $written->codes());
        self::assertStringContainsString("> \\::::\n> \\:::\n", $written->source);

        $original = WriterTree::of(Carve::parse($source, null, false));
        $readBack = WriterTree::of(Carve::parse($written->source, null, false));
        unset($original['srcByteLength'], $readBack['srcByteLength']);
        self::assertSame($original, $readBack);
    }
}
