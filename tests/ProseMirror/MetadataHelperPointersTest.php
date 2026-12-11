<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class MetadataHelperPointersTest extends TestCase
{
    public function testInlineHelperRetainsPointerInsideMetadataTitle(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div(
                        [],
                        metadata: new Metadata(title: $helpers['inlines']($pm['content'])),
                    ),
                ),
            ],
        ];
        $doc = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'host',
                    'content' => [['type' => 'text', 'text' => 'title']],
                ],
            ],
        ];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0/content/0', $pointers['/children/0/metadata/title/0']);
    }
}
