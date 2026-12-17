<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedResolvedView;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Node as EngineNode;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\UrlPolicy as TypedUrlPolicy;
use MarkupCarve\Carve\Options as TypedOptions;

/**
 * ProseMirror JSON of a Carve 0.2 tree, in the schema of the carve-grammars Tiptap kit (`tiptap/tree.js`).
 *
 * `ProseMirrorToCarve::toTree()` of the result gives the same tree for any document: a node the editor content
 * model cannot hold becomes an atom that carries it whole. A link or image destination the URL policy denies is
 * null in the attribute the editor renders and kept in `carve`, so the editor never resolves it (carve#6009). One value
 * changes: a supplied destination with whitespace, which no Carve source holds (C2-I-067), comes back percent-encoded.
 *
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 */
final class ProseMirrorRenderer
{
    use ProseMirrorRendererNodes;

    private EditorComments $comments;

    private InlineEdits $edits;

    private ParagraphRole $roles;

    private EditorReferences $references;

    private bool $caption = false;

    /**
     * @var array<\MarkupCarve\Carve\Ast\Enum\DocumentStage>
     */
    private const STAGES = [DocumentStage::ReferenceResolution, DocumentStage::TableAlignment];

    private int $id = 0;

    private Options $options;

    private TreeJson $json;

    private ProseMirrorTables $tables;

    private NodeKinds $kinds;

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
     * @param \MarkupCarve\Carve\Option\UrlPolicy|null $urlPolicy As for `Carve::render()`.
     */
    public function __construct(?array $mapping = null, ?TypedUrlPolicy $urlPolicy = null)
    {
        $this->options = Options::from($urlPolicy === null ? [] : ['urlPolicy' => (new OptionArrays())->urlPolicy($urlPolicy)]);
        $this->mapping = Kit::mapping($mapping);
        $this->json = new TreeJson();
        $this->comments = new EditorComments();
        $this->edits = new InlineEdits(new EditorLines(), $this->comments);
        $this->roles = new ParagraphRole($this->edits);
        $this->kinds = new NodeKinds();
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
        $source = TypedSources::origin($tree)?->source;
        $layout = $source !== null && $this->mayHaveDataTables($source) ? Carve::parseWithLayout($source)->layout : null;

        return $this->renderDocument($tree, $layout);
    }

    private function mayHaveDataTables(string $source): bool
    {
        return preg_match('/`{3,}[ \t]*[ct]sv\b/', $source) === 1;
    }

    /**
     * @return array{type: 'doc', attrs: array{carve: EditorNode|null}, content: EditorNodes}
     */
    private function renderDocument(Document $tree, ?Layout $layout): array
    {
        $tree = $this->resolved($tree);
        $this->tables = new ProseMirrorTables($this->json, $this->cellContent(...), $tree, $layout, $this->edits);
        $this->references = new EditorReferences($this->edits, $this->roles);
        foreach ($tree->children as $child) {
            $this->references->define($child->type()->value, get_object_vars($child)['key'] ?? null);
        }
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

        $fields = $this->json->fields($tree);
        // Any CRLF left after parsing includes a content CR.
        $endings = new EditorEndings($this->mapping['nodes'], $this->mapping['marks']);
        $endings->normalize($content);
        if ($endings->originals() !== []) {
            $fields['$literalCrValues'] = $endings->originals();
            $fields['$literalCr'] = true;
        }

        return [
            'type' => 'doc',
            'attrs' => ['carve' => Kit::carveAttr($fields)],
            'content' => $content,
        ];
    }

    /**
     * `render()` as JSON, for the editor's `setContent()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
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
     * @param \MarkupCarve\Carve\Options|null $options Passed to `Carve::parse()`.
     *
     * @return array<string, mixed>
     */
    public function renderSource(string $source, ?TypedOptions $options = null): array
    {
        if ($this->mayHaveDataTables($source)) {
            $result = Carve::parseWithLayout($source, $options);

            return $this->renderDocument($result->tree, $result->layout);
        }

        return $this->renderDocument(Carve::parse($source, $options), null);
    }

