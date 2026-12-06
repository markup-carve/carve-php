<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use JsonSerializable;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Node;

/**
 * The result of `Carve::mergeTree()` (C2-T-063): a merged tree without positions, or the conflicts and no tree.
 */
final class MergeResult implements JsonSerializable
{
    /**
     * @param \MarkupCarve\Carve\Merge\MergeStatus $status
     * @param \MarkupCarve\Carve\Node|null $tree
     * @param array<\MarkupCarve\Carve\Merge\MergeConflict> $conflicts
     */
    private function __construct(
        public readonly MergeStatus $status,
        public readonly ?Node $tree,
        public readonly array $conflicts,
    ) {
    }

    public static function merged(Node $tree): self
    {
        return new self(MergeStatus::Merged, $tree, []);
    }

    /**
     * @param array<\MarkupCarve\Carve\Merge\MergeConflict> $conflicts
     */
    public static function conflicted(array $conflicts): self
    {
        return new self(MergeStatus::Conflicted, null, $conflicts);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $tree = $this->tree === null ? null : json_decode(Carve::encodeTree($this->tree), false, 100000, JSON_THROW_ON_ERROR);

        return ['status' => $this->status->value, 'tree' => $tree, 'conflicts' => $this->conflicts];
    }
}
