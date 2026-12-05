<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * Internal engine type.
 *
 * @internal
 */
final class MarkdownDialectInline extends AbstractInline
{
    /**
     * The rendered carrier, whether it is a span, and inline assessments relative to its source body.
     *
     * @param string $html
     * @param bool $span
     * @param array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null, label?: string}> $assessments
     * @param int $sourceLines
     */
    public function __construct(
        public readonly string $html,
        public readonly bool $span = false,
        public readonly array $assessments = [],
        public readonly int $sourceLines = 0,
    ) {
        parent::__construct();
    }
}
