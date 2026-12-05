<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;

final class TypedPathCopyTest extends TestCase
{
    public function testNestedChildReplacementLeavesTheOriginalTreeUntouched(): void
    {
        $original = new Document([new Paragraph([new Text('old')])], '2.0');
        $paragraph = $original->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $changed = $original->withChild(0, $paragraph->withChild(0, new Text('new')));

        self::assertSame('old', $original->children[0]->children[0]->value);
        self::assertSame('new', $changed->children[0]->children[0]->value);
        self::assertSame($original->astVersion, $changed->astVersion);
        self::assertSame(
            ['new'],
            array_map(
                static fn (Text $node): string => $node->value,
                iterator_to_array((new NodeWalker($changed))->filter(Text::class), false),
            ),
        );
    }

    public function testChildReplacementRefusesAnAbsentIndex(): void
    {
        $document = new Document([new Paragraph([new Text('old')])], '2.0');

        $this->expectException(OutOfBoundsException::class);
        $document->withChild(1, new Paragraph([new Text('new')]));
    }
}
