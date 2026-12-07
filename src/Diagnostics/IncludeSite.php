<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * One include site of `Diagnostic::$includedBy` (C2-T-020): the file the include node is in, null for the top-level
 * document, and the node's byte range there (-1 when the node has none).
 */
final readonly class IncludeSite
{
    public function __construct(
        public ?string $file,
        public int $startOffset,
        public int $endOffset,
    ) {
    }

    /**
     * @return array{file?: string, range: array{startOffset: int, endOffset: int}}
     */
    public function toArray(): array
    {
        $range = ['startOffset' => $this->startOffset, 'endOffset' => $this->endOffset];

        return $this->file === null ? ['range' => $range] : ['file' => $this->file, 'range' => $range];
    }
}
