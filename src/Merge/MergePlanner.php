<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use stdClass;

/**
 * The recursive three-way walk over semantic trees and the conflicts it collects (C2-T-063, C2-T-064).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class MergePlanner
{
    /**
     * @var array<\MarkupCarve\Carve\Merge\MergeConflict>
     */
    public array $conflicts = [];

    public function __construct(
        private readonly JsonValue $json = new JsonValue(),
        private readonly SemanticTree $semantic = new SemanticTree(),
        private readonly ?GitWraps $wraps = null,
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $base
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $ours
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $theirs
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function mergeValue(
        Absent|stdClass|array|string|float|int|bool|null $base,
        Absent|stdClass|array|string|float|int|bool|null $ours,
        Absent|stdClass|array|string|float|int|bool|null $theirs,
        string $path,
    ): Absent|stdClass|array|string|float|int|bool|null {
        if ($this->json->equal($ours, $theirs)) {
            return $ours;
        }
        if ($this->json->equal($ours, $base)) {
            return $theirs;
        }
        if ($this->json->equal($theirs, $base)) {
            return $ours;
        }

        return $this->mergeChanged($base, $ours, $theirs, $path);
    }

    /**
     * @param string $path
     * @param \MarkupCarve\Carve\Merge\ConflictReason $reason
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $base
     */
    private function conflict(
        string $path,
        ConflictReason $reason,
        Absent|stdClass|array|string|float|int|bool|null $base = Absent::Value,
    ): void {
        $this->conflicts[] = new MergeConflict($path, $reason, $this->json->id($base));
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $base
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $ours
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $theirs
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function mergeChanged(
        Absent|stdClass|array|string|float|int|bool|null $base,
        Absent|stdClass|array|string|float|int|bool|null $ours,
        Absent|stdClass|array|string|float|int|bool|null $theirs,
        string $path,
    ): Absent|stdClass|array|string|float|int|bool|null {
        if ($base === Absent::Value) {
            if ($ours instanceof stdClass && $theirs instanceof stdClass) {
                return $this->mergeFields(new stdClass(), $ours, $theirs, $path);
            }
            $this->conflict($path, ConflictReason::BothChanged);

            return Absent::Value;
        }
        if ($ours === Absent::Value || $theirs === Absent::Value) {
            $this->conflict($path, ConflictReason::DeleteEdit, $base);

            return $base;
        }
        if (is_array($base) && is_array($ours) && is_array($theirs)) {
            return $this->mergeSequence($base, $ours, $theirs, $path);
        }
        if (
            $base instanceof stdClass && $ours instanceof stdClass && $theirs instanceof stdClass
            && $this->type($base) === $this->type($ours) && $this->type($base) === $this->type($theirs)
        ) {
            return $this->mergeFields($base, $ours, $theirs, $path);
        }
        $this->conflict($path, ConflictReason::BothChanged, $base);

        return $base;
    }

    /**
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function type(stdClass $value): Absent|stdClass|array|string|float|int|bool|null
    {
        return $this->json->member($value, 'type');
    }

    private function mergeFields(stdClass $base, stdClass $ours, stdClass $theirs, string $path): stdClass
    {
        $left = $this->json->members($base);
        $mine = $this->json->members($ours);
        $other = $this->json->members($theirs);
        $output = [];
        foreach (array_keys($left + $mine + $other) as $key) {
            $merged = $this->mergeValue(
                $this->json->at($left, $key),
                $this->json->at($mine, $key),
                $this->json->at($other, $key),
                $this->json->pointer($path, $key),
            );
            if ($merged !== Absent::Value) {
                $output[$key] = $merged;
            }
        }

        return (object)$output;
    }

    /**
     * Records the order conflict of shared siblings or an insertion gap displaced by a move (C2-T-064).
     */
    private function sequenceConflict(SequencePlan $plan, string $path): bool
    {
        if ($plan->orderConflict()) {
            $this->conflict($path, ConflictReason::ConcurrentSequenceEdit);

            return true;
        }
        $displaced = $plan->displacedGaps();
        foreach ($displaced as $gap) {
            $this->conflict($this->json->pointer($path, $gap), ConflictReason::ConcurrentSequenceEdit);
        }

        return $displaced !== [];
    }

    /**
     * Records deletion against a moved sibling at its base index.
     *
     * @param \MarkupCarve\Carve\Merge\SequencePlan $plan
     * @param array<int, Json> $base
     * @param string $path
     */
    private function deletedMoveConflict(SequencePlan $plan, array $base, string $path): bool
    {
        $indexes = $plan->deletedMoves();
        foreach ($indexes as $index) {
            $reason = $plan->ambiguousDeletedMove($index)
                ? ConflictReason::ConcurrentSequenceEdit : ConflictReason::DeleteEdit;
            $this->conflict($this->json->pointer($path, $index), $reason, $base[$index]);
        }

        return $indexes !== [];
    }

    /**
     * @param array<array-key, Json> $base
     * @param array<array-key, Json> $ours
     * @param array<array-key, Json> $theirs
     * @param string $path
     *
     * @return array<int, Json>
     */
    private function mergeSequence(array $base, array $ours, array $theirs, string $path): array
    {
        $first = $base[0] ?? null;
        if ($this->wraps === null || !$first instanceof stdClass) {
            return $this->mergeArray($base, $ours, $theirs, $path);
        }
        $prior = $this->wraps->decision($first, $ours, $theirs);
        if ($prior === false) {
            $this->conflict($path, ConflictReason::ConcurrentSequenceEdit);

            return array_values($base);
        }
        if ($prior !== null) {
            return $prior;
        }
        $start = count($this->conflicts);
        $result = $this->mergeArray($base, $ours, $theirs, $path);
        $original = count($this->conflicts) > $start ? $this->wraps->original($base) : null;
        if ($original !== null && ($this->wraps->original($ours) !== null || $this->wraps->original($theirs) !== null)) {
            // Only a clean retry at original base boundaries can replace this sequence's conflicts.
            $retry = new self($this->json, $this->semantic, $this->wraps);
            $runs = new GitLineRuns($original);
            $retried = $retry->mergeArray(
                $original,
                $runs->align($this->wraps->original($ours) ?? $ours),
                $runs->align($this->wraps->original($theirs) ?? $theirs),
                $path,
            );
            if (!$retry->conflicts) {
                for ($end = count($this->conflicts); $end > $start; $end--) {
                    array_pop($this->conflicts);
                }
                $result = $retried;
            }
        }
        $this->wraps->record($first, $ours, $theirs, count($this->conflicts) === $start ? $result : false);

        return $result;
    }

    /**
     * @param array<array-key, Json> $base
     * @param array<array-key, Json> $ours
     * @param array<array-key, Json> $theirs
     * @param string $path
     *
     * @return array<int, Json>
     */
    private function mergeArray(array $base, array $ours, array $theirs, string $path): array
    {
        $base = array_values($base);
        $ours = $this->semantic->bridged($base, array_values($ours));
        $theirs = $this->semantic->bridged($base, array_values($theirs));
        if ((new DuplicateCheck($this->json, $base, $ours, $theirs))->ambiguous()) {
            $this->conflict($path, ConflictReason::ConcurrentSequenceEdit);

            return $base;
        }
        $plan = new SequencePlan($this->json, $base, $ours, $theirs);
        $deletedMoveConflict = $this->deletedMoveConflict($plan, $base, $path);
        $sequenceConflict = $this->sequenceConflict($plan, $path);
        if ($deletedMoveConflict || $sequenceConflict) {
            return $base;
        }
        if ($this->gapConflict($plan, $base, $path)) {
            return $base;
        }
        $result = [];
        $this->appendGap($result, $path, 0, $plan->oursGaps[0] ?? [], $plan->theirsGaps[0] ?? []);
        foreach ($plan->order() as $index) {
            $oursAt = $plan->oursMatches[$index] ?? null;
            $theirsAt = $plan->theirsMatches[$index] ?? null;
            $merged = $this->mergeValue(
                $base[$index],
                $oursAt === null ? Absent::Value : $ours[$oursAt],
                $theirsAt === null ? Absent::Value : $theirs[$theirsAt],
                $this->json->pointer($path, $index),
            );
            if ($merged !== Absent::Value) {
                $result[] = $merged;
            }
            $gap = $index + 1;
            $this->appendGap($result, $path, $gap, $plan->oursGaps[$gap] ?? [], $plan->theirsGaps[$gap] ?? []);
        }

        return $this->semantic->coalesced($result);
    }

    /**
     * @param \MarkupCarve\Carve\Merge\SequencePlan $plan
     * @param array<int, Json> $base
     * @param string $path
     */
    private function gapConflict(SequencePlan $plan, array $base, string $path): bool
    {
        if ($this->insertionCollision($path, $plan->oursGaps, $plan->theirsGaps)) {
            return true;
        }
        $overlap = $this->wraps === null ? null : $plan->competingReplacement($this->json, $this->wraps->original($base) !== null);
        if ($overlap === null) {
            return false;
        }
        $this->conflict($this->json->pointer($path, $overlap[0]), $overlap[1], $base[$overlap[0]]);

        return true;
    }

    /**
     * @param string $path
     * @param array<int, array<int, Json>> $ours
     * @param array<int, array<int, Json>> $theirs
     */
    private function insertionCollision(string $path, array $ours, array $theirs): bool
    {
        $ids = [];
        foreach ($ours as $gap => $values) {
            foreach ($values as $value) {
                $key = $this->json->id($value);
                if ($key !== null) {
                    $ids[$key] = [$gap, $value];
                }
            }
        }
        $collided = false;
        foreach ($theirs as $gap => $values) {
            foreach ($values as $value) {
                $key = $this->json->id($value);
                $prior = $key === null ? null : ($ids[$key] ?? null);
                if ($prior === null || ($prior[0] === $gap && $this->json->equal($prior[1], $value))) {
                    continue;
                }
                $this->conflict($this->json->pointer($path, $gap), ConflictReason::IdentityCollision);
                $collided = true;
            }
        }

        return $collided;
    }

    /**
     * @param array<int, Json> $output
     * @param string $path
     * @param int $gap
     * @param array<int, Json> $ours
     * @param array<int, Json> $theirs
     */
    private function appendGap(array &$output, string $path, int $gap, array $ours, array $theirs): void
    {
        $seen = [];
        $exact = [];
        foreach ($ours as $item) {
            $output[] = $item;
            $signature = $this->json->signature($item);
            $exact[$signature] = ($exact[$signature] ?? 0) + 1;
            $key = $this->json->id($item);
            if ($key !== null) {
                $seen[$key] = true;
            }
        }
        foreach ($theirs as $item) {
            $signature = $this->json->signature($item);
            if (($exact[$signature] ?? 0) > 0) {
                $exact[$signature]--;

                continue;
            }
            $key = $this->json->id($item);
            if ($key !== null && isset($seen[$key])) {
                $this->conflict($this->json->pointer($path, $gap), ConflictReason::IdentityCollision);

                continue;
            }
            $output[] = $item;
        }
    }
}
