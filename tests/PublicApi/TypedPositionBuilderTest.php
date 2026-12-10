<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Json\TreeEncoder;
use PHPUnit\Framework\TestCase;

final class TypedPositionBuilderTest extends TestCase
{
    public function testReadonlyPositionUsesTheSameColumnsAsAstEncoding(): void
    {
        $source = "one\r\nα\tβ\nlast";
        $encoder = TreeEncoder::positions($source);
        $start = strpos($source, 'β');
        self::assertIsInt($start);
        $end = $start + strlen('β');

        $typed = $encoder->typedPosition($start, $end, 'included.crv');
        $encoded = $encoder->position(($start << 32) | $end);

        self::assertSame($encoded, [
            'startLine' => $typed->startLine,
            'endLine' => $typed->endLine,
            'startColumn' => $typed->startColumn,
            'endColumn' => $typed->endColumn,
            'startOffset' => $typed->startOffset,
            'endOffset' => $typed->endOffset,
        ]);
        self::assertSame('included.crv', $typed->file);
    }
}
