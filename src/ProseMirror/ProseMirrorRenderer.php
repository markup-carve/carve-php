<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\Section;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\UrlPolicy as TypedUrlPolicy;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Json\TreeError;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node as EngineNode;
use MarkupCarve\Carve\Options;

/**
 * ProseMirror JSON of a Carve 0.2 tree, in the schema of the carve-grammars Tiptap kit (`tiptap/tree.js`).
 *
 * `ProseMirrorToCarve::toTree()` of the result gives the same tree for any document: a node the editor content
 * model cannot hold becomes an atom that carries it whole. A link or image destination the URL policy denies is
 * null in the attribute the editor renders and kept in `carve`, so the editor never resolves it (carve#6009).
 */
final class ProseMirrorRenderer
{
    private int $id = 0;

    private Options $options;

    private TreeJson $json;

    /**
     * @var array<string>
     */
    private array $blanked = [];

    /**
     * @var array{
     *     nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     *     marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     * }
     */
    private array $mapping;

    /**
     * @param array<string, mixed>|null $mapping The host's own ProseMirror nodes and marks (docs/prosemirror.md).
     * @param \MarkupCarve\Carve\Generated\Option\UrlPolicy|null $urlPolicy As for `Carve::render()`.
     */
    public function __construct(?array $mapping = null, ?TypedUrlPolicy $urlPolicy = null)
    {
        $this->options = Options::from($urlPolicy === null ? [] : ['urlPolicy' => $urlPolicy->toArray()]);
        $this->mapping = Kit::mapping($mapping);
        $this->json = new TreeJson();
    }

    /**
     * The denied destinations the last `render()` kept out of the editor's link and image attributes.
     *
     * @return array<string>
     */
    public function blanked(): array
    {
        return $this->blanked;
    }

    /**
     * The ProseMirror `doc` of `$tree`.
     *
     * @return array<string, mixed>
     */
    public function render(Document $tree): array
    {
        $tree = $this->resolved($tree);
        $this->id = 0;
        $this->blanked = [];
        $content = $this->blocks($tree->children);
        if ($tree->children !== []) {
            foreach ($content as $index => $node) {
                // A host node keeps its place only when its schema has the `carve` attribute.
                $host = $this->mapping['nodes'][Kit::str($node['type'] ?? null)] ?? null;
                if ($host !== null && !$host->carve) {
                    continue;
                }
                $carve = Kit::carveOf($node);
                $carve['$index'] = $index;
                $attrs = Kit::map($node['attrs'] ?? null);
                $attrs['carve'] = $carve;
                $node['attrs'] = $attrs;
                $content[$index] = $node;
            }
        }

        return [
            'type' => 'doc',
            'attrs' => ['carve' => Kit::carveAttr($this->json->fields($tree))],
            'content' => $content,
        ];
    }

    /**
     * `render()` as JSON, for the editor's `setContent()`.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param int $flags
     */
    public function renderJson(Document $tree, int $flags = 0): string
    {
        return Kit::encode($this->render($tree), $flags);
    }

    /**
     * The ProseMirror `doc` of Carve source.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options Passed to `Carve::parse()`.
     *
     * @return array<string, mixed>
     */
    public function renderSource(string $source, ?TypedOptions $options = null): array
    {
        return $this->render(Carve::parse($source, $options));
    }

    /**
     * The tree resolved as `Carve::render()` resolves its input with the default options (C2-T-005). A typed parse
     * with the default heading ids and no includes is that already.
     */
    private function resolved(Document $tree): Document
    {
        $origin = TypedSources::origin($tree);
        if ($origin !== null && $origin->headingIds === HeadingIds::KeepCase->value && !$origin->includes) {
            return $tree;
        }
        // Until the readonly resolver takes any tree (stage C1a), other trees are resolved on their engine form.
        $resolve = Closure::bind(
            static fn (EngineNode $t, Options $o): array => Engine::resolvedTree($t, $o, false),
            null,
            Engine::class,
        );
        [$doc] = $resolve(TypedSources::internal($tree), Options::from([]));

        return TypedTree::fromInternal($doc, $origin?->source);
    }

