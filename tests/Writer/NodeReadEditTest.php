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
 * The node edits of `NodeRead` give the same node in both forms (#6658, stage W2f).
 */
final class NodeReadEditTest extends TestCase
{
    public function testWithChildrenKeepsTheFormAndTheOtherFields(): void
    {
        $read = new NodeRead();
        $node = new Paragraph([new Text('a')], attrs: new Attributes(id: 'p'));
        $array = (new ReadonlyInput(kinds: true))->subtree($node);

        $fromNode = $read->withChildren($node, [new Text('b')]);
        $fromArray = $read->withChildren($array, [(new ReadonlyInput(kinds: true))->subtree($read->text('b'))]);

        $this->assertInstanceOf(Paragraph::class, $fromNode);
        $this->assertSame('p', $read->attrId($fromNode));
        $this->assertSame($fromArray, (new ReadonlyInput(kinds: true))->subtree($fromNode));
        $this->assertSame(array_keys($array), array_keys($fromArray));
    }

    public function testWithValueAndWithoutInBothForms(): void
    {
        $read = new NodeRead();
        $node = new Text('a', attrs: new Attributes(id: 't'), lang: 'de');
        $array = (new ReadonlyInput(kinds: true))->subtree($node);

        $fromNode = $read->without($read->withValue($node, 'b'), 'attrs', 'lang');
        $fromArray = $read->without($read->withValue($array, 'b'), 'attrs', 'lang');

        $this->assertSame(['type' => NodeType::Text, 'value' => 'b'], $fromArray);
        $this->assertSame($fromArray, (new ReadonlyInput(kinds: true))->subtree($fromNode));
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
        $this->assertEquals([$read->softBreak()], $read->childList($read->document([$read->softBreak()])));
        $this->assertSame('colspan', $read->span($read->spanMark('colspan')));
    }
}
