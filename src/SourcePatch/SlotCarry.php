<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * Pairs the children of one snapshot slot with those of the reparse and carries identities along each pair.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class SlotCarry
{
    /**
     * @var array<int, true>
     */
    private array $usedBase = [];

    /**
     * @var array<int, true>
     */
    private array $usedActual = [];

    /**
     * @var array<int, array<array-key, Json>>
     */
    private readonly array $base;

    /**
     * @var array<int, array<array-key, Json>>
     */
    private array $actual;

    /**
     * @param \MarkupCarve\Carve\SourcePatch\TreeIdentity $identity
     * @param array<int, array<array-key, Json>> $base
     * @param array<int, array<array-key, Json>> $actual
     */
    public function __construct(private readonly TreeIdentity $identity, array $base, array $actual)
    {
        $this->base = array_values($base);
        $this->actual = array_values($actual);
    }

    /**
     * @return array<int, array<array-key, Json>>
     */
    public function carried(): array
    {
        $this->byUniqueKey();
        $baseCount = count($this->base);
        if ($baseCount === count($this->actual)) {
            $this->sameLength();
        } else {
            $this->headAndTail();
        }

        return $this->actual;
    }

    private function carry(int $base, int $actual): void
    {
        $this->actual[$actual] = $this->identity->carryNode($this->base[$base], $this->actual[$actual]);
    }

    private function byUniqueKey(): void
    {
        $basePositions = $this->uniquePositions($this->base);
        $actualPositions = $this->uniquePositions($this->actual);
        foreach ($this->base as $at => $node) {
            $key = $this->identity->comparisonKey($node);
            $matched = $actualPositions[$key] ?? null;
            if ($basePositions[$key] !== $at || $matched === null || $matched < 0) {
                continue;
            }
            $this->carry($at, $matched);
            $this->usedBase[$at] = true;
            $this->usedActual[$matched] = true;
        }
    }

    private function sameLength(): void
    {
        $unmatchedBase = array_values(array_diff(array_keys($this->base), array_keys($this->usedBase)));
        $unmatchedActual = array_values(array_diff(array_keys($this->actual), array_keys($this->usedActual)));
        if (count($unmatchedBase) === 1 && count($unmatchedActual) === 1) {
            $this->carry($unmatchedBase[0], $unmatchedActual[0]);

            return;
        }
        foreach (array_keys($this->base) as $at) {
            if (!isset($this->usedBase[$at]) && !isset($this->usedActual[$at])) {
                $this->carry($at, $at);
            }
        }
    }

    private function headAndTail(): void
    {
        $baseCount = count($this->base);
        $actualCount = count($this->actual);
        $head = 0;
        while ($head < $baseCount && $head < $actualCount && $this->identity->sameWithout($this->base[$head], $this->actual[$head])) {
            if (!isset($this->usedBase[$head]) && !isset($this->usedActual[$head])) {
                $this->carry($head, $head);
            }
            $head++;
        }
        $tail = 0;
        while (
            $tail < $baseCount - $head && $tail < $actualCount - $head
            && $this->identity->sameWithout($this->base[$baseCount - 1 - $tail], $this->actual[$actualCount - 1 - $tail])
        ) {
            $baseAt = $baseCount - 1 - $tail;
            $actualAt = $actualCount - 1 - $tail;
            if (!isset($this->usedBase[$baseAt]) && !isset($this->usedActual[$actualAt])) {
                $this->carry($baseAt, $actualAt);
            }
            $tail++;
        }
    }

    /**
     * @param array<int, array<array-key, Json>> $nodes
     *
     * @return array<string, int>
     */
    private function uniquePositions(array $nodes): array
    {
        $positions = [];
        foreach ($nodes as $at => $node) {
            $key = $this->identity->comparisonKey($node);
            $positions[$key] = isset($positions[$key]) ? -1 : $at;
        }

        return $positions;
    }
}
