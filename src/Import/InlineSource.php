<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The first and last HTML owners of an inline node through whitespace normalization.
 *
 * @internal
 */
final readonly class InlineSource
{
    public function __construct(public ?HtmlNode $first, public ?HtmlNode $last)
    {
    }

    public function withLast(?HtmlNode $last): self
    {
        return new self($this->first, $last);
    }
}
