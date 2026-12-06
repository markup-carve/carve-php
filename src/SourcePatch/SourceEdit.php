<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * One byte range `[startByte, endByte)` of a UTF-8 source and its replacement text (C2-T-068).
 */
final class SourceEdit implements JsonSerializable
{
    public function __construct(
        public readonly int $startByte,
        public readonly int $endByte,
        public readonly string $replacement,
    ) {
    }

    /**
     * @return array{startByte: int, endByte: int, replacement: string}
     */
    public function jsonSerialize(): array
    {
        return ['startByte' => $this->startByte, 'endByte' => $this->endByte, 'replacement' => $this->replacement];
    }
}
