<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\ProseMirror\Kit;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `mapping` option: a host's own ProseMirror nodes and marks, both directions.
 */
final class MappingTest extends TestCase
{
    public function testInvalidDocumentUsesPublicErrorFamily(): void
    {
        try {
            (new ProseMirrorToCarve())->toTree(['type' => 'paragraph']);
            self::fail('A non-document must be refused');
        } catch (CarveOptionError $error) {
            self::assertSame('doc', $error->option);
            self::assertSame('/doc', $error->path);
        }
    }

    /**
     * @var array
     */
    private const MAPPING = [
        'nodes' => [
            'placeholderToken' => ['as' => 'span', 'class' => 'placeholder', 'attributes' => ['name']],
            'poll' => ['as' => 'div', 'class' => 'poll', 'attributes' => ['question', 'votes']],
        ],
        'marks' => ['textStyle' => ['as' => 'span', 'class' => 'text-style', 'attributes' => ['color']]],
    ];

    /**
     * @var string
     */
    private const SOURCE = "Dear []{.placeholder name=first}, [red]{.text-style color=#f00} and *[bold red]{.text-style color=#f00}*\n\n"
        . "{question=Lunch? votes=3}\n::: poll\n\n:::\n";

    /**
     * @return array<string, mixed>
     */
    private static function hostDoc(): array
    {
        return [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Dear '],
                        ['type' => 'placeholderToken', 'attrs' => ['name' => 'first']],
                        ['type' => 'text', 'text' => ', '],
                        ['type' => 'text', 'text' => 'red', 'marks' => [['type' => 'textStyle', 'attrs' => ['color' => '#f00']]]],
                        ['type' => 'text', 'text' => ' and '],
                        [

                            'type' => 'text',
                            'text' => 'bold red',
                            'marks' => [
                                ['type' => 'bold'],
                                ['type' => 'textStyle', 'attrs' => ['color' => '#f00']],
                            ],
                        ],
                    ],
                ],
                ['type' => 'poll', 'attrs' => ['question' => 'Lunch?', 'votes' => 3]],
            ],
        ];
    }

    public function testADeclaredMappingSavesAndLoadsTheHostTypes(): void
    {
        $bridge = new ProseMirrorToCarve(mapping: DeclaredMappings::fromFixture(self::MAPPING));
        $this->assertSame(self::SOURCE, $bridge->convert(self::hostDoc()));
        $this->assertSame([], IgnoredReport::rows($bridge));

        $loaded = (new ProseMirrorRenderer(mapping: DeclaredMappings::fromFixture(self::MAPPING)))->renderSource(self::SOURCE);
        $paragraph = $loaded['content'][0]['content'];
        $this->assertSame(['type' => 'placeholderToken', 'attrs' => ['name' => 'first']], $paragraph[1]);
        $this->assertSame([['type' => 'textStyle', 'attrs' => ['color' => '#f00']]], $paragraph[3]['marks']);
        $this->assertSame('bold', $paragraph[5]['marks'][0]['type']);
        $this->assertSame(['type' => 'textStyle', 'attrs' => ['color' => '#f00']], $paragraph[5]['marks'][1]);
        // A key/value pair holds text, so a number loads back as a string.
        $this->assertSame(['type' => 'poll', 'attrs' => ['question' => 'Lunch?', 'votes' => '3']], $loaded['content'][1]);
        $this->assertSame(self::SOURCE, $bridge->convert($loaded));
    }

    public function testAnUnrecordedHostMarkKeepsItsPlaceOnSecondSave(): void
    {
        $source = "note [*marked*]{.text-style color=#c00} end\n";
        $mapping = DeclaredMappings::fromFixture(self::MAPPING);
        $bridge = new ProseMirrorToCarve(mapping: $mapping);
        $loaded = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source);

        self::assertSame($source, $bridge->convert($loaded));
        $mixedDepth = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x', 'marks' => [
                                ['type' => 'link', 'attrs' => ['href' => 'https://example.com', 'carve' => ['$depth' => 2]]],
                                ['type' => 'textStyle', 'attrs' => ['color' => '#c00']],
                                ['type' => 'bold', 'attrs' => ['carve' => ['$depth' => 0]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("*[[x]{.text-style color=#c00}](https://example.com)*\n", $bridge->convert($mixedDepth));
        $kitOutside = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x', 'marks' => [
                                ['type' => 'textStyle', 'attrs' => ['color' => '#c00']],
                                ['type' => 'bold', 'attrs' => ['carve' => ['$depth' => 0]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("*[x]{.text-style color=#c00}*\n", $bridge->convert($kitOutside));
        $deletedOuter = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x',
                            'marks' => [
                                ['type' => 'bold', 'attrs' => ['carve' => ['$depth' => 1]]],
                                ['type' => 'textStyle', 'attrs' => ['color' => '#c00']],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("*[x]{.text-style color=#c00}*\n", $bridge->convert($deletedOuter));
        $normalizedThree = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x',
                            'marks' => [
                                ['type' => 'italic', 'attrs' => ['carve' => ['$depth' => 1]]],
                                ['type' => 'textStyle', 'attrs' => ['color' => '#c00']],
                                ['type' => 'bold', 'attrs' => ['carve' => ['$depth' => 0]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("*/[x]{.text-style color=#c00}/*\n", $bridge->convert($normalizedThree));
        $noDepthGap = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x',
                            'marks' => [
                                ['type' => 'bold', 'attrs' => ['carve' => ['$depth' => 0]]],
                                ['type' => 'textStyle', 'attrs' => ['color' => '#c00']],
                                ['type' => 'italic', 'attrs' => ['carve' => ['$depth' => 1]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("*/[x]{.text-style color=#c00}/*\n", $bridge->convert($noDepthGap));
        for ($variant = 0; $variant < 1000; $variant++) {
            $marks = [['type' => 'textStyle', 'attrs' => ['color' => '#c00']], ['type' => 'bold']];
            if ($variant % 2 !== 0) {
                $marks = array_reverse($marks);
            }
            $doc = [

                'type' => 'doc',
                'content' => [
                    [

                        'type' => 'paragraph',
                        'content' => [
                            ['type' => 'text', 'text' => "before{$variant} "],
                            ['type' => 'text', 'text' => "mark{$variant}", 'marks' => $marks],
                            ['type' => 'text', 'text' => " after{$variant}"],
                        ],
                    ],
                ],
            ];
            $first = $bridge->convert($doc);
            $again = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($first);
            self::assertSame($first, $bridge->convert($again));
        }
    }

    /**
     * @return array<string, array{class-string, array<string, mixed>, string}>
     */
    public static function unknownTopLevelKeys(): array
    {
        return [
            'reader wrapped call' => [ProseMirrorToCarve::class, ['mapping' => self::MAPPING], 'mapping'],
            'renderer wrapped call' => [ProseMirrorRenderer::class, ['mapping' => self::MAPPING], 'mapping'],
            'reader typo' => [ProseMirrorToCarve::class, ['nodse' => self::MAPPING['nodes']], 'nodse'],
            'renderer typo' => [ProseMirrorRenderer::class, ['nodes' => self::MAPPING['nodes'], 'makrs' => []], 'makrs'],
        ];
    }

    /**
     * @param class-string $constructor
     * @param array<string, mixed> $mapping
     * @param string $key
     */
    #[DataProvider('unknownTopLevelKeys')]
    public function testAnUnknownTopLevelKeyIsRefusedAtConstruction(string $constructor, array $mapping, string $key): void
    {
        try {
            new $constructor($mapping);
            $this->fail('The constructor accepted an unknown mapping key');
        } catch (CarveOptionError $error) {
            $this->assertSame('mapping', $error->option);
            $this->assertSame('/mapping/' . $key, $error->path);
            $this->assertSame(OptionErrorReason::UnknownOption, $error->reason);
            $this->assertStringContainsString('unknown key "' . $key . '"; pass the table itself', $error->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherShapes(): array
    {
        return [
            'two classes' => ["[x]{.text-style .big color=red}\n"],
            'an id' => ["[x]{.text-style #id}\n"],
            'an undeclared key' => ["[x]{.text-style size=2}\n"],
            'an atom with text' => ["[x]{.placeholder name=a}\n"],
            'an atom with blocks' => ["::: poll\nx\n:::\n"],
        ];
    }

    #[DataProvider('otherShapes')]
    public function testASpanOfAnotherShapeStaysAKitNode(string $source): void
    {
        $json = (new ProseMirrorRenderer(mapping: DeclaredMappings::fromFixture(self::MAPPING)))->renderJson(Carve::parse($source));
        $this->assertStringNotContainsString('"type":"textStyle"', $json);
        $this->assertStringNotContainsString('"type":"placeholderToken"', $json);
        $this->assertStringNotContainsString('"type":"poll"', $json);
        $back = (new ProseMirrorToCarve(mapping: DeclaredMappings::fromFixture(self::MAPPING)))->savedTree($json)['tree'];
        $this->assertTrue(TreeEquality::equal(self::arrays(Kit::decode(Carve::encodeTree(Carve::parse($source)))), self::arrays($back)));
    }

    public function testADeclaredNodeWithContentHoldsItsBlocks(): void
    {
        $mapping = ['nodes' => ['note' => MappingEntry::declared(Placement::Block, 'note', content: true)]];
        $doc = [

            'type' => 'doc',
            'content' => [
                ['type' => 'note', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]]],
            ],
        ];
        $source = (new ProseMirrorToCarve(mapping: $mapping))->convert($doc);
        $this->assertSame("{.note}\n:::\nx\n:::\n", $source);
        $this->assertSame('note', (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source)['content'][0]['type']);

        $this->expectExceptionMessage('the ProseMirror node "note" has content; map it with content: true');
        (new ProseMirrorToCarve(mapping: ['nodes' => ['note' => MappingEntry::declared(Placement::Block, 'note')]]))->convert($doc);
    }

    public function testAHostBlockKeepsItsPlaceOnlyWithTheCarveAttribute(): void
    {
        $source = "{.poll question=Lunch?}\n:::\n:::\n\nText.\n";
        foreach ([true => [0, 1], false => [null, 1]] as $carve => $origins) {
            $mapping = ['nodes' => ['poll' => MappingEntry::declared(Placement::Block, 'poll', ['question'], carve: (bool)$carve)]];
            $doc = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source);
            $this->assertSame($carve ? ['$index' => 0] : null, $doc['content'][0]['attrs']['carve'] ?? null);
            $this->assertSame($origins, (new ProseMirrorToCarve(mapping: $mapping))->savedTree($doc)['origins']);
        }
    }

    public function testAnUndeclaredAttributeIsReported(): void
    {
        $bridge = new ProseMirrorToCarve(mapping: DeclaredMappings::fromFixture(self::MAPPING));
        $bridge->convert([

            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'placeholderToken', 'attrs' => ['name' => 'a', 'size' => 2]]]],
            ],
        ]);
        $this->assertSame(
            [['path' => '/content/0/content/0', 'type' => 'placeholderToken', 'attribute' => 'size', 'value' => 2]],
            IgnoredReport::rows($bridge),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function errors(): array
    {
        $mark = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'textStyle']]],
                    ],
                ],
            ],
        ];

        return [
            'unregistered node' => [self::hostDoc(), [], 'no Carve node for the ProseMirror inline "placeholderToken"'],
            'unregistered mark' => [$mark, [], 'no Carve node for the ProseMirror mark "textStyle"'],
            'bad mark kind' => [
                $mark,
                ['marks' => ['textStyle' => MappingEntry::declared(Placement::Block, 'x')]],
                'mapping: the mark "textStyle"',
            ],
            'span as a block' => [
                ['type' => 'doc', 'content' => [['type' => 'placeholderToken', 'attrs' => ['name' => 'a']]]],
                DeclaredMappings::fromFixture(self::MAPPING),
                '"placeholderToken" is mapped to a span and cannot stand as a block',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $mapping
     * @param string $message
     */
    #[DataProvider('errors')]
    public function testAnUnmappedOrBadlyMappedTypeThrows(array $doc, array $mapping, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        (new ProseMirrorToCarve(mapping: $mapping))->convert($doc);
    }

    public function testCallbacksConvertBothWays(): void
    {
        $mapping = [
            'nodes' => [
                'mention' => MappingEntry::custom(
                    toTree: static fn (array $pm): Span => new Span(
                        children: [new Text($pm['attrs']['label'])],
                        attrs: new Attributes(classes: ['mention'], keyValues: [['data-id', $pm['attrs']['id']]]),
                    ),
                    fromTree: static fn (Node $node, array $helpers): ?array => $helpers['position'] === 'inline'
                        && $node instanceof Span && ($node->attrs?->classes[0] ?? null) === 'mention'
                        ? [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => $node->attrs?->keyValues[0][1],
                                'label' => $node->children[0]->value,
                            ],
                        ]
                        : null,
                ),
                'callout' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div(
                        children: $helpers['blocks']($pm['content']),
                        attrs: new Attributes(classes: ['callout']),
                    ),
                    fromTree: static fn (Node $node, array $helpers): ?array => $helpers['position'] === 'block'
                        && $node instanceof Div && ($node->attrs?->classes[0] ?? null) === 'callout'
                        ? ['type' => 'callout', 'content' => $helpers['blocks']($node->children)]
                        : null,
                ),
            ],
            'marks' => [
                'marker' => MappingEntry::custom(
                    toTree: static fn (array $mark): Highlight => new Highlight([]),
                    fromTree: static fn (Node $node): ?array => $node instanceof Highlight ? ['type' => 'marker'] : null,
                ),
            ],
        ];
        $doc = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Hi '],
                        ['type' => 'mention', 'attrs' => ['id' => '7', 'label' => 'Ann']],
                        ['type' => 'text', 'text' => ' '],
                        ['type' => 'text', 'text' => 'hot', 'marks' => [['type' => 'marker']]],
                    ],
                ],
                ['type' => 'callout', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Note']]]]],
            ],
        ];
        $source = "Hi [Ann]{.mention data-id=7} {=hot=}\n\n::: callout\nNote\n:::\n";
        $this->assertSame($source, (new ProseMirrorToCarve(mapping: $mapping))->convert($doc));
        $loaded = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source);
        $this->assertSame(['type' => 'mention', 'attrs' => ['id' => '7', 'label' => 'Ann']], $loaded['content'][0]['content'][1]);
        $this->assertSame([['type' => 'marker']], $loaded['content'][0]['content'][3]['marks']);
        $this->assertSame('callout', $loaded['content'][1]['type']);
        $this->assertSame($source, (new ProseMirrorToCarve(mapping: $mapping))->convert($loaded));
    }

    private static function arrays(mixed $value): mixed
    {
        return json_decode(Kit::encode(['v' => $value]), true)['v'];
    }
}
