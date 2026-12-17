<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\DeferredDefinitions;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TreeReader;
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
 * `toTree()` builds the 0.2 tree, `convert()` writes its readonly nodes. A ProseMirror node or mark with no
 * Carve node in the kit or the `mapping` option is an error, not a skip.
 *
 * @phpstan-type CallbackTree array<array-key, mixed>
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class ProseMirrorToCarve
{
    use ProseMirrorToCarveBlocks;
    use ProseMirrorToCarveTablesAndMarks;

    private EditorComments $comments;

    private InlineEdits $edits;

    private ParagraphRole $roles;

    private EditorLines $lines;

    private DelimitedCells $delimited;

    private DocumentBlocks $documentBlocks;

    private EditorIdentity $identity;

    private bool $cell = false;

    private bool $dataTable = false;

    private ?string $cellLine = null;

    /**
     * The pointer of the line a caption stands under.
     */
    private ?string $figureLine = null;

    private bool $caption = false;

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
     * @var list<\MarkupCarve\Carve\ProseMirror\IgnoredAttribute>
     */
    private array $ignored = [];

    /**
     * @var array{
     *     nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     *     marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     * }
     */
    private array $mapping;

    private PointerLog $pointers;

    private TableFormats $formats;

    private NamedAtoms $named;

    private TreeJson $json;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, int>
     */
    private WeakMap $helperCalls;

    private int $restoredHelpers = 0;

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
        $this->comments = new EditorComments();
        $this->lines = new EditorLines();
        $this->edits = new InlineEdits($this->lines, $this->comments);
        $this->roles = new ParagraphRole($this->edits);
        $this->delimited = new DelimitedCells($this->edits);
        $this->helperCalls = new WeakMap();
        $this->pointers = new PointerLog();
    }

    /**
     * The ProseMirror JSON pointer of the node at `$treePath` in the last `toTree()` or `convert()`, such as the `path`
     * of a lint finding on the saved source: the pointer of the node or mark it came from, or of its nearest ancestor
     * that came from one (a span mark cell, a table section). Null when no ancestor did.
     */
    public function pointerFor(string $treePath): ?string
    {
        $pointers = $this->pointers->map();
        $at = $treePath;
        while (true) {
            if (array_key_exists($at, $pointers)) {
                return $pointers[$at];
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
     * @return list<\MarkupCarve\Carve\ProseMirror\IgnoredAttribute>
     */
    public function ignoredAttributes(): array
    {
        return $this->ignored;
    }

    /**
     * The Carve tree type of a ProseMirror node or mark name of the kit, or null when the kit does not map it.
     * `carveBlock` and `carveInline` carry a whole node of any type and give null.
     */
    public static function carveTypeFor(string $proseMirrorName): ?NodeType
    {
        return self::proseMirrorNames()[$proseMirrorName] ?? null;
    }

    /**
     * Every ProseMirror node and mark name the kit maps to one Carve tree type, as name => tree type.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\NodeType>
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

        $out += [
            Kit::MEDIA => 'paragraph',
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

        return array_map(NodeType::from(...), $out);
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
        $tree = $this->saved($doc)['tree'];
        $document = $this->readonly($tree);
        if ($document !== null) {
            $readback = $this->needsSuppliedReadback(json_encode($tree, JSON_PARTIAL_OUTPUT_ON_ERROR));
            // Released before the write, so the writer does not run next to the array tree.
            $tree = [];

            $written = $this->generatedWrite($document, $options, $readback);
            $refused = Writer::refusing($written->diagnostics);
            if ($refused !== []) {
                throw new CarveWriteError($refused);
            }

            return $written->source;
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
        $tree = $this->saved($doc)['tree'];
        $document = $this->readonly($tree);
        if ($document === null) {
            return $this->unholdable($tree, $options);
        }
        $readback = $this->needsSuppliedReadback(json_encode($tree, JSON_PARTIAL_OUTPUT_ON_ERROR));
        $tree = [];

        return $this->generatedWrite($document, $options, $readback);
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
        // Taking nodes out moves the tables to other paths.
        $this->formats = new TableFormats();
        $nodes = new UnholdableNodes();
        $document = $this->readonly($nodes->strip($tree));
        if ($document === null) {
            throw new CarveTreeError('', TreeErrorReason::InvalidValue);
        }

        return $nodes->report($this->generatedWrite(
            $document,
            $options,
            $this->needsSuppliedReadback(json_encode($tree, JSON_PARTIAL_OUTPUT_ON_ERROR)),
        ));
    }

    /**
     * The editor adapter built this tree here, so the writer can certify its generated form without the supplied-tree
     * read-back. Keep the same option conversion as the public write entry point.
     */
    private function generatedWrite(Document $document, ?TypedOptions $options, bool $readback): WriteResult
    {
        $format = (new OptionsConverter($options))->toFormatArray();

        $layout = $this->formats->layout();
        if ($layout !== null) {
            $written = Writer::writeWithDiagnostics($document, $layout, $format);
            if (Writer::refusing($written->diagnostics) === []) {
                return $written;
            }
        }

        return Writer::writeWithDiagnostics($document, null, $format, $readback);
    }

    /**
     * The generated writer can skip read-back except where inline ownership depends on an adjacent reference,
     * whitespace atom or footnote delimiter. Those forms need the ordinary repair rounds.
     */
    private function needsSuppliedReadback(string|false $treeJson): bool
    {
        if ($treeJson === false || json_last_error() !== JSON_ERROR_NONE) {
            return true;
        }

        return str_contains($treeJson, '"refForm":"' . RefForm::Shortcut->value . '"')
            || str_contains($treeJson, '"type":"' . NodeType::NonBreakingSpace->value . '"')
            || str_contains($treeJson, '"type":"' . NodeType::InlineFootnote->value . '"');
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
     * The Carve 0.2 tree of a ProseMirror document.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     */
    public function toTree(array|string $doc): Document
    {
        $tree = $this->saved($doc)['tree'];

        return $this->read($tree);
    }

    /**
     * The tree with where its nodes came from.
     *
     * @param array<string, mixed>|string $doc The editor's `getJSON()`, decoded or as JSON.
     */
    public function toTreeWithOrigins(array|string $doc): ProseMirrorTree
    {
        $saved = $this->savedTree($doc);

        return new ProseMirrorTree($this->read($saved['tree']), $saved['origins'], $saved['pointers'], $this->ignored);
    }

    /**
     * @param-out array<array-key, DecodedValue> $tree
     *
     * @param array<string, mixed> $tree Consumed into the checked readonly document.
     */
    private function read(array &$tree): Document
    {
        return (new TreeReader())->documentFromArray($tree);
    }

    /**
     * @param array<array-key, mixed> $content
     * @param string $pointer
     * @param \MarkupCarve\Carve\Ast\DeferredDefinitions $definitions
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function typedBlocks(array $content, string $pointer, DeferredDefinitions $definitions): array
    {
        $out = [];
        foreach ($this->blocks(Kit::nodes($content), $pointer, helper: true) as $child) {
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
            $definitions->remember($node);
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
     * @param \MarkupCarve\Carve\Ast\DeferredDefinitions $definitions
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function typedInlines(array $content, string $pointer, DeferredDefinitions $definitions): array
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
            $definitions->remember($node);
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
            $this->restoredHelpers++;
            $encoded = $this->json->node($node);

            return;
        }
        $before = $this->restoredHelpers;
        foreach (get_object_vars($node) as $field => $value) {
            if ($value instanceof Node && is_array($encoded[$field] ?? null)) {
                $this->restoreCallbackPointers($value, $encoded[$field]);
            } elseif (is_array($value) && is_array($encoded[$field] ?? null)) {
                $this->restoreCallbackItems($value, $encoded[$field]);
            } elseif (is_object($value) && is_array($encoded[$field] ?? null)) {
                $this->restoreCallbackValueObject($value, $encoded[$field]);
            }
        }
        // A callback owns the wrapper, but helper descendants still belong to the editor.
        $encoded[$before === $this->restoredHelpers ? '$host' : '$wrapper'] = true;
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
            } elseif (is_object($node) && is_array($encoded[$key] ?? null)) {
                $this->restoreCallbackValueObject($node, $encoded[$key]);
            }
        }
    }

    /**
     * Restore helper origins inside typed value objects such as metadata.
     *
     * @phpstan-param CallbackTree $encoded
     *
     * @param object $value
     * @param array<array-key, array|bool|float|int|string|null|object> $encoded
     */
    private function restoreCallbackValueObject(object $value, array &$encoded): void
    {
        foreach (get_object_vars($value) as $field => $child) {
            if (!is_array($encoded[$field] ?? null)) {
                continue;
            }
            if ($child instanceof Node) {
                $this->restoreCallbackPointers($child, $encoded[$field]);
            } elseif (is_array($child)) {
                $this->restoreCallbackItems($child, $encoded[$field]);
            } elseif (is_object($child)) {
                $this->restoreCallbackValueObject($child, $encoded[$field]);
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
     * @return array{tree: array<string, mixed>, origins: array<int|null>, pointers: array<string, string>}
     */
    public function savedTree(array|string $doc): array
    {
        return $this->saved($doc) + ['pointers' => $this->pointers->map()];
    }

    /**
     * `savedTree()` with the pointers left in `$this->pointers`.
     *
     * @param array<string, mixed>|string $doc
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{tree: array<string, mixed>, origins: array<int|null>}
     */
    private function saved(array|string $doc): array
    {
        if (is_string($doc)) {
            $doc = Kit::decode($doc);
        }
        if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
            throw new CarveOptionError('doc', 'expected a ProseMirror doc node');
        }
        $carve = Kit::carveOf($doc);
        $this->mappedBlocks = [];
        $this->formats = new TableFormats();
        $this->identity = new EditorIdentity($carve);
        $this->documentBlocks = new DocumentBlocks($this->comments);
        $this->cell = $this->caption = false;
        $this->dataTable = false;
        $this->cellLine = null;
        $this->figureLine = null;
        $values = $carve['$literalCrValues'] ?? null;
        $legacy = ($carve['$literalCr'] ?? null) === true && !is_array($values);
        $endings = new EditorEndings(
            $this->mapping['nodes'],
            $this->mapping['marks'],
            is_array($values) ? array_filter($values, is_string(...)) : [],
        );
        foreach ($this->content($doc) as $at => $pm) {
            if (!$legacy) {
                $pm = $endings->normalize([$pm])[0];
            }
            $run = $this->blockRun($pm, '/content/' . $at);
            $this->documentBlocks->add($run, $this->originIndex($pm));
        }
        [$children, $origins] = $this->documentBlocks->finish();
        unset($this->documentBlocks);
        $fields = Kit::treeFields($carve);
        $version = $this->identity->version($fields['astVersion'] ?? AstVersion::CURRENT);
        $tree = ['type' => 'document', 'astVersion' => $version] + $fields;
        $tree['children'] = $children;
        unset($children);
        $references = new EditorReferences($this->edits, $this->roles);
        $references->detach($tree);
        $tree['$pointer'] = '';
        $this->pointers = new PointerLog();
        $this->mappedBlocks = [];
        $this->strip($tree, '');
        $references->refresh($tree);
        unset($this->identity);
        $this->ignored = [];
        $this->collectIgnored(Kit::map($doc), '');

        return ['tree' => Kit::map($tree), 'origins' => $origins];
    }

    /**
     * Moves each node's `$pointer` into `$this->pointers` under its tree path.
     *
     * @param array<array-key, mixed> $node Updated in place, so the tree is never held twice.
     * @param string $path
     * @param bool $host
     */
    private function strip(array &$node, string $path, bool $host = false): void
    {
        $host = $host || isset($node['$host']);
        if (!$host && !isset($node['$wrapper'])) {
            $this->identity->restore($node);
        }
        unset($node['$origin'], $node['$wrapper'], $node['$whole'], $node['$host'], $node['$feed'], $node['$defined']);
        if (array_key_exists('$pointer', $node)) {
            $this->pointers->add($path, Kit::str($node['$pointer']));
            unset($node['$pointer']);
        }
        if (isset($node['$format'])) {
            $this->formats->add($path, $node['$format']);
            unset($node['$format']);
        }
        foreach ($node as $key => &$value) {
            if (is_array($value) && !isset(TreeDepth::OPAQUE_FIELDS[$key]) && !in_array($key, ['attrs', 'pos'], true)) {
                $this->stripValue($value, $path . '/' . $key, $host);
            }
        }
        unset($value);
    }

    /**
     * Descend through value objects represented as arrays until a typed node carries an editor pointer.
     *
     * @phpstan-param CallbackTree $value
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $value
     * @param string $path
     * @param bool $host
     */
    private function stripValue(array &$value, string $path, bool $host): void
    {
        if (is_string($value['type'] ?? null)) {
            $this->strip($value, $path, $host);

            return;
        }
        foreach ($value as $key => &$child) {
            if (is_array($child)) {
                $this->stripValue($child, $path . '/' . $key, $host);
            }
        }
        unset($child);
    }
}
