<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * The parse a finding was recorded in: the top-level document, or one expanded include.
 *
 * @internal
 */
final readonly class TypedFindingOrigin
{
    /**
     * @param string $source The text that parse read; messages and explicit ranges count in it.
     * @param int $delta Where that text starts in its file; ranges taken from a node move with the node (C2-N-069).
     * @param string|null $file The include id, null for the top-level document.
     * @param list<array{file?: string, range: array{startOffset: int, endOffset: int}}>|null $includedBy The include
     *     sites from the top-level document inward (C2-T-020).
     */
    public function __construct(
        public string $source,
        public int $delta = 0,
        public ?string $file = null,
        public ?array $includedBy = null,
    ) {
    }
}
