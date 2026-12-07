<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;

/**
 * The result of `Carve::mergeTree()` (C2-T-063): a merged tree without positions, or the conflicts and no tree.
 */
final class MergeResult implements JsonSerializable
{
    /**
     * @param \MarkupCarve\Carve\Merge\MergeStatus $status
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $tree
     * @param array<\MarkupCarve\Carve\Merge\MergeConflict> $conflicts
     */
    private function __construct(
        public readonly MergeStatus $status,
        public readonly ?Document $tree,
        public readonly array $conflicts,
    ) {
    }

    public static function merged(Document $tree): self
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
