<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Resolve\WalkView;
use PHPUnit\Framework\TestCase;

final class WalkCallView6692Test extends TestCase
{
    public function testDeclaredSlotOrderBelongsToEachWalk(): void
    {
        $first = Node::of(NodeType::Paragraph);
        $second = Node::of(NodeType::Paragraph);
        $extension = Node::of(NodeType::BlockExtension);
        $extension->f = [
            'name' => 'example',
            'slots' => ['a' => [$first], 'b' => [$second]],
            'fallback' => Node::of(NodeType::Paragraph),
        ];
        $extension->slotView = true;
        $a = $this->document($extension, ['a', 'b']);
        $b = $this->document($extension, ['b', 'a']);
        $aView = new WalkView([]);
        $bView = new WalkView([]);

        self::assertSame([$extension], Walk::kids($a, $aView));
        self::assertSame([$first, $second], Walk::kids($extension, $aView));
        self::assertSame([$extension], Walk::kids($b, $bView));
        self::assertSame([$second, $first], Walk::kids($extension, $bView));
        self::assertSame([$first, $second], Walk::kids($extension, $aView));
    }

    /**
     * @param \MarkupCarve\Carve\Node $extension
     * @param list<string> $slots
     */
    private function document(Node $extension, array $slots): Node
    {
        $doc = Node::of(NodeType::Document, [$extension]);
        $doc->f['extensions'] = [['name' => 'example', 'slots' => $slots]];

        return $doc;
    }
}
