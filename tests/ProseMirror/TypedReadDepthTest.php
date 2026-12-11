<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class TypedReadDepthTest extends TestCase
{
    public function testTheDirectTypedReaderKeepsTheBlockDepthLimit(): void
    {
        $node = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]];
        for ($level = 0; $level <= Tables::BLOCK_DEPTH; $level++) {
            $node = ['type' => 'div', 'children' => [$node]];
        }

        $doc = ['type' => 'doc', 'content' => [['type' => 'carveBlock', 'attrs' => ['carve' => $node]]]];
        try {
            (new ProseMirrorToCarve())->toTree($doc);
            self::fail('A tree beyond the block depth limit was accepted');
        } catch (CarveTreeError $error) {
            self::assertSame(TreeErrorReason::TooDeep, $error->reason);
        }
    }
}