    /**
     * The tree resolved as `Carve::render()` resolves its input with the default options (C2-T-005). A typed parse
     * with the default heading ids is that already; resolving again without includes leaves the expansion out of its
     * stages.
     */
    private function resolved(Document $tree): Document
    {
        $origin = TypedSources::origin($tree);
        if ($origin !== null && $origin->headingIds === HeadingIds::KeepCase) {
            return $origin->includes ? $tree->withStages(self::STAGES) : $tree;
        }
        try {
            $resolved = (new TypedResolvedView($tree, Options::from([]), export: false))->document;

            return (new ExpansionBudget())->apply($resolved)->withStages(self::STAGES);
        } catch (UnsupportedNode) {
            // An expanded include, whose definitions resolve per file (C2-N-053), is resolved on its engine form.
            $resolve = Closure::bind(
                static fn (EngineNode $t, Options $o): array => Engine::resolvedTree($t, $o, false),
                null,
                Engine::class,
            );
            [$doc] = $resolve(TypedSources::internal($tree), Options::from([]));

            return TypedTree::fromInternal($doc, $origin?->source);
        }
    }

    private function denied(?string $url): bool
    {
        if ($url === null || UrlPolicy::passes($url, $this->options)) {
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
     * @return array<int, EditorNode>
     */
    private function blocks(array $children): array
    {
        $out = [];
        $before = null;
        foreach ($children as $child) {
            $pm = $this->block($child);
            $comment = ($pm['type'] ?? null) === 'carveComment';
            if ($comment && $this->comments->followsList(['type' => 'comment'] + Kit::carveOf($pm), $before)) {
                $pm['attrs'] = ['carve' => Kit::carveOf($pm) + ['$placed' => true]];
            }
            $before = $child->type()->value;
            $out[] = $pm;
        }

        return $out !== [] ? $out : [['type' => 'paragraph']];
    }

    /**
     * @return array<string, mixed>
     */
    private function block(Node|BlockContent|InlineContent $node): array
    {
        $caption = $this->kinds->captionOf($node);
        if ($caption !== null) {
            return $this->captioned($node, $caption);
        }
        $mapped = $this->loadMapped($node, 'block');
        if ($mapped !== null) {
            return $mapped;
        }
        $textblock = $this->kinds->textblockOf($node);
        if ($textblock !== null) {
            return $this->textblock($textblock, $textblock->children);
        }
        $container = $this->kinds->container($node);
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
            $node instanceof DefinitionList => $this->ownTypedChildren($node, 'carveDefinitionList'),
            $node instanceof LineBlock => $this->ownTypedChildren($node, 'carveLineBlock'),
            $node instanceof Table => $this->tables->table($node) ?? $this->blockAtom($node, ['caption']),
            default => $this->blockAtom($node),
        };
    }

    /**
     * The host node a tree node loads as, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $position `block` or `inline`
     * @param array<int, EditorNode> $marks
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
        $callbackNode = null;
        foreach ($this->mapping['nodes'] as $name => $entry) {
            if ($entry->as === null) {
                if ($uncaptioned) {
                    $callbackNode ??= TypedTree::fromEncoded(array_diff_key($this->json->node($node), ['caption' => true]));
                }
                $pm = $this->fromTree($entry, $uncaptioned ? $callbackNode : $node, $position);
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
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $position
     *
     * @return array<string, mixed>|null
     */
    private function fromTree(MappingEntry $entry, Node|BlockContent|InlineContent $node, string $position): ?array
    {
        $fromTree = $entry->fromTree;
        $pm = $fromTree !== null ? $fromTree($node, [
            'position' => $position,
            'blocks' => $this->blocks(...),
            'inlines' => $this->inlines(...),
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
        if ($declared === null || $entry->as !== ($position === 'block' ? Placement::Block : Placement::Inline)) {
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
}
