<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Html\LcsAnchors;

/**
 * C2-H-220, C2-H-221: align two sibling lists by a longest common subsequence with the earliest-index tie rule, then
 * pair the rest of each gap by the earliest compatible item.
 *
 * @internal
 * @template T of \MarkupCarve\Carve\Ast\Node|string
 */
final readonly class DiffAlignment
{
    /**
     * @param \Closure(T): (string|int) $key Equal items share a key; the alignment compares keys only.
     * @param (\Closure(T, T): bool)|null $compatible Null when gap items never pair, as for text tokens.
     */
    public function __construct(private Closure $key, private ?Closure $compatible = null)
    {
    }

    /**
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    public function align(array $a, array $b): array
    {
        [$x, $y] = $this->ids($a, $b);
        $lcs = new LcsAnchors();
        [$head, $tail] = $lcs->runs($x, $y);
        $anchors = $lcs->of($x, $y, $head, $tail);
        $pair = $anchors !== null;
        // C2-H-220: past the budget the items between the runs are deleted, then inserted, never paired.
        $anchors ??= $lcs->runAnchors($x, $y, $head, $tail);
        $out = [];
        $oi = 0;
        $ni = 0;
        foreach ($anchors as [$o, $n]) {
            if ($o > $oi || $n > $ni) {
                array_push($out, ...$this->gap(array_slice($a, $oi, $o - $oi), array_slice($b, $ni, $n - $ni), $pair));
            }
            $out[] = new DiffStep(DiffStepKind::Same, $a[$o], $b[$n]);
            $oi = $o + 1;
            $ni = $n + 1;
        }
        array_push($out, ...$this->gap(array_slice($a, $oi), array_slice($b, $ni), $pair));

        return $out;
    }

    /**
     * Both lists as small integers, equal where the keys are equal.
     *
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return array{list<int>, list<int>}
     */
    private function ids(array $a, array $b): array
    {
        $table = [];
        $x = [];
        foreach ($a as $item) {
            $x[] = $table[($this->key)($item)] ??= count($table);
        }
        $y = [];
        foreach ($b as $item) {
            $y[] = $table[($this->key)($item)] ??= count($table);
        }

        return [$x, $y];
    }

    /**
     * Pair each old item of a gap with the earliest unpaired compatible new item after the last pair.
     *
     * @param list<T> $a
     * @param list<T> $b
     * @param bool $pair False past the pair budget: every old item is deleted, then every new one inserted.
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    private function gap(array $a, array $b, bool $pair): array
    {
        $out = [];
        $search = 0;
        $n = count($b);
        foreach ($a as $old) {
            $match = $pair ? $this->compatibleAt($old, $b, $search) : null;
            if ($match === null) {
                $out[] = new DiffStep(DiffStepKind::Old, $old);

                continue;
            }
            for ($j = $search; $j < $match; $j++) {
                $out[] = new DiffStep(DiffStepKind::New, null, $b[$j]);
            }
            $out[] = new DiffStep(DiffStepKind::Pair, $old, $b[$match]);
            $search = $match + 1;
        }
        for ($j = $search; $j < $n; $j++) {
            $out[] = new DiffStep(DiffStepKind::New, null, $b[$j]);
        }

        return $out;
    }

    /**
     * @param T $old
     * @param list<T> $b
     * @param int $from
     */
    private function compatibleAt(Node|string $old, array $b, int $from): ?int
    {
        if ($this->compatible === null) {
            return null;
        }
        for ($j = $from, $n = count($b); $j < $n; $j++) {
            if (($this->compatible)($old, $b[$j])) {
                return $j;
            }
        }

        return null;
    }
}
