<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\EditorSession;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\WriteResult;
use SplObjectStorage;

/**
 * The public entry of the 0.2 engine (tooling.md C2-T-005): parse, render, lint, format and write, HTML import, tree
 * JSON, include dependencies and the output writers. Trees are the readonly `Ast` classes and options are the typed
 * `Options`; every call validates its options and throws only errors that implement `CarveException`.
 */
final class Carve
{
    /**
     * The specification this engine implements, and the commit of markup-carve/carve it pins.
     *
     * @var array{version: string, commit: string}
     */
    public const SPEC_VERSION = Tables::SPEC_VERSION;

    /**
     * The node types of the pinned tree schema: those a document holds as blocks, and those a paragraph holds.
     *
     * @var array{block: array<string>, inline: array<string>}
     */
    public const NODE_TYPES = Tables::NODE_TYPES;

    private static ?Options $defaultParseOptions = null;

    /**
     * Parse and resolve: the tree of a source.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public static function parse(string $source, ?TypedOptions $options = null, bool $positions = true): Document
    {
        return self::typedParse($source, $options, $positions)->tree;
    }

    /**
     * Parse and resolve, with the entries of the parse channel (C2-A-173).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public static function parseWithDiagnostics(string $source, ?TypedOptions $options = null, bool $positions = true): ParseResult
    {
        return self::typedParse($source, $options, $positions);
    }

    /**
     * Parse and resolve, with the source-layout record of the input (C2-L-001, C2-L-003: the tree is the same).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public static function parseWithLayout(string $source, ?TypedOptions $options = null, bool $positions = true): LayoutResult
    {
        $parsed = Engine::parseWithLayout($source, $options ?? []);

        return new LayoutResult(
            TypedSources::typed($parsed->tree, $positions ? $source : null),
            $parsed->layout,
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
    }

    public static function supportsIncrementalParagraphReuse(): bool
    {
        return true;
    }

    /**
     * Start a source-authoritative editor session with byte-range edits and optional host identities from a prior tree.
     */
    public static function createEditorSession(
        string $source,
        ?TypedOptions $options = null,
        ?Document $priorTree = null,
    ): EditorSession {
        return new EditorSession($source, $options, $priorTree);
    }

    /**
     * Reads a source-layout record as JSON, refusing what C2-L-008 and C2-L-058 refuse.
     *
     * @param string $json
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $tree The tree the record belongs to, for the order of
     *   extension slots.
     *
     * @return array<mixed>
     */
    public static function validateLayout(string $json, ?Document $tree = null): array
    {
        $decoded = $tree === null ? null : json_decode(TypedTree::json($tree), true, 4096, JSON_THROW_ON_ERROR);

        return Engine::validateLayout($json, is_array($decoded) ? $decoded : null);
    }

    /**
     * Carve source to HTML; `render()` takes a tree as well.
     */
    public static function toHtml(string $source, ?TypedOptions $options = null, ?PhpRender $host = null): string
    {
        return Engine::toHtml($source, $options ?? [], $host);
    }

    /**
     * C2-T-005 `render`: the HTML of Carve source or of a tree of `parse()` or `decodeTree()`. A tree is validated
     * (C2-A-188) and resolved again with the render options on a copy.
     */
    public static function render(Document|string $input, ?TypedOptions $options = null, ?PhpRender $host = null): string
    {
        // An unchanged `parse()` result whose heading ids the options resolve alike is read from its readonly nodes.
        $origin = $input instanceof Document && $host === null ? TypedSources::origin($input) : null;
        if ($input instanceof Document && $origin?->headingIds !== null) {
            $opts = $options === null
                ? Options::from([], ['parse', 'resolve', 'render'])
                : $options->toInternalFor(['parse', 'resolve', 'render']);
            $html = $opts->headingIds === $origin->headingIds ? (new TypedHtmlRenderer($opts))->render($input, $origin->includes) : null;
            if ($html !== null) {
                return $html;
            }
        }

        return Engine::render(TypedSources::input($input), $options ?? [], $host);
    }

