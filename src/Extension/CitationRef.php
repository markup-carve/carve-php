<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * One resolved entry of a citation's `props.refs`, as the citations transform writes it.
 *
 * @internal
 */
final readonly class CitationRef
{
    public function __construct(public ?string $id, public string $href, public string $key, public string $label)
    {
    }
}
