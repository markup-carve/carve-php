<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088: the bare round of a pass by kinds that escaped every potential opener of the kinds its parse reported.
 * The pass keeps it for one round, so a failed verify of that candidate can fall back to the reported openers only.
 *
 * @internal
 */
final readonly class BulkKindCandidate
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $bare The choices before the bare round.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $reported The escapes the bare round asked for before the
     *   kinds were added.
     */
    public function __construct(public GroupSnapshot $bare, public array $reported)
    {
    }
}
