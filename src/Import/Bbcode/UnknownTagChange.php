<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * One unknown-tag depth update, reversible when its containing source becomes literal.
 *
 * @internal
 */
final readonly class UnknownTagChange
{
    public function __construct(
        public string $name,
        public int $previousDepth,
    ) {
    }
}
