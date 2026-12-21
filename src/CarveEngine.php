<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\EditorSession;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\AnnotationRanges;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Merge\MergeResult;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Preservation\TablePreservationOptions;
use MarkupCarve\Carve\Preservation\TablePreservationOutput;
use MarkupCarve\Carve\Preservation\TablePreservationReport;
use MarkupCarve\Carve\Preservation\TableTarget;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch;
use MarkupCarve\Carve\SourcePatch\SourcePatchResult;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use MarkupCarve\Carve\Writer\WriteResult;
use function array_key_exists;

/**
 * An engine with reusable, validated options: every call of `Carve` (C2-T-005) that reads options, without the options
 * argument. The tree calls read only the engine's `extensions`.
 */
final readonly class CarveEngine
{
    private Options $options;

    public function __construct(?Options $options = null)
    {
        $this->options = $options ?? Options::defaults();
    }

    /**
     * @param string $source
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public function parse(string $source, bool $positions = true): Document
    {
        return Carve::parse($source, $this->options, $positions);
    }

    /**
     * @param string $source
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public function parseWithDiagnostics(string $source, bool $positions = true): ParseResult
    {
        return Carve::parseWithDiagnostics($source, $this->options, $positions);
    }

    public function render(Document|string $input, ?PhpRender $host = null): string
    {
        return Carve::render($input, $this->options, $host);
    }

    public function renderWithDiagnostics(Document|string $input, ?PhpRender $host = null): RenderResult
    {
        return Carve::renderWithDiagnostics($input, $this->options, $host);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The source-layout sidecar (C2-L-046).
     */
    public function write(Document $tree, ?Layout $layout = null): string
    {
        return Carve::write($tree, $this->options, $layout);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout The source-layout sidecar (C2-L-046).
     */
    public function writeWithDiagnostics(Document $tree, ?Layout $layout = null): WriteResult
    {
        return Carve::writeWithDiagnostics($tree, $this->options, $layout);
    }

    public function format(string $source, ?Layout $layout = null): string
    {
        return Carve::format($source, $this->options, $layout);
    }

    public function formatWithDiagnostics(string $source, ?Layout $layout = null): WriteResult
    {
        return Carve::formatWithDiagnostics($source, $this->options, $layout);
    }

    /**
     * The lint diagnostics in source order.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function lint(PreparedLint|string $source): array
    {
        return $source instanceof PreparedLint
            ? Carve::lint($source)
            : Carve::lint($source, $this->options);
    }

    /**
     * `lint()` with the number of include failures the cap held back (C2-T-024) beside the findings.
     */
    public function lintWithDiagnostics(PreparedLint|string $source): LintResult
    {
        $suppressed = 0;
        $diagnostics = Linter::lint($source, $source instanceof PreparedLint ? [] : $this->options, $suppressed);

        return new LintResult($diagnostics, $suppressed);
    }

    public function prepareLint(string $source): PreparedLint
    {
        return Carve::prepareLint($source, $this->options);
    }

    /**
     * C2-T-061 (staged): `Carve::smartTypographyTree()` with the engine's `extensions`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param string $locale Matched as C2-X-075.
     */
    public function smartTypographyTree(Document $document, string $locale = 'en'): Document
    {
        return Carve::smartTypographyTree($document, $locale, $this->treeOptions());
    }

    public function importDocument(string $input, ?PhpImport $host = null): ImportResult
    {
        return Carve::importDocument($input, $this->options, $host);
    }

    /**
     * @param string $source
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     */
    public function parseWithLayout(string $source, bool $positions = true): LayoutResult
    {
        return Carve::parseWithLayout($source, $this->options, $positions);
    }

    public function createEditorSession(string $source, ?Document $priorTree = null): EditorSession
    {
        return Carve::createEditorSession($source, $this->options, $priorTree);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     */
    public function renderWithDocumentTransforms(Document|string $input, array $transforms, ?PhpRender $host = null): RenderResult
    {
        return Carve::renderWithDocumentTransforms($input, $transforms, $this->options, $host);
    }

    public function renderView(Document|string $input, ?PhpRender $host = null): RenderView
    {
        return Carve::renderView($input, $this->options, $host);
    }

    public function renderDiff(Document $before, Document $after): string
    {
        return Carve::renderDiff($before, $after, $this->options);
    }

    /**
     * @return array<\MarkupCarve\Carve\Include\IncludeDependency>
     */
    public function includeDependencies(Document|string $input, bool $ranges = false): array
    {
        return Carve::includeDependencies($input, $this->options, $ranges);
    }

    public function mergeTree(Document $base, Document $ours, Document $theirs): MergeResult
    {
        return Carve::mergeTree($base, $ours, $theirs, $this->treeOptions());
    }

    public function createReversibleTreePatch(Document $before, Document $after): ReversibleTreePatch
    {
        return Carve::createReversibleTreePatch($before, $after, $this->treeOptions());
    }

    public function applyReversibleTreePatch(Document $tree, ReversibleTreePatch $patch, PatchDirection $direction): Document
    {
        return Carve::applyReversibleTreePatch($tree, $patch, $direction, $this->treeOptions());
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\TreeChange>
     */
    public function summarizeTreeChanges(Document $before, Document $after): array
    {
        return Carve::summarizeTreeChanges($before, $after, $this->treeOptions());
    }

    public function createSourcePatch(SourceSnapshot $snapshot, Document $targetTree): SourcePatchResult
    {
        return Carve::createSourcePatch($snapshot, $targetTree, $this->treeOptions());
    }

    public function formatSourcePatch(string $source): SourcePatchResult
    {
        return Carve::formatSourcePatch($source, $this->formatPatchOptions());
    }

    /**
     * The engine's options are those of the target renderer.
     */
    public function assessTablePreservation(
        Document $tree,
        TableTarget $target,
        ?TablePreservationOptions $run = null,
    ): TablePreservationReport {
        return Carve::assessTablePreservation($tree, $target, $this->options, $run);
    }

    public function renderWithTablePreservation(
        Document|string $sourceOrTree,
        TableTarget $target,
        ?TablePreservationOptions $run = null,
    ): TablePreservationOutput {
        return Carve::renderWithTablePreservation($sourceOrTree, $target, $this->options, $run);
    }

    public function writeTo(string $target, Document $tree, ?WriterRegistry $registry = null): string
    {
        return Carve::writeTo($target, $tree, $this->options, $registry);
    }

    public function decodeTree(string $json, ?AnnotationRanges $annotations = null): Document
    {
        return Carve::decodeTree($json, $this->treeOptions(), $annotations);
    }

    public function validateTree(Document|string $tree, ?AnnotationRanges $annotations = null): void
    {
        Carve::validateTree($tree, $this->treeOptions(), $annotations);
    }

    /**
     * The engine's `extensions` alone, for the tree calls that refuse every other option.
     */
    private function treeOptions(): ?Options
    {
        return $this->selected('extensions') ? new Options(extensions: $this->options->extensions) : null;
    }

    /**
     * The engine's `alignTables`, `normalize` and `extensions`, the options `formatSourcePatch()` reads.
     */
    private function formatPatchOptions(): Options
    {
        return new Options(
            alignTables: $this->selected('alignTables') ? $this->options->alignTables : OptionDefault::Unset,
            extensions: $this->selected('extensions') ? $this->options->extensions : OptionDefault::Unset,
            normalize: $this->selected('normalize') ? $this->options->normalize : OptionDefault::Unset,
        );
    }

    private function selected(string $name): bool
    {
        return array_key_exists($name, (new OptionsConverter($this->options))->toSelectedArray());
    }
}
