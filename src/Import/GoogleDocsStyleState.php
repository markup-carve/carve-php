<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Effective Google Docs style inherited by a descendant node.
 *
 * @internal
 */
final readonly class GoogleDocsStyleState
{
    public function __construct(
        public bool $bold = false,
        public bool $italic = false,
        public bool $unmappedWeight = false,
        public bool $unmappedStyle = false,
    ) {
    }
}