    private function denied(mixed $url): bool
    {
        if (!is_string($url) || UrlPolicy::passes($url, $this->options)) {
            return false;
        }
        $this->blanked[] = $url;

        return true;
    }

    /**
     * Blocks as ProseMirror nodes; an empty list becomes one empty paragraph, which the way back drops.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @return array<array<string, mixed>>
     */
    private function blocks(array $children): array
    {
        $out = array_map($this->block(...), $children);

        return $out !== [] ? $out : [['type' => 'paragraph']];
    }

    /**
     * @return array<string, mixed>
     */
    private function block(Node|BlockContent|InlineContent $node): array
    {
        $caption = $this->captionOf($node);
        if ($caption !== null) {
            return $this->captioned($node, $caption);
        }
        $mapped = $this->loadMapped($node, 'block');
        if ($mapped !== null) {
            return $mapped;
        }
        $textblock = $this->textblockOf($node);
        if ($textblock !== null) {
            return $this->textblock($textblock, $textblock->children);
        }
        $container = $this->container($node);
        if ($container !== null) {
            return $this->containerNode($container, $container->children);
        }

        return match (true) {
            $node instanceof Comment, $node instanceof RawBlock, $node instanceof Frontmatter => $this->codeLike($node),
            $node instanceof CodeBlock => $this->codeBlock($node),
            $node instanceof ThematicBreak => [
                'type' => 'horizontalRule',
                'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))],
            ],
            $node instanceof ListNode => $this->listNode($node),
            $node instanceof DefinitionList => $this->mixed($node, 'carveDefinitionList'),
            $node instanceof LineBlock => $this->mixed($node, 'carveLineBlock'),
            $node instanceof Table => $this->table($node),
            default => $this->blockAtom($node),
        };
    }

    private function textblockOf(
        Node|BlockContent|InlineContent $node,
    ): Paragraph|Heading|DefinitionTerm|Line|CitationDefinition|null {
        return $node instanceof Paragraph || $node instanceof Heading || $node instanceof DefinitionTerm
            || $node instanceof Line || $node instanceof CitationDefinition ? $node : null;
    }

    private function captionOf(Node|BlockContent|InlineContent $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote
            || $node instanceof Table || $node instanceof FigureGroup || $node instanceof IncludeNode ? $node->caption : null;
    }

    private function container(
        Node|BlockContent|InlineContent $node,
    ): BlockQuote|Div|Admonition|Directive|Section|FigureGroup|BlockExtension|Footnote|DefinitionDescription|Caption|null {
        return $node instanceof BlockQuote || $node instanceof Div || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof Section || $node instanceof FigureGroup || $node instanceof BlockExtension
            || $node instanceof Footnote || $node instanceof DefinitionDescription || $node instanceof Caption ? $node : null;
    }

    /**
     * The host node a tree node loads as, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $position `block` or `inline`
     * @param array<array<string, mixed>> $marks
     * @param bool $uncaptioned Whether the caption is loaded beside the node, so a callback sees the node without it.
     *
     * @return array<string, mixed>|null
     */
    private function loadMapped(
        Node|BlockContent|InlineContent $node,
        string $position,
        array $marks = [],
        bool $uncaptioned = false,
    ): ?array {
        $tree = null;
        foreach ($this->mapping['nodes'] as $name => $entry) {
            if ($entry->as === null) {
                $tree ??= $uncaptioned ? array_diff_key($this->json->node($node), ['caption' => true]) : $this->json->node($node);
                $pm = $this->fromTree($entry, $tree, $position);
            } else {
                $pm = $this->loadDeclared($name, $entry, $node, $position);
            }
            if ($pm !== null) {
                return $this->mappedMarks($pm, $entry, $position, $marks);
            }
        }

        return null;
    }

    /**
     * What a callback entry's `fromTree` loads the tree node as, or null.
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, mixed> $tree
     * @param string $position
     *
     * @return array<string, mixed>|null
     */
    private function fromTree(MappingEntry $entry, array $tree, string $position): ?array
    {
        $fromTree = $entry->fromTree;
        $pm = $fromTree !== null ? $fromTree($tree, [
            'position' => $position,
            'blocks' => fn (mixed $children): array => $this->blocks($this->decoded($children)),
            'inlines' => fn (mixed $children): array => $this->inlines($this->decoded($children)),
        ]) : null;

        return is_array($pm) ? Kit::map($pm) : null;
    }

