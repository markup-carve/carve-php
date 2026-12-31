<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use Closure;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use stdClass;

/**
 * C2-T-063: combine two semantic revisions of a common 2.0 tree, without changing the inputs.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class TreeMerge
{
    private readonly JsonValue $json;

    private readonly SemanticTree $semantic;

    public function __construct(private readonly ?GitWraps $wraps = null)
    {
        $this->json = new JsonValue();
        $this->semantic = new SemanticTree($this->json, wraps: $wraps);
    }

    /**
     * @param string $base The encoded base tree.
     * @param string $ours
     * @param string $theirs
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $read The tree reader for the merged JSON.
     *
     * @throws \MarkupCarve\Carve\Merge\CarveMergeError
     */
    public function merge(string $base, string $ours, string $theirs, Closure $read): MergeResult
    {
        $planner = new MergePlanner($this->json, $this->semantic, $this->wraps);
        $merged = $planner->mergeValue($this->semantic($base), $this->semantic($ours), $this->semantic($theirs), '');
        if ($planner->conflicts !== []) {
            return new MergeResult(null, $planner->conflicts);
        }
        if ($merged === Absent::Value) {
            throw new CarveMergeError('the merged root was removed');
        }
        try {
            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
            $tree = $read((string)(new TreeNumbers())->shortest(json_encode($merged, $flags, DeepJson::DEPTH)));
        } catch (CarveTreeError $e) {
            return new MergeResult(null, [new MergeConflict($e->path, ConflictReason::ResultInvalid)]);
        }

        return new MergeResult($tree);
    }

    /**
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function semantic(string $json): stdClass|array|string|float|int|bool|null
    {
        return $this->semantic->of($this->json->decode($json), true);
    }
}
