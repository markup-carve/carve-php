<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class MappingReviewTest extends TestCase
{
    public function testCaptionedCallbacksShareOneUncaptionedNode(): void
    {
        $seen = [];
        $first = function (Node $node) use (&$seen): ?array {
            if ($node instanceof BlockQuote) {
                $seen[] = $node;
            }

            return null;
        };
        $second = function (Node $node) use (&$seen): ?array {
            if (!$node instanceof BlockQuote) {
                return null;
            }
            $seen[] = $node;

            return ['type' => 'hostQuote'];
        };
        $mapping = [
            'nodes' => [
                'first' => MappingEntry::custom(fromTree: $first),
                'second' => MappingEntry::custom(fromTree: $second),
            ],
        ];

        (new ProseMirrorRenderer($mapping))->renderSource("> a\n^ b\n");

        self::assertCount(2, $seen);
        self::assertSame($seen[0], $seen[1]);
    }

    public function testDeclaredErrorsEscapeMappingNames(): void
    {
        $invalid = [
            'a/b' => [MappingEntry::declared(Placement::Inline, ''), '/mapping/nodes/a~1b'],
            'a~b' => [MappingEntry::declared(Placement::Inline, 'x', ['id']), '/mapping/nodes/a~0b'],
        ];
        foreach ($invalid as $name => [$entry, $expected]) {
            try {
                new ProseMirrorRenderer(['nodes' => [$name => $entry]]);
                self::fail('Invalid mapping accepted: ' . $name);
            } catch (CarveOptionError $error) {
                self::assertSame($expected, $error->path);
            }
        }
    }

    public function testCustomMarkRejectsLeafThatWouldLoseMarkedText(): void
    {
        $mapping = ['marks' => ['marker' => MappingEntry::custom(toTree: static fn (): Text => new Text('replacement'))]];
        $doc = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [['type' => 'text', 'text' => 'original', 'marks' => [['type' => 'marker']]]],
                ],
            ],
        ];

        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('typed inline container node');
        (new ProseMirrorToCarve($mapping))->toTree($doc);
    }

    public function testNestedCustomBlocksKeepTheirContent(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div($helpers['blocks']($pm['content'])),
                ),
            ],
        ];
        $child = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'kept']]];
        for ($depth = 0; $depth < 12; $depth++) {
            $child = ['type' => 'host', 'content' => [$child]];
        }
        $doc = ['type' => 'doc', 'content' => [$child]];

        $tree = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc);
        self::assertSame('/content/0' . str_repeat('/content/0', 12), $tree->pointers['/children/0' . str_repeat('/children/0', 12)]);
        $node = $tree->tree->children[0];
        for ($depth = 0; $depth < 12; $depth++) {
            self::assertInstanceOf(Div::class, $node);
            $node = $node->children[0];
        }
        self::assertInstanceOf(Paragraph::class, $node);
        self::assertSame('kept', $node->children[0]->value);
    }

    public function testChildHelperPointersSurviveInTitle(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div([], title: $helpers['inlines']($pm['content'])),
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
        self::assertSame('/content/0/content/0', $pointers['/children/0/title/0']);
    }

    public function testCustomBlocksNestedThroughBuiltInContainers(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div($helpers['blocks']($pm['content'])),
                ),
            ],
        ];
        $child = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'kept']]];
        for ($depth = 0; $depth < 12; $depth++) {
            $child = ['type' => $depth % 2 === 0 ? 'host' : 'blockquote', 'content' => [$child]];
        }
        $doc = ['type' => 'doc', 'content' => [$child]];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0' . str_repeat('/content/0', 12), $pointers['/children/0' . str_repeat('/children/0', 12)]);
    }

    public function testReusedTypedBlocksGetOccurrencePointers(): void
    {
        $shared = new Div([]);
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(toTree: static fn (): Div => $shared),
                'wrap' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div($helpers['blocks']($pm['content'])),
                ),
            ],
        ];
        $doc = [
            'type' => 'doc',
            'content' => [
                ['type' => 'wrap', 'content' => [['type' => 'host']]],
                ['type' => 'wrap', 'content' => [['type' => 'host']]],
            ],
        ];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0/content/0', $pointers['/children/0/children/0']);
        self::assertSame('/content/1/content/0', $pointers['/children/1/children/0']);
    }

    public function testPassThroughBlockKeepsChildPointer(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Node => $helpers['blocks']($pm['content'])[0],
                ),
            ],
        ];
        $doc = [
            'type' => 'doc',
            'content' => [
                [

                    'type' => 'host',
                    'content' => [
                        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'kept']]],
                    ],
                ],
            ],
        ];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0/content/0', $pointers['/children/0']);
        self::assertSame('/content/0/content/0/content/0', $pointers['/children/0/children/0']);
    }

    public function testPassThroughInlineKeepsChildPointer(): void
    {
        $mapping = [
            'nodes' => [
                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Node => $helpers['inlines']($pm['content'])[0],
                ),
            ],
        ];
        $doc = [
            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'host', 'content' => [['type' => 'text', 'text' => 'kept']]],
                    ],
                ],
            ],
        ];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0/content/0/content/0', $pointers['/children/0/children/0']);
    }
}
