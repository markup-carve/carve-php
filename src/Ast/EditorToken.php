<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use JsonSerializable;

/**
 * One syntax token of a mapped node: its role and its byte range in the snapshot's source.
 */
final readonly class EditorToken implements JsonSerializable
{
    public function __construct(
        public EditorTokenRole $role,
        public int $startOffset,
        public int $endOffset,
    ) {
    }

    /**
     * @return array{role: string, startOffset: int, endOffset: int}
     */
    public function jsonSerialize(): array
    {
        return ['role' => $this->role->value, 'startOffset' => $this->startOffset, 'endOffset' => $this->endOffset];
    }
}
