<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\MetadataRoot;
use MarkupCarve\Carve\Ast\Value\MetadataRootFields;
use MarkupCarve\Carve\Ast\Value\MetadataValueInlines;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use PHPUnit\Framework\TestCase;

final class NodeWalkerTest extends TestCase
{
    public function testSlotOrderTracksThePinnedSchema(): void
    {
        $schema = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/node-slots.json'), true);
        self::assertIsArray($schema);
        self::assertSame($schema['nodes'], NodeSlotOrder::BY_KIND);
    }

    public function testVisitsEveryStructuralSlotInSchemaOrder(): void
    {
        $extension = new BlockExtension(
            children: [new Paragraph([new Text('body')])],
            name: 'example.card',
            fallback: [new Paragraph([new Text('fallback')])],
            version: '1',
            slots: new NodeSlots(['caption' => [new Paragraph([new Text('slot')])]]),
        );
        $document = new Document(
            children: [$extension],
            astVersion: '2.0',
            metadata: new MetadataRoot(title: [new Text('title')]),
        );
        $walker = new NodeWalker($document);

        self::assertSame(
            ['document', 'block_extension', 'paragraph', 'text', 'paragraph', 'text', 'paragraph', 'text', 'text'],
            array_map(static fn ($node): string => $node->type()->value, iterator_to_array($walker->walk(), false)),
        );
        self::assertSame(3, count(iterator_to_array($walker->filter(NodeType::Paragraph), false)));
        self::assertSame(4, count(iterator_to_array($walker->filter(Text::class), false)));
    }

    public function testWildcardSlotsUseDeclarationAndSortedMetadataOrder(): void
    {
        $extension = new BlockExtension(
            children: [],
            name: 'example.card',
            fallback: [],
            version: '1',
            slots: new NodeSlots([
                'second' => [new Paragraph([new Text('second')])],
                'first' => [new Paragraph([new Text('first')])],
            ]),
        );
        $document = new Document(
            children: [$extension],
            astVersion: '2.0',
            extensions: [new DocumentExtensionsItem('example.card', false, '1', ['first', 'second'])],
            metadata: new MetadataRoot(fields: new MetadataRootFields([
                'z' => new MetadataValueInlines('inlines', [new Text('z')]),
                'a' => new MetadataValueInlines('inlines', [new Text('a')]),
            ])),
        );

        self::assertSame(
            ['first', 'second', 'a', 'z'],
            array_map(
                static fn (Text $node): string => $node->value,
                iterator_to_array((new NodeWalker($document))->filter(Text::class), false),
            ),
        );
    }
}
