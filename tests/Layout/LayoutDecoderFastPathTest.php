<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Layout\LayoutNode;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class LayoutDecoderFastPathTest extends TestCase
{
    public function testParserOffsetsTakeTheFastPath(): void
    {
        $entry = ['path' => '/children/0', 'startOffset' => 0, 'endOffset' => 3];
        $decoder = new LayoutDecoder();
        $fastPath = new ReflectionMethod($decoder, 'builtNode');

        $node = $fastPath->invoke($decoder, $entry);
        self::assertInstanceOf(LayoutNode::class, $node);
        self::assertSame(0, $node->startOffset);
        self::assertSame(3, $node->endOffset);
        self::assertEquals($decoder->layout(['nodes' => [$entry]]), $decoder->built(['nodes' => [$entry]]));
    }
}
