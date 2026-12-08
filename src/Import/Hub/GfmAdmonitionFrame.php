<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * One open carrier and the HTML siblings collected inside it.
 *
 * @internal
 */
final class GfmAdmonitionFrame
{
    /**
     * @var array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    public array $children = [];

    /**
     * @param array{payload: string, width: int, closer: bool} $marker
     * @param array{element: \MarkupCarve\Carve\Import\HtmlNode, fields: \MarkupCarve\Carve\Ast\Generated\Admonition} $template
     */
    public function __construct(public array $marker, public array $template)
    {
    }
}
