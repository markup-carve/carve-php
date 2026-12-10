<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use JsonSerializable;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * One semantic change between two trees (C2-T-073). `path` points into the later tree, or into the earlier tree for a
 * removal; `field` names the changed schema field of a `changed` record.
 */
final readonly class TreeChange implements JsonSerializable
{
    public function __construct(
        public TreeChangeKind $kind,
        public string $path,
        public ?NodeType $nodeType = null,
        public ?string $beforePath = null,
        public ?string $afterPath = null,
        public ?string $field = null,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return array_filter([
            'kind' => $this->kind->value,
            'path' => $this->path,
            'nodeType' => $this->nodeType?->value,
            'beforePath' => $this->beforePath,
            'afterPath' => $this->afterPath,
            'field' => $this->field,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
