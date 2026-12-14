<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\ProseMirror\Kit;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class HostMarkMetadataTest extends TestCase
{
    /**
     * @return array<string, array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>>
     */
    private static function mapping(): array
    {
        return [

            'marks' => [
                'textStyle' => MappingEntry::declared(Placement::Inline, 'text-style', ['color']),
                'comment' => MappingEntry::declared(Placement::Inline, 'comment', ['thread']),
            ],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unchangedSources(): array
    {
        return [
            'reproduction' => ["note [*marked*]{.text-style color=#c00} end\n"],
            'adjacent identical spans' => ["[a]{.text-style color=red}[b]{.text-style color=red}\n"],
            'adjacent nested spans' => ["[/x/]{.text-style color=red}[/y/]{.text-style color=red}\n"],
            'host marks against schema order' => ["[[x]{.text-style color=red}]{.comment thread=1}\n"],
            'host marks in schema order' => ["[[x]{.comment thread=1}]{.text-style color=red}\n"],
            'history A' => ["[/x/]{.text-style color=#c00}\n"],
            'history B' => ["*/[x]{.text-style color=#c00}/*\n"],
        ];
    }

    #[DataProvider('unchangedSources')]
    public function testMappedMarksRetainTheTreeOnAnUnchangedSave(string $source): void
    {
        $mapping = self::mapping();
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
        $saved = (new ProseMirrorToCarve($mapping))->convert($loaded);
        self::assertTrue(TreeEquality::equal(
            Kit::decode(Carve::encodeTree(Carve::parse($source))),
            Kit::decode(Carve::encodeTree(Carve::parse($saved))),
        ), $saved);
        self::assertSame($saved, (new ProseMirrorToCarve($mapping))->convert(
            (new ProseMirrorRenderer($mapping))->renderSource($saved),
        ));
    }

    public function testMappedMarksRecordMetadataRegardlessOfTheMappingFlag(): void
    {
        foreach ([false, true] as $flag) {
            $mapping = [

                'marks' => [

                    'textStyle' => MappingEntry::declared(
                        Placement::Inline,
                        'text-style',
                        ['color'],
                        carve: $flag,
                    ),
                ],
            ];
            $loaded = (new ProseMirrorRenderer($mapping))->renderSource("[x]{.text-style color=red}\n");
            self::assertSame(['$id' => 1, '$depth' => 0], $loaded['content'][0]['content'][0]['marks'][0]['attrs']['carve']);
        }
    }

    public function testCallbackMarkRecordsMetadata(): void
    {
        $mapping = [

            'marks' => [

                'host' => MappingEntry::custom(
                    fromTree: static fn (Node $node): ?array => $node instanceof Span
                    ? ['type' => 'host', 'attrs' => ['color' => 'red']] : null,
                    toTree: static fn (array $mark): Span => new Span([]),
                ),
            ],
        ];
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource("[x]{.text-style color=red}\n");
        self::assertSame(['$id' => 1, '$depth' => 0], $loaded['content'][0]['content'][0]['marks'][0]['attrs']['carve']);
    }

    public function testLegacyHostMarkTakesLowestFreeDepth(): void
    {
        $doc = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'x', 'marks' => [
                                ['type' => 'textStyle', 'attrs' => ['color' => 'red']],
                                ['type' => 'bold', 'attrs' => ['carve' => ['$id' => 1, '$depth' => 1]]],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        self::assertSame("[*x*]{.text-style color=red}\n", (new ProseMirrorToCarve(self::mapping()))->convert($doc));
    }

    public function testPartialLinkEditWithCopiedIdKeepsTheNewHref(): void
    {
        $loaded = (new ProseMirrorRenderer())->renderSource("[ab](https://a.example)\n");
        $first = $loaded['content'][0]['content'][0];
        $loaded['content'][0]['content'] = [
            ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
            [

                'type' => 'text',
                'text' => 'b',
                'marks' => [
                    [
                        'type' => 'link',
                        'attrs' => [...$first['marks'][0]['attrs'], 'href' => 'https://b.example'],
                    ],
                ],
            ],
        ];
        self::assertSame(
            "[a](https://a.example)[b](https://b.example)\n",
            (new ProseMirrorToCarve())->convert($loaded),
        );
    }

    public function testPartialHostEditWithCopiedIdKeepsTheNewColor(): void
    {
        $mapping = self::mapping();
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource("[ab]{.text-style color=red}\n");
        $first = $loaded['content'][0]['content'][0];
        $loaded['content'][0]['content'] = [
            ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
            [

                'type' => 'text',
                'text' => 'b',
                'marks' => [
                    [
                        'type' => 'textStyle',
                        'attrs' => [...$first['marks'][0]['attrs'], 'color' => 'blue'],
                    ],
                ],
            ],
        ];
        self::assertSame(
            "[a]{.text-style color=red}[b]{.text-style color=blue}\n",
            (new ProseMirrorToCarve($mapping))->convert($loaded),
        );
    }

    public function testIgnoredHostAttributeDoesNotSplitTheLoadedMark(): void
    {
        $mapping = [

            'marks' => [

                'textStyle' => MappingEntry::declared(
                    Placement::Inline,
                    'text-style',
                    ['color'],
                    ignoredAttributes: ['displayColor'],
                ),
            ],
        ];
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource("[ab]{.text-style color=red}\n");
        $first = $loaded['content'][0]['content'][0];
        $loaded['content'][0]['content'] = [
            ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
            [

                'type' => 'text',
                'text' => 'b',
                'marks' => [
                    [
                        'type' => 'textStyle',
                        'attrs' => [...$first['marks'][0]['attrs'], 'displayColor' => 'navy'],
                    ],
                ],
            ],
        ];
        self::assertSame("[ab]{.text-style color=red}\n", (new ProseMirrorToCarve($mapping))->convert($loaded));
    }

    public function testStockLinkViewAttributesDoNotSplitTheLoadedMark(): void
    {
        $loaded = (new ProseMirrorRenderer())->renderSource("[ab](https://a.example)\n");
        $first = $loaded['content'][0]['content'][0];
        $loaded['content'][0]['content'] = [
            ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
            [

                'type' => 'text',
                'text' => 'b',
                'marks' => [
                    [
                        'type' => 'link',
                        'attrs' => [...$first['marks'][0]['attrs'], 'target' => '_blank', 'rel' => 'noopener noreferrer nofollow'],
                    ],
                ],
            ],
        ];
        self::assertSame("[ab](https://a.example)\n", (new ProseMirrorToCarve())->convert($loaded));
    }

    public function testEquivalentOwnedValuesKeepOneHostSpan(): void
    {
        $mapping = [

            'marks' => [

                'textStyle' => MappingEntry::declared(
                    Placement::Inline,
                    'text-style',
                    ['color'],
                ),
            ],
        ];
        foreach ([['', null], [' color=1', 1]] as [$suffix, $value]) {
            $source = "[ab]{.text-style{$suffix}}\n";
            $loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
            $first = $loaded['content'][0]['content'][0];
            $second = $first['marks'][0];
            $second['attrs']['color'] = $value;
            $loaded['content'][0]['content'] = [
                ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
                ['type' => 'text', 'text' => 'b', 'marks' => [$second]],
            ];
            self::assertSame($source, (new ProseMirrorToCarve($mapping))->convert($loaded));
        }
    }

    public function testCarveIsReservedAsADeclaredMarkAttribute(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('reserved for source metadata');
        new ProseMirrorRenderer([

            'marks' => [

                'host' => MappingEntry::declared(
                    Placement::Inline,
                    'host',
                    ['carve'],
                ),
            ],
        ]);
    }

    public function testScalarCallbackCarveAttributeIsRejected(): void
    {
        $mapping = [

            'marks' => [

                'host' => MappingEntry::custom(
                    fromTree: static fn (Node $node): ?array => $node instanceof Span
                    ? ['type' => 'host', 'attrs' => ['carve' => 'foo']] : null,
                ),
            ],
        ];
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('reserved for source metadata');
        (new ProseMirrorRenderer($mapping))->renderSource("[x]{.host}\n");
    }

    public function testObjectCallbackCarveAttributeSurvivesAndOwnsPartialEdits(): void
    {
        $mapping = [

            'marks' => [

                'host' => MappingEntry::custom(
                    fromTree: static fn (Node $node): ?array => $node instanceof Span
                    && ($node->attrs?->classes ?? []) === ['host']
                    ? ['type' => 'host', 'attrs' => ['carve' => (object)['shade' => 'red']]] : null,
                    toTree: static fn (array $mark): Span => new Span([], attrs: new Attributes(
                        classes: ['host'],
                        keyValues: [['shade', $mark['attrs']['carve']->shade]],
                    )),
                ),
            ],
        ];
        $source = "[ab]{.host shade=red}\n";
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
        self::assertSame($source, (new ProseMirrorToCarve($mapping))->convert($loaded));
        $first = $loaded['content'][0]['content'][0];
        self::assertInstanceOf(stdClass::class, $first['marks'][0]['attrs']['carve']);
        $second = $first['marks'][0];
        $second['attrs']['carve'] = clone $second['attrs']['carve'];
        $second['attrs']['carve']->shade = 'blue';
        $loaded['content'][0]['content'] = [
            ['type' => 'text', 'text' => 'a', 'marks' => $first['marks']],
            ['type' => 'text', 'text' => 'b', 'marks' => [$second]],
        ];
        self::assertSame(
            "[a]{.host shade=red}[b]{.host shade=blue}\n",
            (new ProseMirrorToCarve($mapping))->convert($loaded),
        );
    }

    public function testCallbackWholeAttrsObjectRetainsItsRepresentation(): void
    {
        $mapping = [

            'marks' => [

                'host' => MappingEntry::custom(
                    fromTree: static fn (Node $node): ?array => $node instanceof Span
                    && ($node->attrs?->classes ?? []) === ['host']
                    ? ['type' => 'host', 'attrs' => (object)['shade' => 'red', 'carve' => (object)['origin' => 'editor']]] : null,
                    toTree: static fn (array $mark): Span => new Span([], attrs: new Attributes(
                        classes: ['host'],
                        keyValues: [['shade', $mark['attrs']->shade]],
                    )),
                ),
            ],
        ];
        $source = "[x]{.host shade=red}\n";
        $loaded = (new ProseMirrorRenderer($mapping))->renderSource($source);
        $attrs = $loaded['content'][0]['content'][0]['marks'][0]['attrs'];
        self::assertInstanceOf(stdClass::class, $attrs);
        self::assertSame('red', $attrs->shade);
        self::assertInstanceOf(stdClass::class, $attrs->carve);
        self::assertSame('editor', $attrs->carve->origin);
        self::assertSame($source, (new ProseMirrorToCarve($mapping))->convert($loaded));
    }
}
