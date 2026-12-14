<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

final readonly class GoogleDocsRun
{
    public function __construct(
        public HtmlNode $node,
        public bool $bold,
        public bool $italic,
    ) {
    }
}
