<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The transform calls of a typed claim pass that fell back, for the engine claim pass that takes over, so no host
 * transform runs twice (carve-php#6861). The engine pass gets each recorded result while it offers the same claims in
 * the same order; at the first other claim the replay ends and the transforms run.
 *
 * @internal
 */
final class ClaimReplay
{
    /**
     * The replay for the next engine claim pass, which takes it, so a pass a host callback starts does not read it.
     * The caller that sets it clears it when its engine call returns.
     */
    public static ?self $pending = null;

    private int $next = 0;

    /**
     * @param array<int, \MarkupCarve\Carve\Extension\ClaimRecord> $records In call order.
     */
    public function __construct(private readonly array $records)
    {
    }

    /**
     * The recorded call of this claim, or null when the replay has ended.
     */
    public function next(ClaimTransform $transform, Claim $claim): ?ClaimRecord
    {
        $record = $this->records[$this->next] ?? null;
        if ($record === null || !$record->matches($transform, $claim)) {
            $this->next = count($this->records);

            return null;
        }
        $this->next++;

        return $record;
    }
}
