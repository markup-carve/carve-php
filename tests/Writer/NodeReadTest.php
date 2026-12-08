<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

/**
 * The read layer gives the same value for the writer's decoded array and for the readonly node it was read from.
 */
final class NodeReadTest extends TestCase
{
    private const SOURCE = <<<'CRV'
        # Title _here_ {#t}

        - one
        - [x] two

          more

        3. three

        > quote "x"

        Term
        : description

        ``` php
        $a = 1;
        ```

        Text[^n] with `code` and [a link](https://example.com "t").

        [^n]: Note.

        | a | b |

        ::: chart [Sales] "T"
        body
        :::

        * a
        * b

        5) five

        ``` php
        x
        ```
        ^ Caption {.c #i}
        CRV;

    /**
     * C2-A-228: the writer ignores node ids, so a typed node equals a read-back that has none.
     */
    public function testEqualIgnoresNodeIds(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","id":"p",'
            . '"children":[{"type":"text","id":"t","value":"a"}]}]}';
        $paragraph = Carve::decodeTree($json)->children[0];
        $read = (new ReadonlyInput(kinds: true, nodeIds: false))->subtree($paragraph);

        self::assertTrue((new NodeRead())->equal($paragraph, $read));
    }

    public function testArrayAndReadonlyFormsAgree(): void
    {
        $document = Carve::parse(self::SOURCE);
        $input = new ReadonlyInput(kinds: true);
        $array = $input->tree($document);
        $checked = $this->compare($array, $document);

        $this->assertGreaterThan(30, $checked);
    }

    public function testAbsentNodeReadsAsNothing(): void
    {
        $read = new NodeRead();
        $this->assertNull($read->kind(null));
        $this->assertNull($read->children(null));
        $this->assertSame([], $read->childList(null));
        $this->assertSame('', $read->value(null));
        $this->assertFalse($read->has(null, 'marker'));
    }

    /**
     * @param array<string, mixed> $array
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function compare(array $array, Node $node): int
    {
        $read = new NodeRead();
        $this->assertSame($read->kind($node), $read->kind($array));
        foreach (['value', 'spacing', 'dir', 'lang', 'level', 'tight', 'marker', 'caption', 'title'] as $field) {
            $this->assertSame($read->string($node, $field), $read->string($array, $field), $field);
            $this->assertSame($read->int($node, $field), $read->int($array, $field), $field);
            $this->assertSame($read->bool($node, $field), $read->bool($array, $field), $field);
            $this->assertSame($read->has($node, $field), $read->has($array, $field), $field);
        }
        $methods = [
            'markerKind', 'markerDelimiter', 'markerChar', 'markerStart', 'markerStyle', 'taskMark', 'isTask', 'classes',
            'hasId', 'sourceForm', 'sourceName', 'sourceBody', 'sourceTitle', 'sourceGroupLabel', 'endLine',
        ];
        foreach ($methods as $method) {
            $this->assertSame($read->{$method}($node), $read->{$method}($array), $method);
        }
        $this->assertSame($read->node($node, 'caption') === null, $read->node($array, 'caption') === null);
        $this->assertSame($read->nodes($node, 'title') === null, $read->nodes($array, 'title') === null);
        $children = $read->children($node);
        $arrayChildren = $read->children($array);
        $this->assertSame($children === null, $arrayChildren === null);
        $count = 1;
        foreach ($children ?? [] as $at => $child) {
            $arrayChild = $arrayChildren[$at] ?? null;
            $this->assertIsArray($arrayChild);
            $this->assertInstanceOf(Node::class, $child);
            $count += $this->compare($arrayChild, $child);
        }

        return $count;
    }
}