    /**
     * Render, with the entries of the parse and the render-loss channels (C2-A-173). A tree has no parse entries.
     */
    public static function renderWithDiagnostics(
        Document|string $input,
        ?TypedOptions $options = null,
        ?PhpRender $host = null,
    ): RenderResult {
        return Engine::renderWithDiagnostics(TypedSources::input($input), $options ?? [], $host);
    }

    /**
     * C2-X-053 to C2-X-055: run named host passes on a copied resolved view before HTML rendering.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function renderWithDocumentTransforms(
        Document|string $input,
        array $transforms,
        ?TypedOptions $options = null,
        ?PhpRender $host = null,
    ): RenderResult {
        return Engine::renderWithDocumentTransforms(TypedSources::input($input), $transforms, $options ?? [], $host);
    }

    /**
     * C2-T-054: the resolved render tree before document transforms or HTML.
     */
    public static function renderView(Document|string $input, ?TypedOptions $options = null, ?PhpRender $host = null): RenderView
    {
        $view = Engine::renderView(TypedSources::input($input), $options ?? [], $host);

        return new RenderView(TreeEncoder::renderViewJson($view, is_string($input) ? $input : TypedSources::origin($input)?->source));
    }

    /**
     * C2-H-219: render the change between two document trees as an HTML fragment.
     */
    public static function renderDiff(Document $before, Document $after, ?TypedOptions $options = null): string
    {
        return Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), $options?->toSelectedArray() ?? []);
    }

    /**
     * Render the complete document before delivering it to the sink. A failed render never calls the sink.
     *
     * @param string $source
     * @param callable(string): void $sink
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     *
     * @return 'complete'
     */
    public static function tryRenderHtmlStreaming(
        string $source,
        callable $sink,
        ?TypedOptions $options = null,
        ?PhpRender $host = null,
    ): string {
        return Engine::tryRenderHtmlStreaming($source, $sink, $options ?? [], $host);
    }

    /**
     * Carve source to the bare tree as JSON (C2-A-012), with positions.
     */
    public static function toJson(string $source, ?TypedOptions $options = null): string
    {
        return Engine::toJson($source, $options ?? []);
    }

    /**
     * C2-W-103, C2-W-109: the lint findings of a source, with the catalog messages, byte ranges and tree paths. A
     * prepared handle carries its own options.
     *
     * @throws \MarkupCarve\Carve\OptionError
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function lint(PreparedLint|string $source, ?TypedOptions $options = null): array
    {
        if ($source instanceof PreparedLint) {
            if ($options !== null) {
                throw new OptionError('option lint: options belong to prepareLint');
            }

            return Engine::lint($source);
        }

        return Engine::lint($source, $options ?? TypedOptions::defaults());
    }

    /**
     * C2-T-005 `prepareLint`: one parse that `lint()` and the host's own tree reads share.
     */
    public static function prepareLint(string $source, ?TypedOptions $options = null): PreparedLint
    {
        return Engine::prepareLint($source, $options);
    }

    /**
     * The HTML importer (import-html.md): the tree, the canonical source and the diagnostics of an HTML string. Needs
     * `ext-dom`. The companion carries the PHP-only HTML switch `maxDepth`.
     *
     * @throws \MarkupCarve\Carve\OptionError A companion for another input format.
     */
    public static function importHtml(string $html, ?TypedOptions $options = null, ?PhpImport $host = null): ImportResult
    {
        if ($host === null) {
            return Engine::importHtml($html, $options ?? TypedOptions::defaults());
        }
        if ($host->from !== ImportFormat::Html) {
            throw new OptionError('option from: importHtml reads HTML only');
        }

        return Engine::importDocument($html, $options ?? TypedOptions::defaults(), $host);
    }

    /**
     * C2-T-005 `importDocument`: the importer for the format the host companion names (HTML by default).
     */
    public static function importDocument(string $input, ?TypedOptions $options = null, ?PhpImport $host = null): ImportResult
    {
        return Engine::importDocument($input, $options ?? TypedOptions::defaults(), $host);
    }

    /**
     * C2-N-083: the includes of a tree in tree order. Source is parsed first with `$options`, which then needs `includes`
     * for any include to be read.
     *
     * @return array<array{path: string, from: string|null, file: string|null, read: bool}>
     */
    public static function includeDependencies(Document|string $input, ?TypedOptions $options = null): array
    {
        return Engine::includeDependencies(is_string($input) ? $input : TypedTree::toInternal($input), $options ?? []);
    }

    /**
     * C2-N-037 to C2-N-041: where the region `$name` of an included file's source lies, as an include directive in
     * `$mode` (`carve` or `code`) selects it.
     *
     * @return array{ok: true, start: int, end: int}|array{ok: false, rule: 'include-region-invalid'}
     */
    public static function selectIncludeRegion(string $source, string $name, string $mode): array
    {
        return Engine::selectIncludeRegion($source, $name, $mode);
    }

    /**
     * C2-W-001: the canonical source of a tree; throws `CarveWriteError` when the tree holds what no source spells.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<string, mixed>|null $layout Sidecar facts by path (C2-L-046); null writes the defaults (C2-L-015).
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function write(Document $tree, ?array $layout = null, ?TypedOptions $options = null): string
    {
        return Engine::write((new ReadonlyInput())->tree($tree), $layout, $options ?? []);
    }

    /**
     * `write()` with the writer losses as diagnostics instead of a `CarveWriteError` (C2-W-134).
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<string, mixed>|null $layout
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function writeWithDiagnostics(Document $tree, ?array $layout = null, ?TypedOptions $options = null): WriteResult
    {
        return Engine::writeWithDiagnostics((new ReadonlyInput())->tree($tree), $layout, $options ?? []);
    }

    /**
     * C2-W-100: parse and write again.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<string, mixed>|null $layout
     */
    public static function format(string $source, ?TypedOptions $options = null, ?array $layout = null): string
    {
        return Engine::format($source, $options ?? [], $layout);
    }

    /**
     * `format()` with the writer losses as diagnostics (C2-W-134).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<string, mixed>|null $layout
     */
    public static function formatWithDiagnostics(string $source, ?TypedOptions $options = null, ?array $layout = null): WriteResult
    {
        return Engine::formatWithDiagnostics($source, $options ?? [], $layout);
    }

    /**
     * C2-T-041: the line and column of C2-T-019 for a range that starts at the UTF-8 byte offset `$offset` of `$source`.
     *
     * @return array{line: int, column: int}
     */
    public static function positionOf(string $source, int $offset): array
    {
        return Engine::positionOf($source, $offset);
    }

    /**
     * The version of this package as Composer installed it, or null outside a Composer install.
     */
    public static function version(): ?string
    {
        return Engine::version();
    }

    /**
     * The id `headingIds` generates for a heading with the plain text `$text` (C2-H-022, C2-H-143 to C2-H-148), or null
     * under `off`. Each call stands alone: no `-2` suffix of a repeated id (C2-H-024).
     */
    public static function headingId(string $text, HeadingIds $mode = HeadingIds::KeepCase): ?string
    {
        return Engine::headingId($text, ['headingIds' => $mode->value]);
    }

    /**
     * The fingerprint of a source: `sha256:` and the SHA-256 of its bytes.
     */
    public static function sourceFingerprint(string $source): string
    {
        return Engine::sourceFingerprint($source);
    }

    /**
     * The fingerprint of a tree: `sha256:` and the SHA-256 of `encodeTree($tree)`.
     */
    public static function treeFingerprint(Document $tree): string
    {
        return Engine::treeFingerprint(TypedSources::internal($tree));
    }

    /**
     * The JSON Patch (RFC 6902) that turns the encoded tree `$a` into the encoded tree `$b`, with RFC 6901 paths.
     * Object values are `stdClass`, as `json_decode()` gives them.
     *
     * @return array<array<string, mixed>>
     */
    public static function diffTree(Document $a, Document $b): array
    {
        return Engine::diffTree(TypedSources::internal($a), TypedSources::internal($b));
    }

    /**
     * Applies a JSON Patch to the encoded tree and decodes the result; `$tree` is not changed.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<array<string, mixed>|\stdClass> $patch The operations, as arrays or `stdClass` objects.
     * @param string|null $fingerprint The `treeFingerprint` of the tree the patch was made against.
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`, as for `decodeTree()`.
     */
    public static function applyPatch(
        Document $tree,
        array $patch,
        ?string $fingerprint = null,
        ?TypedOptions $options = null,
    ): Document {
        $treeOptions = self::treeOptions($options, null);
        if ($fingerprint !== null) {
            $treeOptions['fingerprint'] = $fingerprint;
        }

        return TypedTree::fromInternal(Engine::applyPatch(TypedSources::internal($tree), $patch, $treeOptions), null);
    }

    /**
     * C2-A-012: the bare tree as JSON.
     */
    public static function encodeTree(Document $tree): string
    {
        return Engine::encodeTree(TypedSources::internal($tree));
    }

    /**
     * C2-A-012, C2-A-013: the tree in its envelope, for a storage or process boundary.
     */
    public static function encodeEnvelope(Document $tree): string
    {
        return Engine::encodeEnvelope(TypedSources::internal($tree));
    }

    /**
     * C2-A-188: reads the JSON of a 2.0 tree or envelope.
     *
     * @param string $json
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`.
     * @param array<mixed>|null $annotations The annotation-range sidecar (C2-T-005).
     */
    public static function decodeTree(string $json, ?TypedOptions $options = null, ?array $annotations = null): Document
    {
        return TypedTree::fromInternal(Engine::decodeTree($json, self::treeOptions($options, $annotations)), null);
    }

    /**
     * C2-A-176 to C2-A-180: migrate a stored 1.x or retired draft tree, given as JSON. The result has `document`,
     * `layout` and `diagnostics` keys; pass `json_encode($result['document'])` to `decodeTree()`.
     *
     * @param string $json
     * @param string|null $source The original source, for the source-layout record.
     *
     * @return array<string, mixed>
     */
    public static function migrateTree(string $json, ?string $source = null): array
    {
        return Engine::migrateTree($json, $source === null ? [] : ['source' => $source]);
    }

    /**
     * C2-A-188: returns when the tree passes the schema and the reader checks, and throws the refusal otherwise. A
     * string is the tree's JSON.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $tree
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`.
     * @param array<mixed>|null $annotations The annotation-range sidecar (C2-T-005).
     */
    public static function validateTree(Document|string $tree, ?TypedOptions $options = null, ?array $annotations = null): void
    {
        $treeOptions = self::treeOptions($options, $annotations);
        if (is_string($tree)) {
            Engine::decodeTree($tree, $treeOptions);

            return;
        }
        Engine::validateTree(TypedTree::toInternal($tree), $treeOptions);
    }

    /**
     * C2-H-143: the plain text of a node or a node list, the text `RenderHost::$plainText` gives a renderer. A block
     * node gives the plain text of its children.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    public static function plainText(TypedNode|array $nodes): string
    {
        $list = $nodes instanceof TypedNode ? [$nodes] : $nodes;

        return Engine::plainText(array_map(static fn (TypedNode $node): Node => TypedTree::toInternal($node), $list));
    }

    /**
     * The cell grid of a table with its spans filled in, for an output that cannot express rowspan and colspan: per row
     * in order (head, body, foot), the row, its group and, per column, the cell that occupies the slot. A spanning cell
     * fills every slot it covers and a slot no cell reaches is null.
     *
     * @throws \MarkupCarve\Carve\OptionError For a node that is not a table.
     *
     * @return array<int, array{
     *     row: \MarkupCarve\Carve\Ast\Generated\TableRow,
     *     group: \MarkupCarve\Carve\Ast\Node,
     *     cells: array<int, \MarkupCarve\Carve\Ast\Generated\TableCell|null>,
     * }>
     */
    public static function tableGrid(TypedNode $table): array
    {
        if (!$table instanceof Table) {
            throw new OptionError('tableGrid: not a table node but ' . $table->type()->value);
        }
        $internal = TypedTree::toInternal($table);
        /** @var \SplObjectStorage<\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Ast\Node> $typed */
        $typed = new SplObjectStorage();
        self::pair($internal, $table, $typed);
        $grid = [];
        foreach (Engine::tableGrid($internal) as $row) {
            $grid[] = [
                'row' => $typed[$row['row']],
                'group' => $typed[$row['group']],
                'cells' => array_map(static fn (?Node $cell): ?TypedNode => $cell === null ? null : $typed[$cell], $row['cells']),
            ];
        }

        /** @var array<int, array{row: \MarkupCarve\Carve\Ast\Generated\TableRow, group: \MarkupCarve\Carve\Ast\Node, cells: array<int, \MarkupCarve\Carve\Ast\Generated\TableCell|null>}> $grid */
        return $grid;
    }

    /**
     * The code fence of `$marker` (three at least) longer than every run of it opening a line of `$content`.
     */
    public static function safeCodeFence(string $content, string $marker = '`'): string
    {
        return Engine::safeCodeFence($content, $marker);
    }

    /**
     * A writer registry with the `html` and `carve` targets and the exports `markdown`, `plain` and `ansi`.
     */
    public static function writers(): WriterRegistry
    {
        return Engine::writers();
    }

    /**
     * Writes a tree with the writer of `$target`, from `$registry` or from `writers()`.
     */
    public static function writeTo(string $target, Document $tree, ?TypedOptions $options = null, ?WriterRegistry $registry = null): string
    {
        return ($registry ?? self::writers())->write($target, $tree, $options);
    }

    private static function typedParse(string $source, ?TypedOptions $options, bool $positions): ParseResult
    {
        // The default options are read only here, so one engine form serves every call without options.
        $opts = $options === null
            ? self::$defaultParseOptions ??= TypedOptions::defaults()->toInternalFor(['parse', 'resolve'])
            : $options->toInternalFor(['parse', 'resolve']);
        if (
            $opts->extensions !== [] || $opts->includeResolver !== null || str_contains($source, "\0")
            || !mb_check_encoding($source, 'UTF-8')
        ) {
            $parsed = Engine::parseWithDiagnostics($source, $options ?? []);
            // Expanded includes are all the readonly renderer needs the engine parse for; it writes them itself.
            $readable = $opts->extensions === [] && !str_contains($source, "\0") && mb_check_encoding($source, 'UTF-8');

            return new ParseResult(
                TypedSources::typed($parsed->tree, $positions ? $source : null, $readable ? $opts->headingIds : null),
                $parsed->diagnostics,
                $parsed->suppressedDiagnostics,
            );
        }
        $gc = gc_enabled();
        gc_disable();
        try {
            $sink = new TypedTreeSink($source, $positions, $opts->headingIds);
            (new BlockParser($sink))->parse($source);
            $doc = $sink->root;
            assert($doc !== null);
            $entries = array_map(static fn (TypedDiagnostic $entry): Diagnostic => $entry->toPublic(), $sink->findings->finish($doc));
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
        [$entries, $suppressed] = Cap::apply($entries, $opts, false);
        TypedSources::remember($doc, $positions ? $source : null, $opts->headingIds);

        return new ParseResult($doc, $entries, $suppressed);
    }

    /**
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<mixed>|null $annotations
     *
     * @return array<string, mixed>
     */
    private static function treeOptions(?TypedOptions $options, ?array $annotations): array
    {
        $options?->assertFor(['tree']);
        $out = $options === null || $options->extensions === [] ? [] : ['extensions' => $options->extensions];
        if ($annotations !== null) {
            $out['annotations'] = $annotations;
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $internal
     * @param \MarkupCarve\Carve\Ast\Node $typed
     * @param \SplObjectStorage<\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Ast\Node> $map
     */
    private static function pair(Node $internal, TypedNode $typed, SplObjectStorage $map): void
    {
        $map[$internal] = $typed;
        $children = property_exists($typed, 'children') && is_array($typed->children) ? $typed->children : [];
        foreach ($internal->children ?? [] as $at => $child) {
            if (isset($children[$at]) && $children[$at] instanceof TypedNode) {
                self::pair($child, $children[$at], $map);
            }
        }
    }
}
