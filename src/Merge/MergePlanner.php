<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use stdClass;

/**
 * The recursive three-way walk over semantic trees and the conflicts it collects (C2-T-063, C2-T-064).
 *
 * @internal
 */
final class MergePlanner
{
    /**
     * @var array<\MarkupCarve\Carve\Merge\MergeConflict>
     */
    public array $conflicts = [];

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $base
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $ours
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $theirs
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null
     */
    public function mergeValue(
        Absent|stdClass|array|string|float|int|bool|null $base,
        Absent|stdClass|array|string|float|int|bool|null $ours,
        Absent|stdClass|array|string|float|int|bool|null $theirs,
        string $path,
    ): Absent|stdClass|array|string|float|int|bool|null {
        if (JsonValue::equal($ours, $theirs)) {
            return $ours;
        }
        if (JsonValue::equal($ours, $base)) {
            return $theirs;
        }
        if (JsonValue::equal($theirs, $base)) {
            return $ours;
        }

        return $this->mergeChanged($base, $ours, $theirs, $path);
    }

    /**
     * @param string $path
     * @param \MarkupCarve\Carve\Merge\ConflictReason $reason
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $base
     */
    private function conflict(
        string $path,
        ConflictReason $reason,
        Absent|stdClass|array|string|float|int|bool|null $base = Absent::Value,
    ): void {
        $this->conflicts[] = new MergeConflict($path, $reason, JsonValue::id($base));
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $base
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $ours
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null $theirs
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null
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
            return $this->mergeArray($base, $ours, $theirs, $path);
        }
        if (
            $base instanceof stdClass && $ours instanceof stdClass && $theirs instanceof stdClass
            && self::type($base) === self::type($ours) && self::type($base) === self::type($theirs)
        ) {
            return $this->mergeFields($base, $ours, $theirs, $path);
        }
        $this->conflict($path, ConflictReason::BothChanged, $base);

        return $base;
    }

    /**
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<mixed>|string|float|int|bool|null
     */
    private static function type(stdClass $value): Absent|stdClass|array|string|float|int|bool|null
    {
        return property_exists($value, 'type') ? JsonValue::item($value->type) : Absent::Value;
    }

    private function mergeFields(stdClass $base, stdClass $ours, stdClass $theirs, string $path): stdClass
    {
        $left = get_object_vars($base);
        $mine = get_object_vars($ours);
        $other = get_object_vars($theirs);
        $output = [];
        foreach (array_keys($left + $mine + $other) as $key) {
            $merged = $this->mergeValue(
                JsonValue::at($left, $key),
                JsonValue::at($mine, $key),
                JsonValue::at($other, $key),
                JsonValue::pointer($path, $key),
            );
            if ($merged !== Absent::Value) {
                $output[$key] = $merged;
            }
        }

        return (object)$output;
    }

    /**
     * Records the order conflict of the shared siblings, or one per insertion gap a move displaces (C2-T-064).
     */
    private function sequenceConflict(SequencePlan $plan, string $path): bool
    {
        if ($plan->orderConflict()) {
            $this->conflict($path, ConflictReason::ConcurrentSequenceEdit);

            return true;
        }
        $displaced = $plan->displacedGaps();
        foreach ($displaced as $gap) {
            $this->conflict(JsonValue::pointer($path, $gap), ConflictReason::ConcurrentSequenceEdit);
        }

        return $displaced !== [];
    }

    /**
     * Record deletion against a moved sibling at its base index.
     *
     * @param \MarkupCarve\Carve\Merge\SequencePlan $plan
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param string $path
     */
    private function deletedMoveConflict(SequencePlan $plan, array $base, string $path): bool
    {
        $indexes = $plan->deletedMoves();
        foreach ($indexes as $index) {
            $reason = $plan->ambiguousDeletedMove($index)
                ? ConflictReason::ConcurrentSequenceEdit : ConflictReason::DeleteEdit;
            $this->conflict(JsonValue::pointer($path, $index), $reason, $base[$index]);
        }

        return $indexes !== [];
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $ours
     * @param array<mixed> $theirs
     * @param string $path
     *
     * @return array<null|bool|int|float|string|array<mixed>|\stdClass>
     */
    private function mergeArray(array $base, array $ours, array $theirs, string $path): array
    {
        $base = self::items($base);
        $ours = SemanticTree::bridged($base, self::items($ours));
        $theirs = SemanticTree::bridged($base, self::items($theirs));
        if ((new DuplicateCheck($base, $ours, $theirs))->ambiguous()) {
            $this->conflict($path, ConflictReason::ConcurrentSequenceEdit);

            return $base;
        }
        $plan = new SequencePlan($base, $ours, $theirs);
        $deletedMoveConflict = $this->deletedMoveConflict($plan, $base, $path);
        $sequenceConflict = $this->sequenceConflict($plan, $path);
        if ($deletedMoveConflict || $sequenceConflict) {
            return $base;
        }
        if ($this->insertionCollision($path, $plan->oursGaps, $plan->theirsGaps)) {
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
                JsonValue::pointer($path, $index),
            );
            if ($merged !== Absent::Value) {
                $result[] = $merged;
            }
            $gap = $index + 1;
            $this->appendGap($result, $path, $gap, $plan->oursGaps[$gap] ?? [], $plan->theirsGaps[$gap] ?? []);
        }

        return SemanticTree::coalesced($result);
    }

    /**
     * @param array<mixed> $list
     *
     * @return array<int, null|bool|int|float|string|array<mixed>|\stdClass>
     */
    private static function items(array $list): array
    {
        return array_map(JsonValue::item(...), array_values($list));
    }

    /**
     * @param string $path
     * @param array<int, array<null|bool|int|float|string|array<mixed>|\stdClass>> $ours
     * @param array<int, array<null|bool|int|float|string|array<mixed>|\stdClass>> $theirs
     */
    private function insertionCollision(string $path, array $ours, array $theirs): bool
    {
        $ids = [];
        foreach ($ours as $gap => $values) {
            foreach ($values as $value) {
                $key = JsonValue::id($value);
                if ($key !== null) {
                    $ids[$key] = [$gap, $value];
                }
            }
        }
        $collided = false;
        foreach ($theirs as $gap => $values) {
            foreach ($values as $value) {
                $key = JsonValue::id($value);
                $prior = $key === null ? null : ($ids[$key] ?? null);
                if ($prior === null || ($prior[0] === $gap && JsonValue::equal($prior[1], $value))) {
                    continue;
                }
                $this->conflict(JsonValue::pointer($path, $gap), ConflictReason::IdentityCollision);
                $collided = true;
            }
        }

        return $collided;
    }

    /**
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $output
     * @param string $path
     * @param int $gap
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $ours
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $theirs
     */
    private function appendGap(array &$output, string $path, int $gap, array $ours, array $theirs): void
    {
        $seen = [];
        $exact = [];
        foreach ($ours as $item) {
            $output[] = $item;
            $signature = JsonValue::signature($item);
            $exact[$signature] = ($exact[$signature] ?? 0) + 1;
            $key = JsonValue::id($item);
            if ($key !== null) {
                $seen[$key] = true;
            }
        }
        foreach ($theirs as $item) {
            $signature = JsonValue::signature($item);
            if (($exact[$signature] ?? 0) > 0) {
                $exact[$signature]--;

                continue;
            }
            $key = JsonValue::id($item);
            if ($key !== null && isset($seen[$key])) {
                $this->conflict(JsonValue::pointer($path, $gap), ConflictReason::IdentityCollision);

                continue;
            }
            $output[] = $item;
        }
    }
}
