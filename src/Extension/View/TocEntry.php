<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * One heading a table of contents lists.
 *
 * @internal
 */
final readonly class TocEntry
{
    /**
     * @param int $level
     * @param string $id
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $text
     */
    public function __construct(public int $level, public string $id, public array $text)
    {
    }
}
