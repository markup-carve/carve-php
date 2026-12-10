<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Ast;

use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class NodeWalkerChildrenTest extends TestCase
{
    public function testChildrenAreTheDirectNodesOfEverySlot(): void
    {
        $document = Carve::parse("|= a |\n| b |\n^ Cap\n\nText.\n");
        $walker = new NodeWalker($document);
        $table = $document->children[0];

        $this->assertInstanceOf(Table::class, $table);
        $this->assertSame($document->children, $walker->children($document));
        $kinds = array_map(static fn (Node $n): string => $n::class, $walker->children($table));
        $this->assertContains(Caption::class, $kinds);
        $this->assertNotContains(Text::class, $kinds);
        $paragraph = $document->children[1];
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertSame($paragraph->children, $walker->children($paragraph));
    }
}
