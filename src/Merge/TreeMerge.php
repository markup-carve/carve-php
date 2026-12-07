<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use Closure;
use MarkupCarve\Carve\Json\TreeError;
use stdClass;

/**
 * C2-T-063: combine two semantic revisions of a common 2.0 tree, without changing the inputs.
 *
 * @internal
 */
final class TreeMerge
{
    /**
     * @param string $base The encoded base tree.
     * @param string $ours
     * @param string $theirs
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Generated\Document $read The tree reader for the merged JSON.
     *
     * @throws \MarkupCarve\Carve\Merge\MergeError
     */
    public static function merge(string $base, string $ours, string $theirs, Closure $read): MergeResult
    {
        $planner = new MergePlanner();
        $merged = $planner->mergeValue(self::semantic($base), self::semantic($ours), self::semantic($theirs), '');
        if ($planner->conflicts !== []) {
            return MergeResult::conflicted($planner->conflicts);
        }
        if ($merged === Absent::Value) {
            throw new MergeError('the merged root was removed');
        }
        try {
            $tree = $read((string)json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        } catch (TreeError $e) {
            return MergeResult::conflicted([new MergeConflict($e->pointer, ConflictReason::ResultInvalid)]);
        }

        return MergeResult::merged($tree);
    }

    /**
     * @return \stdClass|array<mixed>|string|float|int|bool|null
     */
    private static function semantic(string $json): stdClass|array|string|float|int|bool|null
    {
        return SemanticTree::of(JsonValue::item(json_decode($json, false, 100000, JSON_THROW_ON_ERROR)), true);
    }
}
