<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockNode;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;

/**
 * Small documents that hold one caption of a tree each: below a block of the type of its own, in a block that ends as the one
 * around it does, and beside the definitions that the caption refers to.
 *
 * @internal
 */
final class CaptionCopy
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\BlockNode>|null The definitions of the tree by namespace and key.
     */
    private ?array $definitions = null;

    /**
     * The path of the block with the caption in the last document.
     */
    private string $path = '';

    public function __construct(private readonly NodeRead $read, private readonly Document $tree)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function of(CaptionPlace $place, Caption $caption): Document
    {
        $nodes = (new NodeWalker($caption))->all();
        $children = $this->definitionsFor($nodes);
        $this->path = '/children/' . count($children);
        $block = $this->host($place->host, $caption);
        if ($place->holder !== null) {
            $this->path .= $place->holder instanceof ListItem ? '/children/0/children/0' : '/children/0';
            $block = $this->held($place->holder, $block);
        }
        if ($place->hardBreaks !== null) {
            $this->path .= '/children/0';
            $block = new Div([$block], attrs: new Attributes(classes: $place->hardBreaks->classes));
        }

        return new Document([...$children, $block], $this->tree->astVersion, extensions: $this->extensionsOf($nodes));
    }

    /**
     * A block of the type of `$host` with little content.
     */
    private function host(Node $host, Caption $caption): BlockNode
    {
        return match (true) {
            $host instanceof BlockQuote => new BlockQuote([$this->paragraph()], $caption),
            $host instanceof CodeBlock => new CodeBlock("a\n", $caption),
            $host instanceof FigureGroup => new FigureGroup([$this->image()], $caption),
            $host instanceof Paragraph => $this->image($caption),
            default => new Table(
                [new TableBody([new TableRow([new TableCell([new CellParagraph([new Text('a')])], false)])])],
                [new TableColumn()],
                $caption,
            ),
        };
    }

    /**
     * `$block` in a block that ends as `$holder` does: with a line of its own only where that is no item and no quote.
     */
    private function held(Node $holder, BlockNode $block): BlockNode
    {
        return match (true) {
            $holder instanceof BlockQuote => new BlockQuote([$block]),
            $holder instanceof ListItem
                => new ListNode([new ListItem([$block])], new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Tight),
            default => new Div([$block]),
        };
    }

    private function image(?Caption $caption = null): Paragraph
    {
        return new Paragraph([new Image('a', 'a')], $caption, role: ParagraphRole::Image);
    }

    private function paragraph(): Paragraph
    {
        return new Paragraph([new Text('a')]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Ast\BlockNode> The definitions that `$nodes` refer to.
     */
    private function definitionsFor(array $nodes): array
    {
        $found = [];
        foreach ($nodes as $node) {
            $key = $this->key($node);
            if ($key !== null && isset($this->definitions()[$key])) {
                $found[$key] = $this->definitions()[$key];
            }
        }

        return array_values($found);
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\BlockNode>
     */
    private function definitions(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }
        $this->definitions = [];
        foreach ((new NodeWalker($this->tree))->all() as $node) {
            if (
                $node instanceof LinkReferenceDefinition || $node instanceof Footnote || $node instanceof AbbreviationDef
                || $node instanceof CitationDefinition
            ) {
                // What the note says decides nothing in the caption.
                $this->definitions[(string)$this->key($node)] ??= $node instanceof Footnote
                    ? $node->withChildren([$this->paragraph()]) : $node;
            }
        }

        return $this->definitions;
    }

    private function key(Node $node): ?string
    {
        $key = $this->read->foldedKey($node);

        return $key === null ? null : $this->read->string($node, 'namespace') . "\0" . $key;
    }

    /**
     * The declarations of the extensions among `$nodes`.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem>|null
     */
    private function extensionsOf(array $nodes): ?array
    {
        $names = [];
        foreach ($this->tree->extensions === null ? [] : $nodes as $node) {
            $name = $this->read->name($node);
            if ($name !== null) {
                $names[$name] = true;
            }
        }
        $found = [];
        foreach ($names === [] ? [] : $this->tree->extensions ?? [] as $extension) {
            if (isset($names[$extension->name])) {
                $found[] = $extension;
            }
        }

        return $found === [] ? null : $found;
    }
}
