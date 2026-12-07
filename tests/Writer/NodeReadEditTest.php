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
        $fromArray = $read->withChildren($array, [$read->text('b')]);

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

    public function testMadeNodesReadAsTheirKind(): void
    {
        $read = new NodeRead();

        $this->assertTrue($read->is($read->paragraph([], true), NodeType::CellParagraph));
        $this->assertSame([$read->softBreak()], $read->childList($read->document([$read->softBreak()])));
        $this->assertSame('<', $read->span($read->spanMark('<')));
    }
}
