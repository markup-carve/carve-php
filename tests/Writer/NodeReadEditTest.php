<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

/**
 * The node edits of `NodeRead` copy a readonly node with the changed fields (#6658).
 */
final class NodeReadEditTest extends TestCase
{
    public function testWithChildrenKeepsTheFormAndTheOtherFields(): void
    {
        $read = new NodeRead();
        $node = new Paragraph([new Text('a')], attrs: new Attributes(id: 'p'));

        $fromNode = $read->withChildren($node, [new Text('b')]);

        $this->assertInstanceOf(Paragraph::class, $fromNode);
        $this->assertSame('p', $read->attrId($fromNode));
        $this->assertEquals(new Paragraph([new Text('b')], attrs: new Attributes(id: 'p')), $fromNode);
    }

    public function testWithValueAndWithout(): void
    {
        $read = new NodeRead();
        $node = new Text('a', attrs: new Attributes(id: 't'), lang: 'de');

        $fromNode = $read->without($read->withValue($node, 'b'), 'attrs', 'lang');

        $this->assertSame(['type' => NodeType::Text, 'value' => 'b'], (new ReadonlyInput(kinds: true))->subtree($fromNode));
    }

    public function testMadeNodesBecomeReadonlyInAReadonlyNode(): void
    {
        $read = new NodeRead();
        $node = new Paragraph([new Text('a')]);

        $edited = $read->withChildren($node, [$read->text('x'), $read->softBreak(), new Text('y')]);

        $this->assertInstanceOf(Paragraph::class, $edited);
        $this->assertSame(
            (new ReadonlyInput(kinds: true))->subtree($edited),
            (new ReadonlyInput(kinds: true))->subtree(new Paragraph([$read->text('x'), $read->softBreak(), $read->text('y')])),
        );
    }

    public function testMadeNodesReadAsTheirKind(): void
    {
        $read = new NodeRead();

        $this->assertTrue($read->is($read->paragraph([], true), NodeType::CellParagraph));
        $this->assertEquals([new Paragraph([])], $read->childList($read->document([$read->paragraph([])])));
        $this->assertSame('colspan', $read->span($read->spanMark('colspan')));
    }
}
