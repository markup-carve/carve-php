<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\NodeReads;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\TestCase;

/**
 * The read layer gives for a readonly node what it gave for the writer's former decoded array (#6658).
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
     * C2-A-228: the writer ignores node ids, so a typed node equals one that has none.
     */
    public function testEqualIgnoresNodeIds(): void
    {
        $withIds = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","id":"p",'
            . '"children":[{"type":"text","id":"t","value":"a"}]}]}';
        $withoutIds = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph",'
            . '"children":[{"type":"text","value":"a"}]}]}';

        self::assertTrue((new NodeRead())->equal(Carve::decodeTree($withIds)->children[0], Carve::decodeTree($withoutIds)->children[0]));
    }

    public function testReadsAsTheFormerArrayForm(): void
    {
        $this->assertSame(NodeReads::recorded('blocks'), NodeReads::blocks(new NodeRead(), Carve::parse(self::SOURCE)));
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
}
