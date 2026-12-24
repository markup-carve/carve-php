<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * One written alt text and the forms to test in its place.
 *
 * @internal
 */
final readonly class NoteAlt
{
    /**
     * @param int $start
     * @param int $end
     * @param non-empty-list<string> $forms In the order of C2-W-005, without the written one.
     */
    public function __construct(public int $start, public int $end, public array $forms)
    {
    }
}
