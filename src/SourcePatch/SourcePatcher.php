<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Import\ReferenceForms;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreePatch;
use MarkupCarve\Carve\Layout\LayoutError;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-T-066, C2-T-067, C2-T-069: plan a source patch only after the whole candidate reads back as the target.
 *
 * @internal
 */
final class SourcePatcher
{
    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourceSnapshot $snapshot
     * @param \MarkupCarve\Carve\Ast\Generated\Document $target
     * @param \MarkupCarve\Carve\Generated\Options $options `extensions` only.
     *
     * @throws \MarkupCarve\Carve\Layout\LayoutError
     * @throws \MarkupCarve\Carve\Json\TreeError
     */
    public static function create(SourceSnapshot $snapshot, Document $target, Options $options): SourcePatchResult
    {
        self::checkSnapshot($snapshot, $options);
        Carve::validateTree($target, $options);
        $base = self::encoded($snapshot->tree);
        $targetTree = self::encoded($target);
        if (TreeEquality::equal($base, $targetTree)) {
            return SourcePatchResult::ready(self::patch($snapshot->source, $target, []));
        }
        try {
            $edits = (new SourcePlanner($snapshot->source, $base, $targetTree, $snapshot->layout, $options))->edits();
        } catch (CarveWriteError $e) {
            return SourcePatchResult::unresolved($e->diagnostics);
        }
        if ($edits === null) {
            return SourcePatchResult::refused('the changed blocks have no safe source islands');
        }
        $patch = self::patch($snapshot->source, $target, $edits);
        $applied = PatchApplier::apply($snapshot->source, $patch);
        $readback = self::encoded(Carve::parseWithLayout($applied, $options)->tree);
        if (!TreeEquality::equal(TreeIdentity::carried($base, $readback), $targetTree)) {
            return SourcePatchResult::refused('source edit does not read back as the target tree');
        }

        return SourcePatchResult::ready($patch);
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options $options `alignTables`, `normalize` and `extensions`.
     */
    public static function format(string $source, Options $options): SourcePatchResult
    {
        try {
            $formatted = Carve::formatWithDiagnostics($source, $options);
        } catch (CarveWriteError $e) {
            return SourcePatchResult::unresolved($e->diagnostics);
        }
        if (Writer::refusing($formatted->diagnostics) !== []) {
            return SourcePatchResult::unresolved($formatted->diagnostics);
        }
        $parseOptions = new Options(extensions: $options->extensions);
        $target = Carve::parseWithLayout($formatted->source, $parseOptions)->tree;
        if (mb_check_encoding($source, 'UTF-8')) {
            $edits = LineEdits::between($source, $formatted->source);
        } else {
            $edit = Utf8Units::narrow($source, $formatted->source, 0);
            $edits = $edit === null ? [] : [$edit];
        }

        return SourcePatchResult::ready(self::patch($source, $target, $edits), $formatted->diagnostics);
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document $target
     * @param array<\MarkupCarve\Carve\SourcePatch\SourceEdit> $edits
     */
    private static function patch(string $source, Document $target, array $edits): SourcePatch
    {
        return new SourcePatch(2, TreePatch::fingerprint($source), strlen($source), Carve::treeFingerprint($target), $edits);
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(Document $tree): array
    {
        $decoded = json_decode(Carve::encodeTree($tree), true, 100000, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? ReferenceForms::checkedBlocks([$decoded])[0] : [];
    }

    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourceSnapshot $snapshot
     * @param \MarkupCarve\Carve\Generated\Options $options
     *
     * @throws \MarkupCarve\Carve\Layout\LayoutError
     */
    private static function checkSnapshot(SourceSnapshot $snapshot, Options $options): void
    {
        Carve::validateTree($snapshot->tree, $options);
        $tree = self::encoded($snapshot->tree);
        Carve::validateLayout((string)json_encode($snapshot->layout, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $snapshot->tree);
        $layout = $snapshot->layout;
        $expected = ($layout['encoding'] ?? null) === 'base64' ? base64_encode($snapshot->source) : $snapshot->source;
        if (($layout['source'] ?? null) !== $expected) {
            throw new LayoutError('does not describe the snapshot source', '/source');
        }
        $parsed = Carve::parseWithLayout($snapshot->source, $options);
        if (!TreeEquality::equal(self::encoded($parsed->tree), TreeIdentity::free($tree)) || $parsed->layout !== $layout) {
            throw new LayoutError('does not describe the snapshot tree and source', '');
        }
    }
}
