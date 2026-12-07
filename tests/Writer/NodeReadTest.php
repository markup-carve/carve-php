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
        CRV;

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
        $this->assertNull(NodeRead::kind(null));
        $this->assertNull(NodeRead::children(null));
        $this->assertSame([], NodeRead::childList(null));
        $this->assertSame('', NodeRead::value(null));
        $this->assertFalse(NodeRead::has(null, 'marker'));
    }

    /**
     * @param array<string, mixed> $array
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function compare(array $array, Node $node): int
    {
        $this->assertSame(NodeRead::kind($node), NodeRead::kind($array));
        foreach (['value', 'spacing', 'dir', 'lang', 'level', 'tight', 'marker', 'caption', 'title'] as $field) {
            $this->assertSame(NodeRead::string($node, $field), NodeRead::string($array, $field), $field);
            $this->assertSame(NodeRead::int($node, $field), NodeRead::int($array, $field), $field);
            $this->assertSame(NodeRead::bool($node, $field), NodeRead::bool($array, $field), $field);
            $this->assertSame(NodeRead::has($node, $field), NodeRead::has($array, $field), $field);
        }
        $children = NodeRead::children($node);
        $arrayChildren = NodeRead::children($array);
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
