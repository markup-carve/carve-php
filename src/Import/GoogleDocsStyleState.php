<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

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
