<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Block\ParseSession;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use PHPUnit\Framework\TestCase;

final class MergedTaskTest extends TestCase
{
    public function testLossLocatesTheBoxOnItsPhysicalLine(): void
    {
        $written = Carve::formatWithDiagnostics("- +\n[x] \r");
        self::assertStringEndsWith('/task', (string)$written->diagnostics[0]->path);
        self::assertEquals(new ByteRange(4, 7), $written->diagnostics[0]->range);
    }

    public function testDirectTreeKeepsTheLateBox(): void
    {
        $source = "- +\n[ ] x";
        $sink = new TreeSink($source);
        (new ParseSession($sink))->parse($source);
        self::assertSame(['mark' => ' '], $sink->root->children[0]->children[0]->f['task']);
    }

    public function testMergedMarkerReadsOneTaskAtItsRequiredSpace(): void
    {
        foreach (['- ', '> - ', '1. ', 'A.  ', '- [ ] ', '-  ', "- \t", '-{.red} '] as $marker) {
            foreach (['[ ] x', "[x] foo\n\n[x]: /u", '[?]   x', '[-] ', '[X] - child'] as $body) {
                $source = $marker . "+\n" . $body;
                $this->assertSame(Carve::render($marker . $body), Carve::render($source), $source);
            }
        }
    }
}
