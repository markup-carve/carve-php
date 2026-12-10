<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;
use TypeError;
use ValueError;
use WeakMap;

/**
 * Carve from ProseMirror JSON in the schema of the carve-grammars Tiptap kit (`tiptap/tree.js`).
 *
 * `toTree()` builds the 0.2 tree, `convert()` writes its readonly nodes with `Carve::write()`. A ProseMirror node or mark with no
 * Carve node in the kit or the `mapping` option is an error, not a skip.
 *
 * @phpstan-type CallbackTree array<array-key, mixed>
 */
final class ProseMirrorToCarve
{
    use ProseMirrorToCarveBlocks;
    use ProseMirrorToCarveTablesAndMarks;

    /**
     * @var array<string, array{0: string, 1: array<string>}>|null
     */
    private ?array $textblocks = null;

    /**
     * @var array<string, array{0: string, 1: array<string>}>|null
     */
    private ?array $containers = null;

    /**
     * @var array<string, array{0: string, 1: array<string>}>|null
     */
    private ?array $marks = null;

    /**
     * The attributes each node and mark reads; any other attribute with a value is reported as ignored.
     *
     * @var array<string, array<string>>
     */
    private const READ = [
        'heading' => ['level'],
        'codeBlock' => ['language'],
        'orderedList' => ['start'],
        'taskItem' => ['checked'],
        'tableCell' => ['colspan', 'rowspan'],
        'tableHeader' => ['colspan', 'rowspan'],
        'image' => ['src', 'alt', 'title'],
        'link' => ['href'],
        'carveAdmonition' => ['kind'],
        'carveMath' => ['value', 'display'],
        'carveFootnoteRef' => ['key'],
        'mention' => ['mentionSuggestionChar'],
        'carveMention' => ['mentionSuggestionChar'],
        'carveTag' => ['mentionSuggestionChar'],
        'carveLiteral' => ['content'],
        'carveCommentInline' => ['content', 'block', 'delimited'],
    ];

    /**
     * Named atoms the 0.1 bridge read, stock Tiptap `mention` among them: name => [sigil, tree type, name field].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const NAMED = [
        'mention' => ['@', 'mention', 'target'],
        'carveMention' => ['@', 'mention', 'target'],
        'carveTag' => ['#', 'tag', 'name'],
    ];

    /**
     * Inline nodes that a cell of the 0.1 editor shape holds directly, without a paragraph.
     *
     * @var array<string, true>
     */
    private const INLINE_LEAVES = [
        'text' => true,
        'hardBreak' => true,
        'carveSoftBreak' => true,
        'carveMath' => true,
        'carveFootnoteRef' => true,
        'carveInline' => true,
        'mention' => true,
        'carveMention' => true,
        'carveTag' => true,
        'carveLiteral' => true,
        'carveCommentInline' => true,
    ];

    /**
     * Values the kit's own extensions give every node or mark of a type, which carry nothing to lose.
     *
     * @var array<string, array<string, string>>
     */
    private const STOCK = ['link' => ['target' => '_blank', 'rel' => 'noopener noreferrer nofollow']];

    /**
     * @var array<array{path: string, type: string, attribute: string, value: mixed}>
     */
    private array $ignored = [];

    /**
     * @var array{
     *     nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     *     marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     * }
     */
    private array $mapping;

    /**
     * @var array<string, string>
     */
    private array $pointers = [];

    private NamedAtoms $named;

    private TreeJson $json;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, int>
     */
    private WeakMap $helperCalls;

    private int $activeMappingCall = 0;

    private int $nextMappingCall = 0;

    /**
     * Callback blocks available to the typed child helper during the current save.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\BlockContent>
     */
    private array $mappedBlocks = [];

    /**
     * @param array<string, mixed>|null $mapping The host's own ProseMirror nodes and marks (docs/prosemirror.md).
     */
    public function __construct(?array $mapping = null)
    {
        $this->mapping = Kit::mapping($mapping);
        $this->named = new NamedAtoms();
        $this->json = new TreeJson();
        $this->helperCalls = new WeakMap();
    }

    /**
     * The ProseMirror JSON pointer of the node at `$treePath` in the last `toTree()` or `convert()`, such as the `path`
     * of a lint finding on the saved source: the pointer of the node or mark it came from, or of its nearest ancestor
     * that came from one (a span mark cell, a table section). Null when no ancestor did.
     */
    public function pointerFor(string $treePath): ?string
    {
        $at = $treePath;
        while (true) {
            if (array_key_exists($at, $this->pointers)) {
                return $this->pointers[$at];
            }
            if ($at === '') {
                return null;
            }
            $at = substr($at, 0, (int)strrpos($at, '/'));
        }
    }

