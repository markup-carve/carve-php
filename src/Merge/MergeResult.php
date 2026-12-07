<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use stdClass;

/**
 * The result of `Carve::mergeTree()` (C2-T-063): a merged tree without positions, or the conflicts and no tree.
 */
final class MergeResult implements JsonSerializable
{
    public readonly MergeStatus $status;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $tree The merged tree, or null when the merge conflicted.
     * @param array<\MarkupCarve\Carve\Merge\MergeConflict> $conflicts
     */
    public function __construct(
        public readonly ?Document $tree,
        public readonly array $conflicts = [],
    ) {
        $this->status = $tree === null ? MergeStatus::Conflicted : MergeStatus::Merged;
    }

    /**
     * @return array{status: string, tree: \stdClass|null, conflicts: array<\MarkupCarve\Carve\Merge\MergeConflict>}
     */
    public function jsonSerialize(): array
    {
        $tree = $this->tree === null ? null : json_decode(Carve::encodeTree($this->tree), false, 100000, JSON_THROW_ON_ERROR);
        $tree = $tree instanceof stdClass ? $tree : null;

        return ['status' => $this->status->value, 'tree' => $tree, 'conflicts' => $this->conflicts];
    }
}
