<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * One byte range `[startOffset, endOffset)` of a UTF-8 source and its replacement text (C2-T-068).
 */
final class SourceEdit implements JsonSerializable
{
    public function __construct(
        public readonly int $startOffset,
        public readonly int $endOffset,
        public readonly string $replacement,
    ) {
    }

    /**
     * @return array{startOffset: int, endOffset: int, replacement: string}
     */
    public function jsonSerialize(): array
    {
        return ['startOffset' => $this->startOffset, 'endOffset' => $this->endOffset, 'replacement' => $this->replacement];
    }
}
