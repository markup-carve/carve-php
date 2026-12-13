<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

final class NodeSourceOwnership6692Test extends TestCase
{
    public function testSourceBelongsOnlyToTheParsedTreeObject(): void
    {
        $document = Node::of(NodeType::Document);
        $document->rememberSource("= A\n");
        $copy = clone $document;

        self::assertSame("= A\n", $document->sourceText());
        self::assertNull($copy->sourceText());

        $copy->rememberSource("= B\n");
        self::assertSame("= B\n", $copy->sourceText());
        self::assertSame("= A\n", $document->sourceText());
    }
}
