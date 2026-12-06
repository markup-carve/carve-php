<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use PHPUnit\Framework\TestCase;

final class NodeWalkerUndeclaredSlotTest extends TestCase
{
    public function testAnUndeclaredExtensionSlotCannotBeSilentlySkipped(): void
    {
        $extension = new BlockExtension(
            children: [],
            name: 'example.card',
            fallback: [],
            version: '1',
            slots: new NodeSlots([
                'declared' => [],
                'extra' => [new Paragraph([new Text('lost')])],
            ]),
        );
        $document = new Document(
            children: [$extension],
            astVersion: '2.0',
            extensions: [new DocumentExtensionsItem('example.card', false, '1', ['declared'])],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Undeclared extension slot example.card/extra');
        iterator_to_array((new NodeWalker($document))->walk());
    }
}