    /**
     * The host node of a declared entry, when the node is exactly a `div` (block) or `span` (inline) it saves.
     *
     * @param string $name
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $position
     *
     * @return array<string, mixed>|null
     */
    private function loadDeclared(string $name, MappingEntry $entry, Node|BlockContent|InlineContent $node, string $position): ?array
    {
        $declared = $position === 'block' ? ($node instanceof Div ? $node : null) : ($node instanceof Span ? $node : null);
        if ($declared === null || $entry->as !== ($position === 'block' ? 'div' : 'span')) {
            return null;
        }
        $fields = $this->json->fields($declared);
        if (!Kit::declared($entry, $fields, $declared->children !== [], !$entry->content)) {
            return null;
        }
        $pm = ['type' => $name];
        $attrs = Kit::declaredAttrs($fields);
        if ($attrs !== []) {
            $pm['attrs'] = $attrs;
        }
        if ($declared->children !== []) {
            $pm['content'] = $declared instanceof Div ? $this->blocks($declared->children) : $this->inlines($declared->children);
        }

        return $pm;
    }

    /**
     * The readonly nodes of tree children a mapping callback hands back; anything else is no node.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function decoded(mixed $children): array
    {
        $out = [];
        foreach (Kit::nodes($children) as $child) {
            try {
                $out[] = TypedTree::fromEncoded($child);
            } catch (TreeError) {
                continue;
            }
        }

        return $out;
    }

    /**
     * A host atom owns its marks. Content-bearing host nodes keep the surrounding marks.
     *
     * @param array<string, mixed> $pm
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param string $position
     * @param array<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function mappedMarks(array $pm, MappingEntry $entry, string $position, array $marks): array
    {
        if ($position === 'inline' && !array_key_exists('marks', $pm) && ($entry->marks || $entry->content || isset($pm['content']))) {
            return $this->withMarks($pm, $marks);
        }

        return $pm;
    }

    /**
     * The host mark an inline container loads as, or null.
     *
     * @return array<string, mixed>|null
     */
    private function loadMappedMark(Node|BlockContent|InlineContent $node): ?array
    {
        $tree = null;
        foreach ($this->mapping['marks'] as $name => $entry) {
            if ($entry->as === null) {
                $fromTree = $entry->fromTree;
                $tree ??= $this->json->node($node);
                $mark = $fromTree !== null ? $fromTree($tree) : null;
                if (is_array($mark)) {
                    return Kit::map($mark);
                }

                continue;
            }
            if (!$node instanceof Span || $entry->as !== 'span') {
                continue;
            }
            $fields = $this->json->fields($node);
            if (!Kit::declared($entry, $fields, $node->children !== [], false)) {
                continue;
            }
            $mark = ['type' => $name];
            $attrs = Kit::declaredAttrs($fields);
            if ($attrs !== []) {
                $mark['attrs'] = $attrs;
            }

            return $mark;
        }

        return null;
    }

    /**
     * A block with its caption: the tree keeps the caption as a field of the block.
     *
     * @return array<string, mixed>
     */
    private function captioned(Node|BlockContent|InlineContent $node, Caption $caption): array
    {
        $captionNode = $this->containerNode($caption, $caption->children);
        if ($caption->children === []) {
            $carve = Kit::carveOf($captionNode);
            $carve['$empty'] = true;
            $captionNode['attrs'] = ['carve' => $carve] + Kit::map($captionNode['attrs']);
        }
        $block = $this->loadMapped($node, 'block', [], true) ?? $this->uncaptioned($node);

        return ['type' => 'carveCaptioned', 'content' => [$block, $captionNode]];
    }

