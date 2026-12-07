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
        public int $startByte,
        public int $endByte,
    ) {
    }

    /**
     * @return array{role: string, startByte: int, endByte: int}
     */
    public function jsonSerialize(): array
    {
        return ['role' => $this->role->value, 'startByte' => $this->startByte, 'endByte' => $this->endByte];
    }
}
