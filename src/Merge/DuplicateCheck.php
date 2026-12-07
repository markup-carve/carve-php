<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * Whether repeated id-free siblings lack a shared exact anchor, so no pairing is safe (carve#7665 decision 2).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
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
     * @var array<int, Json>
     */
    private readonly array $base;

    /**
     * @param \MarkupCarve\Carve\Merge\JsonValue $json
     * @param array<int, Json> $base
     * @param array<int, Json> $ours
     * @param array<int, Json> $theirs
     */
    public function __construct(private readonly JsonValue $json, array $base, array $ours, array $theirs)
    {
        $this->base = array_values($base);
        foreach ($base as $at => $value) {
            $key = $this->json->signature($value);
            $same = $this->json->equal($value, $this->json->at($ours, $at)) && $this->json->equal($value, $this->json->at($theirs, $at));
            $this->stable[$key] = ($this->stable[$key] ?? true) && $same;
        }
        $this->baseCounts = $this->json->signatureCounts($base);
        $this->oursCounts = $this->json->signatureCounts($ours);
        $this->theirsCounts = $this->json->signatureCounts($theirs);
        foreach ($base as $value) {
            $key = $this->json->signature($value);
            $unique = $this->baseCounts[$key] === 1 && ($this->oursCounts[$key] ?? 0) === 1 && ($this->theirsCounts[$key] ?? 0) === 1;
            $this->anchorPrefix[] = $this->anchorPrefix[count($this->anchorPrefix) - 1] + ($unique ? 1 : 0);
        }
    }

    public function ambiguous(): bool
    {
        $seen = [];
        foreach ($this->base as $at => $item) {
            if ($this->json->id($item) !== null) {
                continue;
            }
            $key = $this->json->signature($item);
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