    /**
     * The attributes the last `toTree()` or `convert()` did not read, each with the JSON pointer of its node or mark in
     * the saved document. A host that must not lose editor state can refuse a save when this is not empty.
     *
     * @return array<array{path: string, type: string, attribute: string, value: mixed}>
     */
    public function ignoredAttributes(): array
    {
        return $this->ignored;
    }

    /**
     * The Carve tree type of a ProseMirror node or mark name of the kit, or null when the kit does not map it.
     * `carveBlock` and `carveInline` carry a whole node of any type and give null.
     */
    public static function carveTypeFor(string $proseMirrorName): ?string
    {
        return self::proseMirrorNames()[$proseMirrorName] ?? null;
    }

    /**
     * Every ProseMirror node and mark name the kit maps to one Carve tree type, as name => tree type.
     *
     * @return array<string, string>
     */
    public static function proseMirrorNames(): array
    {
        $out = [];
        foreach ([Kit::TEXTBLOCKS, Kit::CONTAINERS, Kit::MARKS] as $table) {
            foreach ($table as $tree => [$name]) {
                $out[$name] = $tree;
            }
        }
        foreach (Kit::CODE_BLOCKS as $tree => $name) {
            $out[$name] = $tree;
        }

        return $out + [
            'codeBlock' => 'code_block',
            'horizontalRule' => 'thematic_break',
            'bulletList' => 'list',
            'orderedList' => 'list',
            'taskList' => 'list',
            'listItem' => 'list_item',
            'taskItem' => 'list_item',
            'carveDefinitionList' => 'definition_list',
            'carveLineBlock' => 'line_block',
            'table' => 'table',
            'tableRow' => 'table_row',
            'tableCell' => 'table_cell',
            'tableHeader' => 'table_cell',
            'text' => 'text',
            'code' => 'code',
            'hardBreak' => 'hard_break',
            'carveSoftBreak' => 'soft_break',
            'image' => 'image',
            'carveMath' => 'math',
            'carveFootnoteRef' => 'footnote_ref',
        ];
    }

    /**
     * The canonical Carve source of a ProseMirror document.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     * @param \MarkupCarve\Carve\Options|null $options Passed to `Carve::write()`.
     *
     * @throws \MarkupCarve\Carve\Writer\CarveWriteError
     */
    public function convert(array|string $doc, ?TypedOptions $options = null): string
    {
        $tree = Kit::map($this->withRoles($this->savedTree($doc)['tree']));
        $document = $this->readonly($tree);
        if ($document !== null) {
            return Carve::write($document, $options);
        }
        $written = $this->unholdable($tree, $options);
        $refused = Writer::refusing($written->diagnostics);
        if ($refused !== []) {
            throw new CarveWriteError($refused);
        }

        return $written->source;
    }

    /**
     * The nearest Carve source and writer losses of the same tree used by `convert()`.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     * @param \MarkupCarve\Carve\Options|null $options Passed to `Carve::writeWithDiagnostics()`.
     */
    public function convertWithDiagnostics(array|string $doc, ?TypedOptions $options = null): WriteResult
    {
        $tree = Kit::map($this->withRoles($this->savedTree($doc)['tree']));
        $document = $this->readonly($tree);

        return $document !== null ? Carve::writeWithDiagnostics($document, $options) : $this->unholdable($tree, $options);
    }

    /**
     * The write of a tree with nodes no readonly node can hold: those are reported as `structure-unspellable`, the
     * rest is written.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Options|null $options
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError Where no node of the tree can be taken out to make it holdable.
     */
    private function unholdable(array $tree, ?TypedOptions $options): WriteResult
    {
        $nodes = new UnholdableNodes();
        $document = $this->readonly($nodes->strip($tree));
        if ($document === null) {
            throw new CarveTreeError('', TreeErrorReason::InvalidValue);
        }

        return $nodes->report(Carve::writeWithDiagnostics($document, $options));
    }

    /**
     * The readonly document of the tree, or null for a tree no readonly node can hold. A host `toTree` result can be
     * one; `unholdable()` then reports what no node holds (structure-unspellable).
     *
     * @param array<string, mixed> $tree
     */
    private function readonly(array $tree): ?Document
    {
        try {
            $document = TypedTree::fromEncoded($tree);
        } catch (CarveTreeError|TypeError|InvalidArgumentException|ValueError) {
            return null;
        }

        return $document instanceof Document ? $document : null;
    }

