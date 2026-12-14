<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * One inline node with its effective Google Docs style.
 *
 * @internal
 */
final readonly class GoogleDocsRun
{
    public function __construct(
        public HtmlNode $node,
        public bool $bold,
        public bool $italic,
    ) {
    }
}
