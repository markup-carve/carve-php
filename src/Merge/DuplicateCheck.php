<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * Whether repeated id-free siblings lack a shared exact anchor, so no pairing is safe (carve#7665 decision 2).
 *
 * @internal
 */
final class DuplicateCheck
{
    /**
     * @var array<string, bool>
     */
    private array $stable = [];

    /**
     * @var array<string, int>
     */
    private array $baseCounts;

    /**
     * @var array<string, int>
     */
    private array $oursCounts;

    /**
     * @var array<string, int>
     */
    private array $theirsCounts;

    /**
     * @var array<int, int>
     */
    private array $anchorPrefix = [0];

    /**
     * @var array<int, null|bool|int|float|string|array<mixed>|\stdClass>
     */
    private readonly array $base;

    /**
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $base
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $ours
     * @param array<null|bool|int|float|string|array<mixed>|\stdClass> $theirs
     */
    public function __construct(array $base, array $ours, array $theirs)
    {
        $this->base = array_values($base);
        foreach ($base as $at => $value) {
            $key = JsonValue::signature($value);
            $same = JsonValue::equal($value, JsonValue::at($ours, $at)) && JsonValue::equal($value, JsonValue::at($theirs, $at));
            $this->stable[$key] = ($this->stable[$key] ?? true) && $same;
        }
        $this->baseCounts = JsonValue::signatureCounts($base);
        $this->oursCounts = JsonValue::signatureCounts($ours);
        $this->theirsCounts = JsonValue::signatureCounts($theirs);
        foreach ($base as $value) {
            $key = JsonValue::signature($value);
            $unique = $this->baseCounts[$key] === 1 && ($this->oursCounts[$key] ?? 0) === 1 && ($this->theirsCounts[$key] ?? 0) === 1;
            $this->anchorPrefix[] = $this->anchorPrefix[count($this->anchorPrefix) - 1] + ($unique ? 1 : 0);
        }
    }

    public function ambiguous(): bool
    {
        $seen = [];
        foreach ($this->base as $at => $item) {
            if (JsonValue::id($item) !== null) {
                continue;
            }
            $key = JsonValue::signature($item);
            $count = $this->baseCounts[$key] ?? 0;
            if (($this->oursCounts[$key] ?? 0) > $count || ($this->theirsCounts[$key] ?? 0) > $count) {
                return true;
            }
            $prior = $seen[$key] ?? null;
            if ($prior !== null && !$this->anchoredBetween($prior, $at) && ($this->stable[$key] ?? false) !== true) {
                return true;
            }
            $seen[$key] = $at;
        }

        return false;
    }

    private function anchoredBetween(int $first, int $last): bool
    {
        return $this->anchorPrefix[$last] > $this->anchorPrefix[$first + 1];
    }
}
