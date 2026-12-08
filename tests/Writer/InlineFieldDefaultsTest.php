<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\CarveTreeError;
use PHPUnit\Framework\TestCase;

/**
 * A field the writer's input leaves out reads as its default through the read layer, so it is no loss.
 */
final class InlineFieldDefaultsTest extends TestCase
{
    public function testMentionWithoutKindIsRefused(): void
    {
        $tree = [
            'type' => NodeType::Document,
            'children' => [
                ['type' => NodeType::Paragraph, 'children' => [['type' => NodeType::Mention, 'target' => 'bob']]],
            ],
        ];
        // A mention names its kind; the writer refuses a tree no readonly node holds (carve-php#6658).
        $this->expectException(CarveTreeError::class);
        Engine::writeWithDiagnostics($tree, null, []);
    }

    public function testMentionOfAnotherKindLosesTheKind(): void
    {
        $tree = [
            'type' => NodeType::Document,
            'children' => [
                ['type' => NodeType::Paragraph, 'children' => [['type' => NodeType::Mention, 'target' => 'bob', 'kind' => 'team']]],
            ],
        ];

        $this->assertSame(['field-unspellable'], Engine::writeWithDiagnostics($tree, null, [])->codes());
    }
}
