<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Ast;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\AdmonitionKind;
use MarkupCarve\Carve\Ast\Enum\RunningPlacement;
use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Citation;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Ruby;
use MarkupCarve\Carve\Ast\Generated\RubyPair;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\CitationLocator;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\Ast\Value\MetadataBibliography;
use MarkupCarve\Carve\Ast\Value\MetadataRoot;
use MarkupCarve\Carve\Ast\Value\MetadataRootFields;
use MarkupCarve\Carve\Ast\Value\MetadataRootFootersItem;
use MarkupCarve\Carve\Ast\Value\MetadataRootHeadersItem;
use MarkupCarve\Carve\Ast\Value\MetadataValueBlocks;
use MarkupCarve\Carve\Ast\Value\MetadataValueInlines;
use MarkupCarve\Carve\Ast\Value\MetadataValueList;
use MarkupCarve\Carve\Ast\Value\MetadataValueMap;
use MarkupCarve\Carve\Ast\Value\MetadataValueMapValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChildListRewriterTest extends TestCase
{
    /**
     * Per slot shape: the slot, two nodes for it, a root holding them in that slot, and a reader for the slot's list.
     *
     * @return array<string, array{\MarkupCarve\Carve\Ast\ChildSlot, \Closure, \Closure, \Closure}>
     */
    public static function slotShapes(): array
    {
        return [...self::nodeShapes(), ...self::citationShapes(), ...self::metadataShapes(), ...self::rootMetadataShapes()];
    }

    public function testTheShapesCoverEverySlot(): void
    {
        $covered = array_map(static fn (array $shape): string => $shape[0]->value, self::slotShapes());

        self::assertSame(array_keys($covered), array_values($covered));
        self::assertEqualsCanonicalizing(
            array_map(static fn (ChildSlot $slot): string => $slot->value, ChildSlot::cases()),
            array_keys($covered),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     * @param \Closure(): array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node} $pair
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node): \MarkupCarve\Carve\Ast\Node $build
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): array<\MarkupCarve\Carve\Ast\Node> $read
     */
    #[DataProvider('slotShapes')]
    public function testTheEditReachesTheSlotAndCopiesOnlyThePath(ChildSlot $slot, Closure $pair, Closure $build, Closure $read): void
    {
        [$first, $second] = $pair();
        $original = $build($first, $second);
        $target = $slot === ChildSlot::Caption ? ChildSlot::Children : $slot;
        $seen = [];
        $rewriter = new ChildListRewriter(static function (array $nodes, ChildSlot $at) use ($target, $first, &$seen): array {
            $seen[] = $at;

            return $at === $target && in_array($first, $nodes, true) ? array_reverse($nodes) : $nodes;
        });

        $rewritten = $rewriter->rewrite($original);

        self::assertNotSame($original, $rewritten);
        self::assertSame($original::class, $rewritten::class);
        self::assertSame([$second, $first], array_values($read($rewritten) ?? []));
        self::assertSame([$first, $second], array_values($read($original) ?? []));
        self::assertNotContains(ChildSlot::Caption, $seen);
        self::assertContains($target, $seen);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     * @param \Closure(): array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node} $pair
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node): \MarkupCarve\Carve\Ast\Node $build
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): array<\MarkupCarve\Carve\Ast\Node> $read
     */
    #[DataProvider('slotShapes')]
    public function testAnUnchangedTreeKeepsItsIdentity(ChildSlot $slot, Closure $pair, Closure $build, Closure $read): void
    {
        $original = $build(...$pair());
        $rewriter = new ChildListRewriter(static fn (array $nodes): array => $nodes);

        self::assertSame($original, $rewriter->rewrite($original), $slot->value);
        self::assertCount(2, $read($original) ?? []);
    }

    public function testUnchangedSiblingsKeepTheirIdentity(): void
    {
        $kept = new Paragraph([new Text('kept')]);
        $changed = new Paragraph([new Text('old')]);
        $document = new Document([$kept, $changed], '3.0');
        $rewriter = new ChildListRewriter(static fn (array $nodes): array => array_map(
            static fn (Node $node): Node => $node instanceof Text && $node->value === 'old' ? new Text('new') : $node,
            $nodes,
        ));

        $rewritten = $rewriter->document($document);

        self::assertSame($kept, $rewritten->children[0]);
        self::assertNotSame($changed, $rewritten->children[1]);
        self::assertSame('new', self::cast(self::cast($rewritten->children[1], Paragraph::class)->children[0], Text::class)->value);
    }

    public function testEachListIsEditedBeforeTheNodesInItInSlotOrder(): void
    {
        $admonition = new Admonition(
            [new Paragraph([new Text('body')])],
            AdmonitionKind::Note,
            [new Text('title')],
            metadata: new Metadata([new Text('meta')]),
        );
        $seen = [];
        $rewriter = new ChildListRewriter(static function (array $nodes, ChildSlot $slot) use (&$seen): array {
            $seen[] = $slot->value . ':' . implode(',', array_map(static fn (Node $node): string => $node->type()->value, $nodes));

            return $nodes;
        });

        $rewriter->rewrite(new Document([$admonition], '3.0'));

        self::assertSame([
            'children:admonition',
            'children:paragraph',
            'children:text',
            'title:text',
            'metadata.title:text',
        ], $seen);
    }

    public function testEditedNodesAreRewrittenToo(): void
    {
        $rewriter = new ChildListRewriter(static fn (array $nodes): array => array_map(
            static fn (Node $node): Node => $node instanceof Text ? new Text(strtoupper($node->value)) : $node,
            [...$nodes, ...array_filter($nodes, static fn (Node $node): bool => $node instanceof Paragraph)],
        ));

        $rewritten = $rewriter->document(new Document([new Paragraph([new Text('a')])], '3.0'));

        self::assertCount(2, $rewritten->children);
        foreach ($rewritten->children as $paragraph) {
            self::assertSame('A', self::cast(self::cast($paragraph, Paragraph::class)->children[0], Text::class)->value);
        }
    }

    public function testASkippedSlotIsNeitherEditedNorEntered(): void
    {
        $extension = new BlockExtension(
            [new Paragraph([new Text('children')])],
            'carve.glossary',
            [new Paragraph([new Text('fallback')])],
            '1',
        );
        $seen = [];
        $rewriter = new ChildListRewriter(static function (array $nodes, ChildSlot $slot) use (&$seen): array {
            $seen[] = $slot;

            return array_map(static fn (Node $node): Node => $node instanceof Text ? new Text('edited') : $node, $nodes);
        }, [ChildSlot::Fallback]);

        $rewritten = self::cast($rewriter->rewrite($extension), BlockExtension::class);

        self::assertNotContains(ChildSlot::Fallback, $seen);
        self::assertSame($extension->fallback, $rewritten->fallback);
        self::assertSame('edited', self::cast(self::cast($rewritten->children[0], Paragraph::class)->children[0], Text::class)->value);
    }

    public function testExtensionSlotsAreVisitedInDeclaredOrder(): void
    {
        $extension = new BlockExtension([], 'x.panel', [], '1', slots: new NodeSlots([
            'second' => [new Paragraph([new Text('second')])],
            'extra' => [new Paragraph([new Text('extra')])],
            'first' => [new Paragraph([new Text('first')])],
        ]));
        $declared = new DocumentExtensionsItem('x.panel', false, '1', ['first', 'second']);
        $document = new Document([$extension], '3.0', extensions: [$declared]);
        $seen = [];
        $rewriter = new ChildListRewriter(static function (array $nodes, ChildSlot $slot) use (&$seen): array {
            if ($slot === ChildSlot::Slots) {
                $seen[] = self::cast(self::cast($nodes[0], Paragraph::class)->children[0], Text::class)->value;
            }

            return $nodes;
        });

        $rewriter->document($document);
        $rewriter->rewrite($extension);

        self::assertSame(['first', 'second', 'extra', 'second', 'extra', 'first'], $seen);
    }

    public function testMetadataValuesAreVisitedInKeyOrderAndKeepTheirStoredOrder(): void
    {
        $map = new MetadataValueMap('map', new MetadataValueMapValue([
            'b' => new MetadataValueInlines('inlines', [new Text('b')]),
            'a' => new MetadataValueBlocks('blocks', [new Paragraph([new Text('a')])]),
        ]));
        $fields = new MetadataRootFields(['z' => new MetadataValueList('list', [$map])]);
        $seen = [];
        $rewriter = new ChildListRewriter(static function (array $nodes, ChildSlot $slot) use (&$seen): array {
            if ($nodes !== []) {
                $seen[] = $slot->value . ':' . $nodes[0]->type()->value;
            }

            return array_map(static fn (Node $node): Node => $node instanceof Text ? new Text(strtoupper($node->value)) : $node, $nodes);
        });

        $rewritten = $rewriter->document(new Document([], '3.0', metadata: new MetadataRoot(fields: $fields)));

        self::assertSame(['metadata.fields.*:paragraph', 'children:text', 'metadata.fields.*:text'], $seen);
        $list = self::cast($rewritten->metadata?->fields?->items['z'], MetadataValueList::class);
        $items = self::cast($list->value[0], MetadataValueMap::class)->value->items;
        self::assertSame(['b', 'a'], array_keys($items));
        self::assertSame('B', self::cast(self::cast($items['b'], MetadataValueInlines::class)->value[0], Text::class)->value);
        self::assertSame($fields, (new ChildListRewriter(static fn (array $nodes): array => $nodes))->document(
            new Document([], '3.0', metadata: new MetadataRoot(fields: $fields)),
        )->metadata?->fields);
    }

    public function testANodeTheSlotDoesNotAllowIsRefused(): void
    {
        $inline = static fn (array $nodes): bool => $nodes[0] instanceof Text && $nodes[0]->value === 'inline';
        $edit = static fn (array $nodes, ChildSlot $slot): array => $slot === ChildSlot::Children && $inline($nodes)
            ? [new Paragraph([new Text('block')])]
            : $nodes;
        $rewriter = new ChildListRewriter($edit);

        $this->expectException(InvalidArgumentException::class);
        $rewriter->rewrite(new Paragraph([new Text('inline')]));
    }

    public function testEveryTextOfAParsedDocumentIsReached(): void
    {
        $source = "# Title {#top}\n\n> Quote with _emphasis_ and [a link](https://example.com).\n\n"
            . "- one\n- two [^n]\n\n[^n]: Note text.\n\n| a | b |\n|---|---|\n| c | d |\n\n::: note\nAdmonition body.\n:::\n";
        $document = Carve::parse($source);
        $rewriter = new ChildListRewriter(static fn (array $nodes): array => array_map(
            static fn (Node $node): Node => $node instanceof Text ? $node->withValue(strtoupper($node->value)) : $node,
            $nodes,
        ));

        $rewritten = $rewriter->document($document);
        $texts = static fn (Document $tree): array => array_map(
            static fn (Node $node): string => self::cast($node, Text::class)->value,
            iterator_to_array((new NodeWalker($tree))->filter(Text::class), false),
        );

        self::assertNotSame([], $texts($document));
        self::assertSame(array_map(strtoupper(...), $texts($document)), $texts($rewritten));
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\ChildSlot, \Closure, \Closure, \Closure}>
     */
    private static function nodeShapes(): array
    {
        $inline = self::inlinePair(...);
        $block = self::blockPair(...);

        return [
            'children' => [
                ChildSlot::Children, $inline, static fn (Node $a, Node $b): Node => new Paragraph([$a, $b]),
                static fn (Node $n): array => self::cast($n, Paragraph::class)->children,
            ],
            'title' => [
                ChildSlot::Title, $inline, static fn (Node $a, Node $b): Node => new Admonition([], AdmonitionKind::Note, [$a, $b]),
                static fn (Node $n): array => self::cast($n, Admonition::class)->title,
            ],
            'slots.*' => [
                ChildSlot::Slots, $block,
                static fn (Node $a, Node $b): Node => new BlockExtension(
                    [],
                    'carve.glossary',
                    [],
                    '1',
                    slots: new NodeSlots(['body' => [$a, $b]]),
                ),
                static fn (Node $n): array => self::cast(self::cast($n, BlockExtension::class)->slots, NodeSlots::class)->items['body'],
            ],
            'fallback' => [
                ChildSlot::Fallback, $block,
                static fn (Node $a, Node $b): Node => new BlockExtension([], 'carve.glossary', [$a, $b], '1'),
                static fn (Node $n): array => self::cast($n, BlockExtension::class)->fallback,
            ],
            'caption' => [
                ChildSlot::Caption, $block,
                static fn (Node $a, Node $b): Node => new BlockQuote([new Paragraph([new Text('host')])], new Caption([$a, $b])),
                static fn (Node $n): array => self::cast(self::cast($n, BlockQuote::class)->caption, Caption::class)->children,
            ],
            'short' => [
                ChildSlot::Short, $inline, static fn (Node $a, Node $b): Node => new Caption([], [$a, $b]),
                static fn (Node $n): array => self::cast($n, Caption::class)->short,
            ],
            'longDescription' => [
                ChildSlot::LongDescription, $block,
                static fn (Node $a, Node $b): Node => new Image('a.png', longDescription: [$a, $b]),
                static fn (Node $n): array => self::cast($n, Image::class)->longDescription,
            ],
            'pairs' => [
                ChildSlot::Pairs,
                static fn (): array => [new RubyPair([new Text('x')], [new Text('1')]), new RubyPair([new Text('y')], [new Text('2')])],
                static fn (Node $a, Node $b): Node => new Ruby([self::cast($a, RubyPair::class), self::cast($b, RubyPair::class)]),
                static fn (Node $n): array => self::cast($n, Ruby::class)->pairs,
            ],
            'base' => [
                ChildSlot::Base, $inline, static fn (Node $a, Node $b): Node => new RubyPair([$a, $b], [new Text('1')]),
                static fn (Node $n): array => self::cast($n, RubyPair::class)->base,
            ],
            'annotation' => [
                ChildSlot::Annotation, $inline, static fn (Node $a, Node $b): Node => new RubyPair([new Text('1')], [$a, $b]),
                static fn (Node $n): array => self::cast($n, RubyPair::class)->annotation,
            ],
            'columns' => [
                ChildSlot::Columns, static fn (): array => [new TableColumn(TableAlign::Left), new TableColumn(TableAlign::Right)],
                static fn (Node $a, Node $b): Node => new Table(
                    [],
                    [self::cast($a, TableColumn::class), self::cast($b, TableColumn::class)],
                ),
                static fn (Node $n): array => self::cast($n, Table::class)->columns,
            ],
        ];
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\ChildSlot, \Closure, \Closure, \Closure}>
     */
    private static function citationShapes(): array
    {
        $inline = self::inlinePair(...);

        return [
            'prefix' => [
                ChildSlot::Prefix, $inline, static fn (Node $a, Node $b): Node => new Citation('k', 'citation', [$a, $b]),
                static fn (Node $n): array => self::cast($n, Citation::class)->prefix,
            ],
            'locator.children' => [
                ChildSlot::LocatorChildren, $inline,
                static fn (Node $a, Node $b): Node => new Citation('k', 'citation', locator: new CitationLocator([$a, $b])),
                static fn (Node $n): array => self::cast(self::cast($n, Citation::class)->locator, CitationLocator::class)->children,
            ],
            'suffix' => [
                ChildSlot::Suffix, $inline, static fn (Node $a, Node $b): Node => new Citation('k', 'citation', suffix: [$a, $b]),
                static fn (Node $n): array => self::cast($n, Citation::class)->suffix,
            ],
        ];
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\ChildSlot, \Closure, \Closure, \Closure}>
     */
    private static function metadataShapes(): array
    {
        $inline = self::inlinePair(...);
        $host = static fn (Metadata $metadata): Text => new Text('host', metadata: $metadata);
        $read = static fn (Node $node): Metadata => self::cast(self::cast($node, Text::class)->metadata, Metadata::class);
        $bibliography = static fn (Node $node): MetadataBibliography => self::cast($read($node)->bibliography, MetadataBibliography::class);

        return [
            'metadata.title' => [
                ChildSlot::MetadataTitle, $inline, static fn (Node $a, Node $b): Node => $host(new Metadata([$a, $b])),
                static fn (Node $n): ?array => $read($n)->title,
            ],
            'metadata.subtitle' => [
                ChildSlot::MetadataSubtitle, $inline,
                static fn (Node $a, Node $b): Node => $host(new Metadata(subtitle: [$a, $b])),
                static fn (Node $n): ?array => $read($n)->subtitle,
            ],
            'metadata.bibliography.title' => [
                ChildSlot::MetadataBibliographyTitle, $inline,
                static fn (Node $a, Node $b): Node => $host(new Metadata(bibliography: new MetadataBibliography([$a, $b]))),
                static fn (Node $n): ?array => $bibliography($n)->title,
            ],
            'metadata.bibliography.containerTitle' => [
                ChildSlot::MetadataBibliographyContainerTitle, $inline,
                static fn (Node $a, Node $b): Node => $host(new Metadata(bibliography: new MetadataBibliography(containerTitle: [$a, $b]))),
                static fn (Node $n): ?array => $bibliography($n)->containerTitle,
            ],
        ];
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\ChildSlot, \Closure, \Closure, \Closure}>
     */
    private static function rootMetadataShapes(): array
    {
        $block = self::blockPair(...);
        $host = static fn (MetadataRoot $metadata): Document => new Document([], '3.0', metadata: $metadata);
        $read = static fn (Node $node): MetadataRoot => self::cast(self::cast($node, Document::class)->metadata, MetadataRoot::class);

        return [
            'metadata.headers.*.children' => [
                ChildSlot::MetadataHeadersChildren, $block,
                static fn (Node $a, Node $b): Node => $host(
                    new MetadataRoot(headers: [new MetadataRootHeadersItem(RunningPlacement::Default, [$a, $b])]),
                ),
                static fn (Node $n): array => $read($n)->headers[0]->children ?? [],
            ],
            'metadata.footers.*.children' => [
                ChildSlot::MetadataFootersChildren, $block,
                static fn (Node $a, Node $b): Node => $host(
                    new MetadataRoot(footers: [new MetadataRootFootersItem(RunningPlacement::Default, [$a, $b])]),
                ),
                static fn (Node $n): array => $read($n)->footers[0]->children ?? [],
            ],
            'metadata.abstract' => [
                ChildSlot::MetadataAbstract, $block,
                static fn (Node $a, Node $b): Node => $host(new MetadataRoot(abstract: [$a, $b])),
                static fn (Node $n): ?array => $read($n)->abstract,
            ],
            'metadata.fields.*' => [
                ChildSlot::MetadataFields, self::inlinePair(...),
                static fn (Node $a, Node $b): Node => $host(new MetadataRoot(
                    fields: new MetadataRootFields(['k' => new MetadataValueInlines('inlines', [$a, $b])]),
                )),
                static fn (Node $n): array => self::cast(
                    self::cast($read($n)->fields, MetadataRootFields::class)->items['k'],
                    MetadataValueInlines::class,
                )->value,
            ],
        ];
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}
     */
    private static function inlinePair(): array
    {
        return [new Text('x'), new Text('y')];
    }

    /**
     * @return array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}
     */
    private static function blockPair(): array
    {
        return [new Paragraph([new Text('x')]), new Paragraph([new Text('y')])];
    }

    /**
     * @template T of object
     *
     * @param object|null $value
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function cast(?object $value, string $class): object
    {
        self::assertInstanceOf($class, $value);

        return $value;
    }
}
