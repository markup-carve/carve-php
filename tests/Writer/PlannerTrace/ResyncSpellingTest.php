<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\Spell;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\Inline;
use PHPUnit\Framework\TestCase;

final class ResyncSpellingTest extends TestCase
{
    public function testCellCodeWithLineFeedKeepsTheOrdinarySpelling(): void
    {
        $code = new Node('code', '', ['type' => 'code', 'value' => "a\nb"]);
        $memo = new WriterState(new TreeSpell());
        $ordinary = new WriterState(new TreeSpell());

        self::assertSame('`a b`', $memo->spell->inlineForResync($memo, $code, Spell::IN_CELL));
        self::assertSame(
            $ordinary->spell->inline($ordinary, $code, Spell::IN_CELL),
            $memo->spell->inlineForResync($memo, $code, Spell::IN_CELL),
        );
    }

    public function testCodeMemoUsesObjectIdentityAfterAnIdIsRecycled(): void
    {
        $writer = new WriterState(new TreeSpell());
        $first = new Node('code', '', ['type' => 'code', 'value' => 'a']);
        $id = spl_object_id($first);
        self::assertSame('`a`', $writer->spell->inlineForResync($writer, $first, 0));
        unset($first);
        $second = new Node('code', '', ['type' => 'code', 'value' => 'b']);

        self::assertSame($id, spl_object_id($second));
        self::assertSame('`b`', $writer->spell->inlineForResync($writer, $second, 0));
    }

    public function testPlainTextLengthFallsBackForCarriageReturn(): void
    {
        $writer = new WriterState(new TreeSpell());
        $plain = Node::text('a[b');
        $writer->escapes[spl_object_id($plain)] = [1];

        self::assertSame(
            strlen($writer->spell->inline($writer, $plain, 0)),
            $writer->spell->plainTextLength($writer, $plain, 0),
        );
        $writer->escapes[spl_object_id($plain)] = [1, 1];
        self::assertSame(
            strlen($writer->spell->inline($writer, $plain, 0)),
            $writer->spell->plainTextLength($writer, $plain, 0),
        );
        self::assertNull($writer->spell->plainTextLength($writer, Node::text("a\rb"), 0));
    }

    public function testQuotedBraceBackslashUsesTracedLength(): void
    {
        $node = Node::text('{x="a\\!"}|');
        foreach ([0, Spell::IN_CELL] as $flags) {
            $writer = new WriterState(new TreeSpell());
            self::assertSame(
                strlen($writer->spell->inline($writer, $node, $flags)),
                $writer->spell->plainTextLength($writer, $node, $flags),
            );
        }
    }

    public function testCodeSpanMemoKeepsNumericValuesAfterEviction(): void
    {
        for ($i = 0; $i <= 512; $i++) {
            Inline::codeSpan('reset_' . $i);
        }
        for ($i = 0; $i <= 512; $i++) {
            Inline::codeSpan((string)$i);
        }

        self::assertSame('`0`', Inline::codeSpan('0'));
    }
}
