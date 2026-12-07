<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

/**
 * What one walk of a tree finds for its render view: whether it holds a snippet use, and its headings and snippet
 * definitions in document order.
 *
 * @internal
 */
final readonly class TypedViewScan
{
    /**
     * @param bool $used
     * @param list<\MarkupCarve\Carve\Ast\Generated\Heading> $headings
     * @param list<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition> $definitions
     */
    public function __construct(public bool $used, public array $headings, public array $definitions)
    {
    }
}