    /**
     * The tree with the role on every paragraph that its content gives on read-back (C2-B-157, C2-B-158). The saved
     * tree leaves `role` as the editor kit does; the source must not lose it.
     *
     * @param array<mixed> $node
     * @param bool $add False to only recompute a role the paragraph already carries.
     *
     * @return array<mixed>
     */
    private function withRoles(array $node, bool $add = true): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->withRoles($value, $add);
            }
        }
        if (($node['type'] ?? null) !== 'paragraph' || (!$add && !array_key_exists('role', $node))) {
            return $node;
        }

        return $this->withRole($node);
    }

    /**
     * The Carve 0.2 tree of a ProseMirror document.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     */
    public function toTree(array|string $doc): Document
    {
        return $this->directTree($doc)->tree;
    }

    /**
     * The tree with where its nodes came from.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     */
    public function toTreeWithOrigins(array|string $doc): ProseMirrorTree
    {
        return $this->directTree($doc);
    }

    /**
     * Build one top-level block at a time so its encoded arrays leave memory before the next block.
     *
     * @param array<string, mixed>|string $doc
     */
    private function directTree(array|string $doc): ProseMirrorTree
    {
        if (is_string($doc)) {
            $doc = Kit::decode($doc);
        }
        if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
            throw new InvalidArgumentException('ProseMirrorToCarve expects a ProseMirror doc node');
        }
        $doc = Kit::map($doc);
        $root = ['type' => 'document', 'astVersion' => AstVersion::CURRENT];
        foreach (Kit::treeFields(Kit::carveOf($doc)) as $key => $value) {
            $root[$key] = $value;
        }
        $this->pointers = ['' => ''];
        $children = [];
        $origins = [];
        $content = $doc['content'] ?? null;
        if (!is_array($content) || !array_is_list($content)) {
            $content = [];
        }
        foreach ($content as $at => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $pm = Kit::map($raw);
            if ($this->isPlaceholder($pm)) {
                continue;
            }
            $node = $this->block($pm, '/content/' . $at);
            if ($node === null) {
                continue;
            }
            $index = count($children);
            $node = $this->strip(Kit::map($this->withRoles($node, false)), '/children/' . $index);
            if (TreeDepth::exceeds($node)) {
                throw new CarveTreeError('/children/' . $index, TreeErrorReason::TooDeep);
            }
            try {
                $children[] = TypedTree::consumeNode($node);
            } catch (CarveTreeError $error) {
                throw new CarveTreeError('/children/' . $index . $error->path, $error->reason, '', $error);
            }
            $loaded = Kit::carveOf($pm)['$index'] ?? null;
            $origins[] = is_int($loaded) ? $loaded : null;
        }
        $root['children'] = $children;
        $this->ignored = [];
        $this->collectIgnored(Kit::map($doc), '');

        return new ProseMirrorTree(TypedTree::consumeArray($root), $origins, $this->pointers);
    }

    /**
     * @param array<array-key, mixed> $content
     * @param string $pointer
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function typedBlocks(array $content, string $pointer): array
    {
        $out = [];
        foreach ($this->blocks(Kit::nodes($content), $pointer) as $child) {
            $path = $child['$pointer'] ?? null;
            if (is_string($path) && isset($this->mappedBlocks[$path])) {
                $node = $this->mappedBlocks[$path];
            } else {
                $prepared = $child;
                $this->reuseMappedDescendants($prepared);
                $node = TypedTree::fromEncoded(Kit::map($prepared));
            }
            if (is_string($path)) {
                unset($this->mappedBlocks[$path]);
            }
            if (!$node instanceof Node || !$node instanceof BlockContent) {
                throw new CarveOptionError('mapping', 'blocks helper must produce block nodes');
            }
            if (isset($this->helperCalls[$node])) {
                $node = clone $node;
            }
            $this->helperCalls[$node] = $this->activeMappingCall;
            $this->json->remember($node, $child);
            $out[] = $node;
        }

        return $out;
    }

    /**
     * Reuse callback nodes inside a built-in container before decoding that container.
     *
     * @phpstan-param CallbackTree $fields
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $fields
     */
    private function reuseMappedDescendants(array &$fields): void
    {
        foreach ($fields as $key => &$value) {
            if (!is_array($value) || isset(TreeDepth::OPAQUE_FIELDS[$key]) || in_array($key, ['attrs', 'pos', 'metadata'], true)) {
                continue;
            }
            $path = $value['$pointer'] ?? null;
            if (is_string($value['type'] ?? null) && is_string($path) && isset($this->mappedBlocks[$path])) {
                $value = $this->mappedBlocks[$path];
                unset($this->mappedBlocks[$path]);

                continue;
            }
            $this->reuseMappedDescendants($value);
        }
    }

    /**
     * @param array<array-key, mixed> $content
     * @param string $pointer
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function typedInlines(array $content, string $pointer): array
    {
        $out = [];
        foreach ($this->inlines(Kit::nodes($content), $pointer) as $child) {
            $node = TypedTree::fromEncoded($child);
            if (!$node instanceof InlineContent) {
                throw new CarveOptionError('mapping', 'inlines helper must produce inline nodes');
            }
            if (isset($this->helperCalls[$node])) {
                $node = clone $node;
            }
            $this->helperCalls[$node] = $this->activeMappingCall;
            $this->json->remember($node, $child);
            $out[] = $node;
        }

        return $out;
    }

    /**
     * Keep JSON pointers for typed children supplied by a callback helper.
     *
     * @phpstan-param CallbackTree $encoded
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<array-key, array|bool|float|int|string|null|object> $encoded
     */
    private function restoreCallbackPointers(Node $node, array &$encoded): void
    {
        if (isset($this->helperCalls[$node])) {
            $encoded = $this->json->node($node);

            return;
        }
        foreach (get_object_vars($node) as $field => $value) {
            if ($value instanceof Node && is_array($encoded[$field] ?? null)) {
                $this->restoreCallbackPointers($value, $encoded[$field]);
            } elseif (is_array($value) && is_array($encoded[$field] ?? null)) {
                $this->restoreCallbackItems($value, $encoded[$field]);
            }
        }
    }

    /**
     * @phpstan-param CallbackTree $encoded
     * @phpstan-param CallbackTree $nodes
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $nodes
     * @param array<array-key, array|bool|float|int|string|null|object> $encoded
     */
    private function restoreCallbackItems(array $nodes, array &$encoded): void
    {
        foreach ($nodes as $key => $node) {
            if ($node instanceof Node && is_array($encoded[$key] ?? null)) {
                $this->restoreCallbackPointers($node, $encoded[$key]);
            } elseif (is_array($node) && is_array($encoded[$key] ?? null)) {
                $this->restoreCallbackItems($node, $encoded[$key]);
            }
        }
    }

    /**
     * The tree as the kit saves it (`tiptap/tree.js`), in its key order, with the origins and pointers of
     * `toTreeWithOrigins()`.
     *
     * @internal For `convert()` and the kit wire tests: the tree as decoded AST JSON, which a host mapping can make one
     *   no reader takes.
     *
     * @param array<string, mixed>|string $doc
     *
     * @throws \InvalidArgumentException
     *
     * @return array{tree: array<string, mixed>, origins: array<int|null>, pointers: array<string, string>}
     */
    public function savedTree(array|string $doc): array
    {
        if (is_string($doc)) {
            $doc = Kit::decode($doc);
        }
        if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
            throw new InvalidArgumentException('ProseMirrorToCarve expects a ProseMirror doc node');
        }
        $this->mappedBlocks = [];
        $children = [];
        $origins = [];
        foreach ($this->content($doc) as $at => $pm) {
            if ($this->isPlaceholder($pm)) {
                continue;
            }
            $node = $this->block($pm, '/content/' . $at);
            if ($node === null) {
                continue;
            }
            $children[] = $node;
            $index = Kit::carveOf($pm)['$index'] ?? null;
            $origins[] = is_int($index) ? $index : null;
        }
        $tree = ['type' => 'document', 'astVersion' => AstVersion::CURRENT];
        foreach (Kit::treeFields(Kit::carveOf($doc)) as $key => $value) {
            $tree[$key] = $value;
        }
        $tree['children'] = $children;
        $tree['$pointer'] = '';
        $this->pointers = [];
        $this->mappedBlocks = [];
        $tree = $this->strip($tree, '');
        $this->ignored = [];
        $this->collectIgnored(Kit::map($doc), '');

        return ['tree' => $tree, 'origins' => $origins, 'pointers' => $this->pointers];
    }

    /**
     * Moves each node's `$pointer` into `$this->pointers` under its tree path.
     *
     * @param array<string, mixed> $node
     * @param string $path
     *
     * @return array<string, mixed>
     */
    private function strip(array $node, string $path): array
    {
        // The role can remove blank children, so update it before assigning child paths.
        if (($node['type'] ?? null) === 'paragraph' && array_key_exists('role', $node)) {
            $node = Kit::map($this->withRole($node));
        }
        if (array_key_exists('$pointer', $node)) {
            $this->pointers[$path] = Kit::str($node['$pointer']);
            unset($node['$pointer']);
        }
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (!array_is_list($value)) {
                if (is_string($value['type'] ?? null)) {
                    $node[$key] = $this->strip($value, $path . '/' . $key);
                }

                continue;
            }
            foreach ($value as $index => $item) {
                if (is_array($item) && is_string($item['type'] ?? null)) {
                    $value[$index] = $this->strip($item, $path . '/' . $key . '/' . $index);
                }
            }
            $node[$key] = $value;
        }

        return $node;
    }
}
