<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreePatch;
use MarkupCarve\Carve\Layout\CarveLayoutError;
use MarkupCarve\Carve\Layout\LayoutErrorReason;
use MarkupCarve\Carve\Layout\SidecarReader;
use MarkupCarve\Carve\Layout\TreeSlots;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Merge\JsonValue;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-T-066, C2-T-067, C2-T-069: plan a source patch only after the whole candidate reads back as the target.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class SourcePatcher
{
    public function __construct(
        private readonly Utf8Units $units = new Utf8Units(),
        private readonly TreeIdentity $identity = new TreeIdentity(),
        private readonly PatchApplier $applier = new PatchApplier(),
        private readonly JsonValue $json = new JsonValue(),
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourceSnapshot $snapshot
     * @param \MarkupCarve\Carve\Ast\Node\Document $target
     * @param \MarkupCarve\Carve\Options $options `extensions` only.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public function create(SourceSnapshot $snapshot, Document $target, Options $options): SourcePatchResult
    {
        $parsed = $this->checkSnapshot($snapshot, $options);
        Carve::validateTree($target, $options);
        $base = $this->encoded($snapshot->tree);
        $targetTree = $this->encoded($target);
        if (TreeEquality::equal($base, $targetTree)) {
            return $this->ready($this->patch($snapshot->source, $target, []));
        }
        $planner = new SourcePlanner($snapshot->source, $base, $targetTree, $target, $parsed, $options, $this->identity, $this->units);
        do {
            try {
                $edits = $planner->edits();
            } catch (CarveWriteError $e) {
                return $this->unresolved($e->diagnostics);
            }
            if ($edits === null) {
                return $this->refused('the changed blocks have no safe source islands');
            }
            $patch = $this->patch($snapshot->source, $target, $edits);
            $applied = $this->applier->apply($snapshot->source, $patch);
            $readback = Carve::parseWithLayout($applied, $options);
            $actual = $this->identity->carried($base, $this->encoded($readback->tree));
            if (TreeEquality::equal($actual, $targetTree)) {
                return $this->ready($patch);
            }
        } while ($planner->retry($actual, $readback->layout));

        return $this->refused('source edit does not read back as the target tree');
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Options $options `alignTables`, `normalize` and `extensions`.
     */
    public function format(string $source, Options $options): SourcePatchResult
    {
        try {
            $formatted = Carve::formatWithDiagnostics($source, $options);
        } catch (CarveWriteError $e) {
            return $this->unresolved($e->diagnostics);
        }
        if (Writer::refusing($formatted->diagnostics) !== []) {
            return $this->unresolved($formatted->diagnostics);
        }
        $parseOptions = new Options(extensions: $options->extensions);
        $target = Carve::parseWithLayout($formatted->source, $parseOptions)->tree;
        if (mb_check_encoding($source, 'UTF-8')) {
            $edits = (new LineEdits($source, $formatted->source, $this->units))->edits();
        } else {
            $edit = $this->units->narrow($source, $formatted->source, 0);
            $edits = $edit === null ? [] : [$edit];
        }

        return $this->ready($this->patch($source, $target, $edits), $formatted->diagnostics);
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $target
     * @param array<\MarkupCarve\Carve\SourcePatch\SourceEdit> $edits
     */
    private function patch(string $source, Document $target, array $edits): SourcePatch
    {
        return new SourcePatch(2, TreePatch::fingerprint($source), strlen($source), Carve::treeFingerprint($target), $edits);
    }

    /**
     * @return array<array-key, Json>
     */
    private function encoded(Document $tree): array
    {
        $decoded = DeepJson::decode(Carve::encodeTree($tree), true);

        return $this->json->isJson($decoded) && is_array($decoded) ? $decoded : [];
    }

    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourceSnapshot $snapshot
     * @param \MarkupCarve\Carve\Options $options
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function checkSnapshot(SourceSnapshot $snapshot, Options $options): LayoutResult
    {
        Carve::validateTree($snapshot->tree, $options);
        $tree = $this->encoded($snapshot->tree);
        $layout = $snapshot->layout->jsonSerialize();
        $json = (string)json_encode($snapshot->layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        (new SidecarReader(new TreeSlots($snapshot->tree)))->json($json);
        if ($snapshot->layout->bytes() !== $snapshot->source) {
            throw new CarveLayoutError('/source', LayoutErrorReason::TreeMismatch, 'does not describe the snapshot source');
        }
        $parsed = Carve::parseWithLayout($snapshot->source, $options);
        $sameTree = TreeEquality::equal($this->encoded($parsed->tree), $this->identity->free($tree));
        if (!$sameTree || $parsed->layout->jsonSerialize() !== $layout) {
            throw new CarveLayoutError('', LayoutErrorReason::TreeMismatch, 'does not describe the snapshot tree and source');
        }

        return $parsed;
    }

    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatch $patch
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private function ready(SourcePatch $patch, array $diagnostics = []): SourcePatchResult
    {
        return new SourcePatchResult(SourcePatchStatus::Ready, $patch, $this->converted($diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private function unresolved(array $diagnostics): SourcePatchResult
    {
        return new SourcePatchResult(SourcePatchStatus::Unresolved, null, $this->converted($diagnostics));
    }

    private function refused(string $message): SourcePatchResult
    {
        return new SourcePatchResult(
            SourcePatchStatus::Unresolved,
            null,
            [new SourcePatchDiagnostic(new RecordCode(DiagnosticCode::WriterRefused), '', $message)],
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic>
     */
    private function converted(array $diagnostics): array
    {
        return array_map($this->diagnostic(...), array_values($diagnostics));
    }

    private function diagnostic(Diagnostic $entry): SourcePatchDiagnostic
    {
        return new SourcePatchDiagnostic(
            $entry->code,
            $entry->path ?? '',
            $entry->message,
            $entry->range,
        );
    }
}