    /**
     * A captioned block without its caption.
     *
     * @return array<string, mixed>
     */
    private function uncaptioned(Node|BlockContent|InlineContent $node): array
    {
        return match (true) {
            $node instanceof Paragraph => $this->textblock($node, $node->children),
            $node instanceof BlockQuote, $node instanceof FigureGroup => $this->containerNode($node, $node->children, ['caption']),
            $node instanceof CodeBlock => $this->codeBlock($node),
            $node instanceof Table => $this->table($node),
            default => $this->blockAtom($node, ['caption']),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<string> $omit
     *
     * @return array<string, mixed>
     */
    private function blockAtom(Node|BlockContent|InlineContent $node, array $omit = []): array
    {
        return ['type' => 'carveBlock', 'attrs' => ['carve' => array_diff_key($this->json->clean($node), array_flip($omit))]];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function inlineAtom(Node|BlockContent|InlineContent $node, array $marks): array
    {
        return $this->withMarks(['type' => 'carveInline', 'attrs' => ['carve' => $this->json->clean($node)]], $marks);
    }

    /**
     * @param array<string, mixed> $pm
     * @param array<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function withMarks(array $pm, array $marks): array
    {
        if ($marks !== []) {
            $pm['marks'] = $marks;
        }

        return $pm;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function textblock(Node|BlockContent|InlineContent $node, array $children, array $extra = []): array
    {
        $spec = Kit::TEXTBLOCKS[$node instanceof CellParagraph ? 'paragraph' : $node->type()->value] ?? null;
        if ($spec === null) {
            return $this->blockAtom($node);
        }
        [$name, $owned] = $spec;
        $all = $this->json->fields($node, ['caption']);
        $carve = array_diff_key($all, array_flip($owned)) + $extra;
        // A loaded empty paragraph is content; only one the editor made is a placeholder.
        if ($children === [] && $carve === []) {
            $carve['$empty'] = true;
        }
        $attrs = ['carve' => Kit::carveAttr($carve)];
        foreach ($owned as $key) {
            if (array_key_exists($key, $all)) {
                $attrs[$key] = $all[$key];
            }
        }
        $content = $this->inlines($children);
        $pm = ['type' => $name, 'attrs' => $attrs];
        if ($content !== []) {
            $pm['content'] = $content;
        }

        return $pm;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array<string> $omit
     *
     * @return array<string, mixed>
     */
    private function containerNode(Node|BlockContent|InlineContent $node, array $children, array $omit = []): array
    {
        $spec = Kit::CONTAINERS[$node->type()->value] ?? null;
        if ($spec === null) {
            return $this->blockAtom($node, $omit);
        }
        [$name, $owned] = $spec;
        $title = $node instanceof Div || $node instanceof Admonition || $node instanceof Directive ? $node->title ?? [] : [];
        $all = $this->json->fields($node, $omit);
        $carve = array_diff_key($all, array_flip([...$owned, ...($title !== [] ? ['title'] : [])]));
        $attrs = ['carve' => Kit::carveAttr($carve)];
        foreach ($owned as $key) {
            if (array_key_exists($key, $all)) {
                $attrs[$key] = $all[$key];
            }
        }
        $content = $this->blocks($children);
        if ($title !== []) {
            $inlines = $this->inlines($title);
            array_unshift($content, $inlines !== [] ? ['type' => 'carveTitle', 'content' => $inlines] : ['type' => 'carveTitle']);
        }

        return ['type' => $name, 'attrs' => $attrs, 'content' => $content];
    }

    /**
     * @return array<string, mixed>
     */
    private function codeLike(Comment|RawBlock|Frontmatter $node): array
    {
        $name = Kit::CODE_BLOCKS[$node->type()->value] ?? null;
        if ($name === null) {
            return $this->blockAtom($node);
        }
        $pm = ['type' => $name, 'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node, ['value']))]];
        if ($node->value !== '') {
            $pm['content'] = [['type' => 'text', 'text' => $node->value]];
        }

        return $pm;
    }

    /**
     * @return array<string, mixed>
     */
    private function codeBlock(CodeBlock $node): array
    {
        $value = $node->value;
        $newline = str_ends_with($value, "\n");
        $text = $newline && !str_ends_with($value, "\n\n") ? substr($value, 0, -1) : $value;
        $carve = $this->json->fields($node, ['value', 'syntax', 'caption']);
        if (!$newline) {
            $carve['$newline'] = false;
        }
        $pm = ['type' => 'codeBlock', 'attrs' => ['language' => $node->syntax, 'carve' => Kit::carveAttr($carve)]];
        if ($text !== '') {
            $pm['content'] = [['type' => 'text', 'text' => $text]];
        }

        return $pm;
    }

    /**
     * @return array<string, mixed>
     */
    private function listNode(ListNode $node): array
    {
        $items = array_values(array_filter(
            $node->children,
            static fn (Node|BlockContent|InlineContent $item): bool => $item instanceof ListItem,
        ));
        if ($items === [] || count($items) !== count($node->children)) {
            return $this->blockAtom($node);
        }
        $tasks = array_filter($items, static fn (ListItem $item): bool => $item->task === null) === [];
        $ordered = $node->marker instanceof ListNodeMarkerOrdered ? $node->marker : null;
        $type = $tasks ? 'taskList' : ($ordered !== null && $ordered->kind === 'ordered' ? 'orderedList' : 'bulletList');
        $attrs = ['carve' => Kit::carveAttr($this->json->fields($node))];
        if ($type === 'orderedList') {
            $attrs['start'] = $ordered->start ?? 1;
        }
        $content = [];
        foreach ($items as $item) {
            $content[] = $this->listItem($item, $tasks);
        }

        return ['type' => $type, 'attrs' => $attrs, 'content' => $content];
    }

    /**
     * @return array<string, mixed>
     */
    private function listItem(ListItem $item, bool $tasks): array
    {
        $itemFields = $this->json->fields($item);
        if ($item->children === []) {
            $itemFields['$empty'] = true;
        }
        $itemAttrs = ['carve' => Kit::carveAttr($itemFields)];
        if ($tasks) {
            $itemAttrs['checked'] = in_array($item->task?->mark, ['x', 'X'], true);
        }
        // Tiptap items start with a paragraph; an empty one, which the way back drops, leads any other block.
        $blocks = $this->blocks($item->children);
        if ($blocks[0]['type'] !== 'paragraph') {
            array_unshift($blocks, ['type' => 'paragraph']);
        }

        return ['type' => $tasks ? 'taskItem' : 'listItem', 'attrs' => $itemAttrs, 'content' => $blocks];
    }

    /**
     * Definition lists and line blocks: their children are their own node types and comments.
     *
     * @return array<string, mixed>
     */
    private function mixed(DefinitionList|LineBlock $node, string $name): array
    {
        if ($node->children === []) {
            return $this->blockAtom($node);
        }

        return [
            'type' => $name,
            'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))],
            'content' => array_map($this->block(...), $node->children),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function table(Table $node): array
    {
        $sections = [];
        $rows = [];
        foreach ($node->children as $index => $section) {
            $sections[] = $section instanceof TableHead || $section instanceof TableBody || $section instanceof TableFoot
                ? $this->tableSection($section, $section->children, $index, $rows)
                : ['$node' => $this->json->clean($section)];
        }
        if ($rows === [] || in_array([], array_column($rows, 'content'), true)) {
            return $this->blockAtom($node, ['caption']);
        }
        // ProseMirror tables are rectangular: short rows get marked padding cells, which the way back drops while empty.
        $widths = Kit::gridWidths(array_map(
            static fn (array $row): array => array_map(static function (array $cell): array {
                $attrs = Kit::map($cell['attrs'] ?? null);

                return [Kit::spanCount($attrs['colspan'] ?? null), Kit::spanCount($attrs['rowspan'] ?? null)];
            }, Kit::nodes($row['content'])),
            $rows,
        ));
        $width = $widths === [] ? 0 : max($widths);
        $pad = ['type' => 'tableCell', 'attrs' => ['carve' => ['$pad' => true]], 'content' => [['type' => 'paragraph']]];
        foreach ($rows as $i => $row) {
            $content = Kit::nodes($row['content']);
            for ($column = $widths[$i]; $column < $width; $column++) {
                $content[] = $pad;
            }
            $rows[$i]['content'] = $content;
        }
        $carve = $this->json->fields($node, ['caption']);
        $carve['$sections'] = $sections;
        if ($this->bareSpans($node)) {
            $carve['$bareSpans'] = true;
        }

        return ['type' => 'table', 'attrs' => ['carve' => $carve], 'content' => $rows];
    }

    /**
     * Whether the table has counts and no mark cells: an imported span (C2-A-093), which saves back without marks.
     */
    private function bareSpans(Table $node): bool
    {
        $counted = false;
        foreach ($this->rowsOf($node) as $row) {
            foreach ($row->children as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                if ($cell->span !== null) {
                    return false;
                }
                $counted = $counted || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1;
            }
        }

        return $counted;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Generated\TableRow>
     */
    private function rowsOf(Table $node): array
    {
        $rows = [];
        foreach ($node->children as $section) {
            if ($section instanceof TableHead || $section instanceof TableBody || $section instanceof TableFoot) {
                foreach ($section->children as $row) {
                    if ($row instanceof TableRow) {
                        $rows[] = $row;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * The `$sections` entry of a table section; its rows are appended to `$rows`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $section
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $sectionRows
     * @param int $index
     * @param array<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function tableSection(Node|BlockContent|InlineContent $section, array $sectionRows, int $index, array &$rows): array
    {
        $entry = ['type' => $section->type()->value] + $this->json->fields($section);
        $before = [];
        $hasRow = false;
        foreach ($sectionRows as $row) {
            if (!$row instanceof TableRow) {
                $before[] = $this->json->clean($row);

                continue;
            }
            $hasRow = true;
            $carve = $this->json->fields($row);
            $carve['$section'] = $index;
            if ($before !== []) {
                $carve['$before'] = $before;
            }
            $before = [];
            // ProseMirror has no cell where a span mark stands: the covering cell's counts span it.
            $cells = array_values(array_filter(
                $row->children,
                static fn (Node|BlockContent|InlineContent $cell): bool => $cell instanceof TableCell && $cell->span === null,
            ));
            $content = array_map($this->cell(...), $cells);
            $th = array_filter($content, static fn (array $c): bool => $c['type'] !== 'tableHeader') === [];
            if (!$section instanceof TableHead && $content !== [] && $th) {
                $carve['$th'] = true;
            }
            $rows[] = [
                'type' => 'tableRow',
                'attrs' => ['carve' => $carve],
                'content' => $content,
            ];
        }
        if ($before !== []) {
            $entry['$after'] = $before;
        }
        if (!$hasRow) {
            $entry['$empty'] = true;
        }

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function cell(TableCell $cell): array
    {
        $content = [];
        foreach ($cell->children as $child) {
            $content[] = $child instanceof CellParagraph
                ? $this->textblock($child, $child->children, ['$type' => 'cell_paragraph'])
                : $this->block($child);
        }
        $carve = $this->json->fields($cell, ['header', 'colspan', 'rowspan']);
        if ($content === []) {
            $carve['$empty'] = true;
        }
        $attrs = ['carve' => Kit::carveAttr($carve)];
        if ($cell->colspan !== null && $cell->colspan > 1) {
            $attrs['colspan'] = $cell->colspan;
        }
        if ($cell->rowspan !== null && $cell->rowspan > 1) {
            $attrs['rowspan'] = $cell->rowspan;
        }

        return [
            'type' => $cell->header ? 'tableHeader' : 'tableCell',
            'attrs' => $attrs,
            'content' => $content !== [] ? $content : [['type' => 'paragraph']],
        ];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @return array<array<string, mixed>>
     */
    private function inlines(array $children): array
    {
        $out = [];
        $this->pushInlines($children, [], [], $out);

        return $out;
    }

    /**
     * The children of an inline container, or `[]`.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function inner(Node|BlockContent|InlineContent $node): array
    {
        return $node instanceof Strong || $node instanceof Emphasis || $node instanceof Underline || $node instanceof Strike
            || $node instanceof Highlight || $node instanceof Subscript || $node instanceof Superscript
            || $node instanceof Insert || $node instanceof Delete || $node instanceof SmallCaps || $node instanceof Span
            || $node instanceof Link || $node instanceof InlineFootnote || $node instanceof InlineExtension
            || $node instanceof CitationGroup ? $node->children : [];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param array<array<string, mixed>> $marks
     * @param array<string, true> $open
     * @param array<array<string, mixed>> $out
     */
    private function pushInlines(array $children, array $marks, array $open, array &$out): void
    {
        foreach ($children as $child) {
            $inner = $this->inner($child);
            $hostMark = $inner !== [] ? $this->loadMappedMark($child) : null;
            $hostName = Kit::str($hostMark['type'] ?? null);
            if ($hostMark !== null && !isset($open[$hostName])) {
                $this->pushInlines($inner, [...$marks, $hostMark], $open + [$hostName => true], $out);

                continue;
            }
            $hostNode = $this->loadMapped($child, 'inline', $marks);
            if ($hostNode !== null) {
                $out[] = $hostNode;

                continue;
            }
            $spec = Kit::MARKS[$child->type()->value] ?? null;
            if ($spec !== null && $inner !== [] && !isset($open[$spec[0]])) {
                [$mark, $owned] = $spec;
                $all = $this->json->fields($child);
                $carve = array_diff_key($all, array_flip($owned));
                $carve['$id'] = ++$this->id;
                $carve['$depth'] = count($marks);
                $attrs = ['carve' => $carve];
                foreach ($owned as $key) {
                    $attrs[$key] = $all[$key] ?? null;
                }
                if ($mark === 'link' && $this->denied($attrs['href'] ?? null)) {
                    $carve['href'] = $attrs['href'] ?? null;
                    $attrs['carve'] = $carve;
                    $attrs['href'] = null;
                }
                $this->pushInlines($inner, [...$marks, ['type' => $mark, 'attrs' => $attrs]], $open + [$mark => true], $out);

                continue;
            }
            $out[] = $this->leaf($child, $marks);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function leaf(Node|BlockContent|InlineContent $node, array $marks): array
    {
        return match (true) {
            $node instanceof Text => $node->value === ''
                ? $this->inlineAtom($node, $marks)
                : $this->withMarks(['type' => 'text', 'text' => $node->value], $marks),
            $node instanceof Code => $this->code($node, $marks),
            $node instanceof HardBreak => $this->withMarks(
                ['type' => 'hardBreak', 'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))]],
                $marks,
            ),
            $node instanceof SoftBreak => $this->withMarks(
                ['type' => 'carveSoftBreak', 'attrs' => ['carve' => Kit::carveAttr($this->json->fields($node))]],
                $marks,
            ),
            $node instanceof Image => $this->withMarks($this->image($node), $marks),
            $node instanceof Math => $this->withMarks([
                'type' => 'carveMath',
                'attrs' => [
                    'value' => $node->value,
                    'display' => $node->display,
                    'carve' => Kit::carveAttr($this->json->fields($node, ['value', 'display'])),
                ],
            ], $marks),
            $node instanceof FootnoteRef => $this->withMarks([
                'type' => 'carveFootnoteRef',
                'attrs' => [
                    'key' => $node->key,
                    'carve' => Kit::carveAttr($this->json->fields($node, ['key', 'namespace'])),
                ],
            ], $marks),
            default => $this->inlineAtom($node, $marks),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Code $node
     * @param array<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function code(Code $node, array $marks): array
    {
        if ($node->value === '') {
            return $this->inlineAtom($node, $marks);
        }
        $carve = $this->json->fields($node, ['value']);
        $carve['$id'] = ++$this->id;
        $carve['$depth'] = count($marks);

        return ['type' => 'text', 'text' => $node->value, 'marks' => [...$marks, ['type' => 'code', 'attrs' => ['carve' => $carve]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function image(Image $node): array
    {
        $denied = $this->denied($node->src);

        return [
            'type' => 'image',
            'attrs' => [
                'src' => $denied ? null : $node->src,
                'alt' => $node->alt,
                'title' => $node->tooltip,
                'carve' => Kit::carveAttr($this->json->fields($node, $denied ? ['alt', 'tooltip'] : ['src', 'alt', 'tooltip'])),
            ],
        ];
    }
}
