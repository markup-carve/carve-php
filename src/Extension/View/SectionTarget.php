<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * The number and title a numbered heading gives its cross-references.
 *
 * @internal
 */
final readonly class SectionTarget
{
    /**
     * @param string $number
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $title
     */
    public function __construct(public string $number, public array $title)
    {
    }
}
