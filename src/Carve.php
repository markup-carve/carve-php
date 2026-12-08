<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\EditorSession;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\TypedClaimFallback;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\ReadonlyDiff;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\ReadonlyRenderView;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Html\Typed\RegisteredTransforms;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Include\IncludeRegion;
use MarkupCarve\Carve\Include\RegionMode;
use MarkupCarve\Carve\Include\Selection;
use MarkupCarve\Carve\Include\TypedDependencies;
use MarkupCarve\Carve\Include\TypedIncludeFallback;
use MarkupCarve\Carve\Json\Envelope;
use MarkupCarve\Carve\Json\MigrationResult;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeMigration;
use MarkupCarve\Carve\Json\TreePatch;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\Layout\TreeSlots;
use MarkupCarve\Carve\Merge\MergeResult;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Preservation\TablePreservationOptions;
use MarkupCarve\Carve\Preservation\TablePreservationOutput;
use MarkupCarve\Carve\Preservation\TablePreservationReport;
use MarkupCarve\Carve\Preservation\TableTarget;
use MarkupCarve\Carve\Resolve\TypedPlainText;
use MarkupCarve\Carve\Resolve\TypedTableGrid;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch;
use MarkupCarve\Carve\SourcePatch\PatchApplier;
use MarkupCarve\Carve\SourcePatch\SourcePatch;
use MarkupCarve\Carve\SourcePatch\SourcePatcher;
use MarkupCarve\Carve\SourcePatch\SourcePatchResult;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;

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
        $parse = new TypedParse($options === null
            ? self::$defaultParseOptions ??= TypedOptions::defaults()->toInternalFor(['parse', 'resolve'])
            : $options->toInternalFor(['parse', 'resolve']));
        if ($positions && $parse->takesLayout($source)) {
            return $parse->withLayout($source);
        }
        $parsed = Engine::parseWithLayout($source, $options ?? []);

        return new LayoutResult(
            TypedSources::typed($parsed->tree, $positions ? $source : null),
            (new LayoutDecoder())->layout($parsed->layout),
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
     */
    public static function validateLayout(string $json, ?Document $tree = null): Layout
    {
        return (new LayoutDecoder())->layout(LayoutReader::read($json, $tree === null ? null : new TreeSlots($tree)));
    }

    /**
     * Carve source to HTML; `render()` takes a tree as well.
     */
    public static function toHtml(string $source, ?TypedOptions $options = null, ?PhpRender $host = null): string
    {
        if ((new RegisteredTransforms())->apply($options)) {
            return (new RegisteredTransforms())->html($source, $options, $host);
        }

        $readonly = new ReadonlyHtml();
        $html = $readonly->ofSource($source, $options, false, $host)?->html;
        if ($html !== null) {
            return $html;
        }
        ClaimReplay::$pending = $readonly->claimReplay();
        try {
            return Engine::toHtml($source, $options ?? [], $host);
        } finally {
            ClaimReplay::$pending = null;
        }
    }

    /**
     * C2-T-005 `render`: the HTML of Carve source or of a tree of `parse()` or `decodeTree()`. A tree is validated
     * (C2-A-188) and resolved again with the render options on a copy.
     */
    public static function render(Document|string $input, ?TypedOptions $options = null, ?PhpRender $host = null): string
    {
        if ((new RegisteredTransforms())->apply($options)) {
            return (new RegisteredTransforms())->html($input, $options, $host);
        }
        $readonly = new ReadonlyHtml();
        $html = $input instanceof Document
            ? $readonly->html($input, $options, $host)
            : $readonly->ofSource($input, $options, false, $host)?->html;
        if ($html !== null) {
            return $html;
        }
        ClaimReplay::$pending = $readonly->claimReplay();
        try {
            return Engine::render(TypedSources::input($input), $options ?? [], $host);
        } finally {
            ClaimReplay::$pending = null;
        }
    }

    /**
     * Render, with the entries of the parse and the render-loss channels (C2-A-173). A tree has no parse entries.
     */
    public static function renderWithDiagnostics(
        Document|string $input,
        ?TypedOptions $options = null,
        ?PhpRender $host = null,
    ): RenderResult {
        if ((new RegisteredTransforms())->apply($options)) {
            return (new RegisteredTransforms())->result($input, $options, $host);
        }
        if (is_string($input)) {
            $readonly = new ReadonlyHtml();
            $result = $readonly->ofSource($input, $options, true, $host);
            if ($result !== null) {
                return $result;
            }
            ClaimReplay::$pending = $readonly->claimReplay();
            try {
                return Engine::renderWithDiagnostics($input, $options ?? [], $host);
            } finally {
                ClaimReplay::$pending = null;
            }
        }

        return (new ReadonlyHtml())->result($input, $options, $host)
            ?? Engine::renderWithDiagnostics(TypedSources::input($input), $options ?? [], $host);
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
        $readonly = new ReadonlyTransforms();
        $result = $readonly->of($input, $transforms, $options, $host);
        if ($result !== null) {
            return $result;
        }
        $replayed = $readonly->replayed();

        return Engine::renderWithDocumentTransforms(
            TypedSources::input($input),
            $replayed ?? $transforms,
            $options ?? [],
            $host,
            $replayed === null,
        );
    }

    /**
     * C2-T-054: the resolved render tree before document transforms or HTML.
     */
    public static function renderView(Document|string $input, ?TypedOptions $options = null, ?PhpRender $host = null): RenderView
    {
        $json = $input instanceof Document
            ? (new ReadonlyRenderView())->of($input, $options, $host)
            : (new ReadonlyRenderView())->ofSource($input, $options, $host);
        if ($json !== null) {
            return new RenderView($json);
        }
        $view = Engine::renderView(TypedSources::input($input), $options ?? [], $host);

        return new RenderView(TreeEncoder::renderViewJson($view, is_string($input) ? $input : TypedSources::origin($input)?->source));
    }

    /**
     * C2-H-219: render the change between two document trees as an HTML fragment.
     */
    public static function renderDiff(Document $before, Document $after, ?TypedOptions $options = null): string
    {
        return (new ReadonlyDiff())->of($before, $after, $options)
            ?? Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), $options?->toSelectedArray() ?? []);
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
        $sink(self::render($source, $options, $host));

        return 'complete';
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
        $opts = $options === null
            ? self::$defaultParseOptions ??= TypedOptions::defaults()->toInternalFor(['parse', 'resolve'])
            : $options->toInternalFor(['parse', 'resolve']);

        return (new TypedDependencies())->of(is_string($input) ? self::parse($input, $options, false) : $input, $opts->includeFile);
    }

    /**
     * C2-N-037 to C2-N-041: where the region `$name` of an included file's source lies, as an include directive in
     * `$mode` selects it; null where the region is invalid (`include-region-invalid`).
     */
    public static function selectIncludeRegion(string $source, string $name, RegionMode $mode): ?IncludeRegion
    {
        $range = Selection::regionLines($source, $name, $mode === RegionMode::Code);

        return $range === null ? null : new IncludeRegion($range[0], $range[1]);
    }

    /**
     * C2-W-001: the canonical source of a tree; throws `CarveWriteError` when the tree holds what no source spells.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The source-layout record; null writes the defaults (C2-L-015).
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function write(Document $tree, ?Layout $layout = null, ?TypedOptions $options = null): string
    {
        return Writer::write($tree, $layout, ($options ?? TypedOptions::defaults())->toFormatArray());
    }

    /**
     * `write()` with the writer losses as diagnostics instead of a `CarveWriteError` (C2-W-134).
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function writeWithDiagnostics(Document $tree, ?Layout $layout = null, ?TypedOptions $options = null): WriteResult
    {
        return Writer::writeWithDiagnostics($tree, $layout, ($options ?? TypedOptions::defaults())->toFormatArray());
    }

    /**
     * C2-W-100: parse and write again.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    public static function format(string $source, ?TypedOptions $options = null, ?Layout $layout = null): string
    {
        return Engine::format($source, $options ?? [], $layout);
    }

    /**
     * `format()` with the writer losses as diagnostics (C2-W-134).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    public static function formatWithDiagnostics(string $source, ?TypedOptions $options = null, ?Layout $layout = null): WriteResult
    {
        return Engine::formatWithDiagnostics($source, $options ?? [], $layout);
    }

    /**
     * C2-T-041: the line and column of C2-T-019 for a range that starts at the UTF-8 byte offset `$offset` of `$source`.
     */
    public static function positionOf(string $source, int $offset): SourcePosition
    {
        $position = Engine::positionOf($source, $offset);

        return new SourcePosition($position['line'], $position['column']);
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
        return TreePatch::fingerprint(self::encodeTree($tree));
    }

    /**
     * The JSON Patch (RFC 6902) that turns the encoded tree `$a` into the encoded tree `$b`, with RFC 6901 paths.
     * Object values are `stdClass`, as `json_decode()` gives them.
     *
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    public static function diffTree(Document $a, Document $b): array
    {
        return TreePatch::operations(self::encodeTree($a), self::encodeTree($b));
    }

    /**
     * Applies a JSON Patch to the encoded tree and decodes the result; `$tree` is not changed.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<\MarkupCarve\Carve\Json\PatchOperation|array<string, mixed>|\stdClass> $patch The operations, as
     *   `PatchOperation` objects, arrays or `stdClass` objects.
     * @param string|null $fingerprint The `treeFingerprint` of the tree the patch was made against.
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`, as for `decodeTree()`.
     */
    public static function applyPatch(
        Document $tree,
        array $patch,
        ?string $fingerprint = null,
        ?TypedOptions $options = null,
    ): Document {
        $reader = Engine::readerOptions(self::treeOptions($options, null));

        return TreePatch::apply(
            self::encodeTree($tree),
            $patch,
            $fingerprint,
            static fn (string $json): Document => TreeReader::document($json, $reader),
        );
    }

    /**
     * C2-T-063: merges two revisions of a common tree; the result holds a tree without positions, or the conflicts.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $base
     * @param \MarkupCarve\Carve\Ast\Generated\Document $ours
     * @param \MarkupCarve\Carve\Ast\Generated\Document $theirs
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`, as for `decodeTree()`.
     */
    public static function mergeTree(Document $base, Document $ours, Document $theirs, ?TypedOptions $options = null): MergeResult
    {
        return (new TreeChanges())->merge($base, $ours, $theirs, $options);
    }

    /**
     * C2-T-070: a version 2 patch with the forward and inverse operation lists and the fingerprints of both complete
     * trees; both replays are verified before it is returned. `$options`: `extensions`.
     */
    public static function createReversibleTreePatch(Document $before, Document $after, ?TypedOptions $options = null): ReversibleTreePatch
    {
        return (new TreeChanges())->patcher($options, $before, $after)->create($before, $after);
    }

    /**
     * C2-T-071, C2-T-072: replays one direction of a reversible patch. The input must have the endpoint fingerprint of
     * that direction and the result must have the other one. `$options`: `extensions`.
     */
    public static function applyReversibleTreePatch(
        Document $tree,
        ReversibleTreePatch $patch,
        PatchDirection $direction,
        ?TypedOptions $options = null,
    ): Document {
        return (new TreeChanges())->patcher($options, $tree)->apply($tree, $patch, $direction);
    }

    /**
     * C2-T-073: the semantic changes from `$before` to `$after` in later-tree document order. Positions alone give no
     * record; a move needs a shared node `id` or an unambiguous structural match. `$options`: `extensions`.
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\TreeChange>
     */
    public static function summarizeTreeChanges(Document $before, Document $after, ?TypedOptions $options = null): array
    {
        return (new TreeChanges())->summary($before, $after, $options);
    }

    /**
     * C2-T-066, C2-T-067: a version 2 patch from one `parseWithLayout()` snapshot to the target tree, or the diagnostics
     * that refused it. The patch reads back as the target; it is never partial. `$options`: `extensions`.
     */
    public static function createSourcePatch(
        SourceSnapshot $snapshot,
        Document $targetTree,
        ?TypedOptions $options = null,
    ): SourcePatchResult {
        return (new SourcePatcher())->create($snapshot, $targetTree, (new TreeChanges())->only($options, ['extensions']));
    }

    /**
     * C2-T-068: checks the fingerprint, byte count and edits of a version 2 patch, then applies every edit or none.
     */
    public static function applySourcePatch(string $source, SourcePatch $patch): string
    {
        return (new PatchApplier())->apply($source, $patch);
    }

    /**
     * C2-T-069: the exact output of `format()` as a source patch, or the writer losses. `$options`: `alignTables`,
     * `normalize` and `extensions`.
     */
    public static function formatSourcePatch(string $source, ?TypedOptions $options = null): SourcePatchResult
    {
        return (new SourcePatcher())->format($source, (new TreeChanges())->only($options, ['alignTables', 'normalize', 'extensions']));
    }

    /**
     * C2-T-074: which table fields `$target` loses; `$options` are those of the target renderer. The report keeps at
     * most `maxDiagnostics` findings and counts all of them.
     */
    public static function assessTablePreservation(
        Document $tree,
        TableTarget $target,
        ?TypedOptions $options = null,
        ?TablePreservationOptions $run = null,
    ): TablePreservationReport {
        return (new TreeChanges())->tablePreservation($target, $options, $run)->assess(TypedSources::internal($tree));
    }

    /**
     * C2-T-075: assesses the tree of the source, or the supplied tree, then renders the same input with the target
     * renderer; the output and diagnostics are those of `renderWithDiagnostics()` or the export.
     */
    public static function renderWithTablePreservation(
        Document|string $sourceOrTree,
        TableTarget $target,
        ?TypedOptions $options = null,
        ?TablePreservationOptions $run = null,
    ): TablePreservationOutput {
        return Engine::renderWithTablePreservation(
            TypedSources::input($sourceOrTree),
            (new TreeChanges())->tablePreservation($target, $options, $run),
        );
    }

    /**
     * C2-A-012: the bare tree as JSON.
     */
    public static function encodeTree(Document $tree): string
    {
        return TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($tree));
    }

    /**
     * C2-A-012, C2-A-013: the tree in its envelope, for a storage or process boundary.
     */
    public static function encodeEnvelope(Document $tree): string
    {
        return (new Envelope())->json((new ReadonlyInput(jsonObjects: true))->tree($tree));
    }

    /**
     * C2-A-188: reads the JSON of a 3.0 tree or envelope.
     *
     * @param string $json
     * @param \MarkupCarve\Carve\Generated\Options|null $options `extensions`.
     * @param array<mixed>|null $annotations The annotation-range sidecar (C2-T-005).
     */
    public static function decodeTree(string $json, ?TypedOptions $options = null, ?array $annotations = null): Document
    {
        return TreeReader::document($json, Engine::readerOptions(self::treeOptions($options, $annotations)));
    }

    /**
     * C2-A-176 to C2-A-180, C2-A-229, C2-A-230: migrate a stored 1.x, draft or 2.x tree, given as JSON; pass
     * `json_encode($result->document)` to `decodeTree()`.
     *
     * @param string $json
     * @param string|null $source The original source, for the source-layout record.
     */
    public static function migrateTree(string $json, ?string $source = null): MigrationResult
    {
        return (new TreeMigration())->migrate($json, $source === null ? [] : ['source' => $source]);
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
        if (is_string($tree)) {
            TreeReader::check($tree, Engine::readerOptions(self::treeOptions($options, $annotations)));

            return;
        }
        Engine::validateTree((new ReadonlyInput(jsonObjects: true))->tree($tree), self::treeOptions($options, $annotations));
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

        return (new TypedPlainText())->of($list);
    }

    /**
     * The cell grid of a table with its spans filled in, for an output that cannot express rowspan and colspan: per row
     * in order (head, body, foot), the row, its group and, per column, the cell that occupies the slot. A spanning cell
     * fills every slot it covers and a slot no cell reaches is null.
     *
     * @throws \MarkupCarve\Carve\OptionError For a node that is not a table.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\TableGridRow>
     */
    public static function tableGrid(TypedNode $table): array
    {
        if (!$table instanceof Table) {
            throw new OptionError('tableGrid: not a table node but ' . $table->type()->value);
        }

        return (new TypedTableGrid())->expand($table);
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
        $parse = new TypedParse($opts);
        $replay = null;
        if ($parse->takes($source) || $parse->takesClaimed($source)) {
            try {
                return $parse->parse($source, $positions);
            } catch (TypedClaimFallback $fallback) {
                // A claim the typed parse does not read yet: the engine parse below reads it, with the transform calls made.
                $replay = $fallback->replay;
            } catch (TypedIncludeFallback) {
                // An include the typed parse does not read yet: the engine parse below reads it.
            }
        }
        ClaimReplay::$pending = $replay;
        try {
            $parsed = Engine::parseWithDiagnostics($source, $options ?? []);
        } finally {
            ClaimReplay::$pending = null;
        }
        // Expanded includes are all the readonly renderer needs the engine parse for; it writes them itself.
        $readable = !str_contains($source, "\0") && mb_check_encoding($source, 'UTF-8');

        return new ParseResult(
            TypedSources::typed(
                $parsed->tree,
                $positions ? $source : null,
                $readable ? $opts->headingIds : null,
                // A definition reads `{$` and a use `{{`; a definition only an included file holds leaves its uses
                // to the engine path.
                str_contains($source, '{$') || str_contains($source, '{{'),
                $opts->extensions === [] ? null : array_keys($opts->rendered),
            ),
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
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
}
