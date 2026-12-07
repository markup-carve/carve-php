<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\TestCase;

/**
 * A field the writer's input leaves out reads as its default through the read layer, so it is no loss.
 */
final class InlineFieldDefaultsTest extends TestCase
{
    public function testMentionWithoutKindIsAUserMention(): void
    {
        $tree = [
            'type' => NodeType::Document,
            'children' => [
                ['type' => NodeType::Paragraph, 'children' => [['type' => NodeType::Mention, 'target' => 'bob']]],
            ],
        ];
        $result = Engine::writeWithDiagnostics($tree, null, []);

        $this->assertSame("@bob\n", $result->source);
        $this->assertSame([], $result->codes());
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
