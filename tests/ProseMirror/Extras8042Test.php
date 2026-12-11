<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\ProseMirror\IgnoredAttribute;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;
use stdClass;

final class Extras8042Test extends TestCase
{
    public function testDeclaredIgnoredAttributesAreReportedAsTypedRecordsInTheResult(): void
    {
        $mapping = [

            'nodes' => [

                'badge' => MappingEntry::declared(
                    Placement::Inline,
                    'badge',
                    ['name'],
                    ignoredAttributes: ['displayColor'],
                ),
            ],
        ];
        $doc = [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [['type' => 'badge', 'attrs' => ['name' => 'a', 'displayColor' => 'red']]],
                ],
            ],
        ];
        $result = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc);

        self::assertCount(1, $result->ignoredAttributes);
        $ignored = $result->ignoredAttributes[0];
        self::assertInstanceOf(IgnoredAttribute::class, $ignored);
        self::assertSame('/content/0/content/0', $ignored->path);
        self::assertSame('badge', $ignored->nodeType);
        self::assertSame('displayColor', $ignored->attribute);
        self::assertSame('"red"', $ignored->value->json);
        self::assertSame(NodeType::TableCell, ProseMirrorToCarve::carveTypeFor('tableHeader'));
    }

    public function testOverlappingAttributeDeclarationsAreRejected(): void
    {
        $this->expectException(CarveOptionError::class);
        new ProseMirrorToCarve([

            'nodes' => [

                'badge' => MappingEntry::declared(
                    Placement::Inline,
                    'badge',
                    ['name'],
                    ignoredAttributes: ['name'],
                ),
            ],
        ]);
    }

    public function testMalformedIgnoredAttributeListsFailAtConstruction(): void
    {
        foreach ([[new stdClass()], ['name' => 'displayColor'], ['carve'], ['a', 'a']] as $ignored) {
            try {
                new ProseMirrorToCarve([

                    'nodes' => [

                        'badge' => MappingEntry::custom(
                            toTree: static fn (): null => null,
                            ignoredAttributes: $ignored,
                        ),
                    ],
                ]);
                self::fail('Malformed ignoredAttributes passed validation');
            } catch (CarveOptionError) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testStockStrikeAndLinkMarksSaveAndLoad(): void
    {
        $doc = [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [

                            'type' => 'text',
                            'text' => 'x',
                            'marks' => [
                                ['type' => 'strike'],
                                ['type' => 'link', 'attrs' => ['href' => '/u']],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $bridge = new ProseMirrorToCarve();
        self::assertSame("{~[x](/u)~}\n", $bridge->convert($doc));
        self::assertSame([], $bridge->ignoredAttributes());
        $loaded = (new ProseMirrorRenderer())->renderSource($bridge->convert($doc));
        self::assertSame(['strike', 'link'], array_column($loaded['content'][0]['content'][0]['marks'], 'type'));
    }

    public function testNestedSameTypeDoesNotEmitTwoMarksOnATextRange(): void
    {
        $loaded = (new ProseMirrorRenderer())->renderSource("*a *b* c*\n");
        foreach ($loaded['content'][0]['content'] as $inline) {
            $types = array_column($inline['marks'] ?? [], 'type');
            self::assertSame(array_values(array_unique($types)), $types);
        }
    }

    public function testHostMarkListWithDuplicatesIsNormalized(): void
    {
        $mapping = [

            'nodes' => [

                'hostText' => MappingEntry::custom(fromTree: static fn ($node): ?array => $node instanceof Text
            ? ['type' => 'text', 'text' => $node->value, 'marks' => [['type' => 'strike'], ['type' => 'strike']]]
            : null),
            ],
        ];
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource("x\n");

        self::assertSame(['strike'], array_column($loaded['content'][0]['content'][0]['marks'], 'type'));
    }
}
