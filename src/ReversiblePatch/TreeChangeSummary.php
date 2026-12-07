<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use Closure;
use MarkupCarve\Carve\Merge\Absent;
use MarkupCarve\Carve\Merge\SemanticTree;
use stdClass;
use WeakMap;

/**
 * The semantic changes between two encoded trees (C2-T-073), independent of how a JSON Patch groups its operations.
 * Geometry yields no record; members under opaque node fields (`data`, `attrs`, ...) are plain JSON, not nodes.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final class TreeChangeSummary
{
    /**
     * @var array<\MarkupCarve\Carve\ReversiblePatch\TreeChange>
     */
    private array $changes = [];

    private bool $identity;

    /**
     * @var \WeakMap<\stdClass, string>
     */
    private WeakMap $signatures;

    /**
     * @var array<string, string> Later-tree path to the earlier-tree path it was compared with.
     */
    private array $paired = [];

    private readonly SummaryValues $values;

    private readonly SemanticTree $semanticTree;

    /**
     * @param \stdClass $before The decoded `encodeTree` of the earlier tree.
     * @param \stdClass $after The decoded `encodeTree` of the later tree.
     */
    public function __construct(private readonly stdClass $before, private readonly stdClass $after)
    {
        $this->values = new SummaryValues();
        $this->semanticTree = new SemanticTree();
        $this->identity = $this->declaresIdentity($before) && $this->declaresIdentity($after);
        $this->signatures = new WeakMap();
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\TreeChange> In later-tree document order.
     */
    public function changes(): array
    {
        $this->changes = [];
        $this->paired = [];
        $this->compare($this->before, $this->after, '', true, '');
        $this->reconcileCrossParentMoves($this->before, $this->after);
        $changes = $this->changes;
        usort($changes, fn (TreeChange $a, TreeChange $b): int => $this->values->pathOrder($a->path, $b->path, $this->after));

        return $changes;
    }

    private function declaresIdentity(stdClass $tree): bool
    {
        $extensions = $this->values->get($tree, 'extensions');
        foreach (is_array($extensions) ? $extensions : [] as $extension) {
            if (
                $extension instanceof stdClass
                && ($extension->name ?? null) === 'carve.identity'
                && ($extension->version ?? null) === '1'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param bool $ast
     */
    private function nodeType(Absent|stdClass|array|string|float|int|bool|null $value, bool $ast): ?string
    {
        if (!$ast || !$value instanceof stdClass) {
            return null;
        }
        $type = $value->type ?? null;

        return is_string($type) && $this->semanticTree->isNode($type) ? $type : null;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param bool $ast
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function semantic(stdClass|array|string|float|int|bool|null $value, bool $ast): stdClass|array|string|float|int|bool|null
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->semantic($item, $ast), array_values($value));
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $node = $this->nodeType($value, $ast) !== null;
        $out = [];
        foreach ($this->values->members($value) as $key => $child) {
            if (!$node || !isset(SummaryValues::GEOMETRY[$key])) {
                $out[$key] = $this->semantic($child, $ast && (!$node || !isset(SummaryValues::OPAQUE[$key])));
            }
        }

        return (object)$out;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param bool $ast
     */
    private function signature(stdClass|array|string|float|int|bool|null $value, bool $ast): string
    {
        if (!$ast || !$value instanceof stdClass) {
            return $this->values->signature($this->semantic($value, $ast));
        }

        return $this->signatures[$value] ??= $this->values->signature($this->semantic($value, true));
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $before
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $after
     * @param bool $ast
     */
    private function equal(
        stdClass|array|string|float|int|bool|null $before,
        stdClass|array|string|float|int|bool|null $after,
        bool $ast,
    ): bool {
        return $before === $after || $this->signature($before, $ast) === $this->signature($after, $ast);
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    private function hostId(stdClass|array|string|float|int|bool|null $value): ?string
    {
        if (!$this->identity || !$value instanceof stdClass) {
            return null;
        }
        $data = $value->data ?? null;
        $identity = $data instanceof stdClass ? ($data->{'carve.identity'} ?? null) : null;
        $id = $identity instanceof stdClass ? ($identity->id ?? null) : null;

        return is_string($id) ? $id : null;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    private function key(stdClass|array|string|float|int|bool|null $value): string
    {
        $id = $this->hostId($value);

        return $id === null ? 'shape:' . $this->signature($value, true) : 'id:' . $id;
    }

    /**
     * @param \MarkupCarve\Carve\ReversiblePatch\TreeChangeKind $kind
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     */
    private function nodeChange(TreeChangeKind $kind, stdClass|array|string|float|int|bool|null $value, string $path): void
    {
        $this->changes[] = new TreeChange($kind, $path, $this->nodeType($value, true));
    }

    /**
     * @param array<int, Json> $before
     * @param array<int, Json> $after
     * @param string $beforePath
     * @param string $path
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $matches
     * @param array<int, true> $moving
     */
    private function matchedChanges(array $before, array $after, string $path, string $beforePath, array $matches, array $moving): void
    {
        foreach ($matches as $match) {
            $to = $path . '/' . $match->next;
            $from = $beforePath . '/' . $match->old;
            if (isset($moving[$match->next])) {
                $type = $this->nodeType($after[$match->next], true);
                $this->changes[] = new TreeChange(TreeChangeKind::Moved, $to, $type, $from, $to);
            }
            if ($match->byId) {
                $this->compare($before[$match->old], $after[$match->next], $to, true, $from);
            }
        }
    }

    /**
     * @param array<int, Json> $values
     * @param array<int, true> $used
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Sibling>
     */
    private function rest(array $values, array $used): array
    {
        $rest = [];
        foreach ($values as $index => $value) {
            if (!isset($used[$index])) {
                $rest[] = new Sibling($value, $index, $this->values);
            }
        }

        return $rest;
    }

    /**
     * Unpaired siblings at one index and of one type pair when either is a duplicate or one has emptied children.
     *
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Sibling> $oldRest
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Sibling> $newRest
     * @param array<string, true> $duplicates
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing>
     */
    private function aligned(array $oldRest, array $newRest, array $duplicates): array
    {
        $byIndex = [];
        foreach ($newRest as $item) {
            $byIndex[$item->index] ??= $item;
        }
        $aligned = [];
        foreach ($oldRest as $old) {
            $next = $byIndex[$old->index] ?? null;
            if ($next === null || $old->type === null || $old->type !== $next->type) {
                continue;
            }
            $oldChildren = $old->value instanceof stdClass ? ($old->value->children ?? null) : null;
            $newChildren = $next->value instanceof stdClass ? ($next->value->children ?? null) : null;
            $emptied = is_array($oldChildren) && is_array($newChildren) && ($oldChildren === [] || $newChildren === []);
            if ($emptied || isset($duplicates[$this->key($old->value)]) || isset($duplicates[$this->key($next->value)])) {
                $aligned[] = new Pairing($old->index, $next->index);
            }
        }

        return $aligned;
    }

    /**
     * @param array<int, Json> $before
     * @param array<int, Json> $after
     * @param string $beforePath
     * @param string $path
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Pairing> $matches
     * @param array<string, true> $duplicates
     */
    private function unmatched(array $before, array $after, string $path, string $beforePath, array $matches, array $duplicates): void
    {
        $oldUsed = [];
        $newUsed = [];
        foreach ($matches as $match) {
            $oldUsed[$match->old] = true;
            $newUsed[$match->next] = true;
        }
        $oldRest = $this->rest($before, $oldUsed);
        $newRest = $this->rest($after, $newUsed);
        $aligned = $this->aligned($oldRest, $newRest, $duplicates);
        $alignedOld = [];
        $alignedNew = [];
        foreach ($aligned as $pair) {
            $alignedOld[$pair->old] = true;
            $alignedNew[$pair->next] = true;
        }
        $pairs = [
            ...$aligned, ...$this->editPairs(
                array_values(array_filter($oldRest, $this->eligible($alignedOld, $duplicates))),
                array_values(array_filter($newRest, $this->eligible($alignedNew, $duplicates))),
                $matches !== [],
            ),
        ];
        $pairedOld = [];
        $pairedNew = [];
        foreach ($pairs as $pair) {
            $pairedOld[$pair->old] = true;
            $pairedNew[$pair->next] = true;
            $this->compare(
                $before[$pair->old],
                $after[$pair->next],
                $path . '/' . $pair->next,
                true,
                $beforePath . '/' . $pair->old,
            );
        }
        foreach ($oldRest as $item) {
            if (!isset($pairedOld[$item->index])) {
                $this->nodeChange(TreeChangeKind::Removed, $item->value, $beforePath . '/' . $item->index);
            }
        }
        foreach ($newRest as $item) {
            if (!isset($pairedNew[$item->index])) {
                $this->nodeChange(TreeChangeKind::Added, $item->value, $path . '/' . $item->index);
            }
        }
    }

    /**
     * @param array<int, true> $used
     * @param array<string, true> $duplicates
     *
     * @return \Closure(\MarkupCarve\Carve\ReversiblePatch\Sibling): bool
     */
    private function eligible(array $used, array $duplicates): Closure
    {
        return fn (Sibling $item): bool => !isset($used[$item->index]) && !isset($duplicates[$this->key($item->value)]);
    }

    /**
     * @param array{int, int, int} $a
     * @param array{int, int, int} $b
     */
    private function byScore(array $a, array $b): int
    {
        return $b[2] <=> $a[2];
    }

    /**
     * The most alike later sibling within three of the old index, or of the old index shifted by the length change;
     * a tie between two candidates pairs nothing.
     *
     * @param \MarkupCarve\Carve\ReversiblePatch\Sibling $old
     * @param array<int, \MarkupCarve\Carve\ReversiblePatch\Sibling> $byIndex
     * @param int $shift
     *
     * @return array{int, int, int}|null Old index, new index, score.
     */
    private function bestEdit(Sibling $old, array $byIndex, int $shift): ?array
    {
        $best = null;
        $tied = false;
        foreach ([$old->index, $old->index + $shift] as $center) {
            for ($delta = -3; $delta <= 3; $delta++) {
                $next = $byIndex[$center + $delta] ?? null;
                if ($next === null) {
                    continue;
                }
                $score = $this->values->likeness($old, $next);
                if ($score > ($best[2] ?? 0)) {
                    $best = [$old->index, $next->index, $score];
                    $tied = false;
                } elseif ($score > 0 && $best !== null && $score === $best[2] && $next->index !== $best[1]) {
                    $tied = true;
                }
            }
        }

        return $tied ? null : $best;
    }

    /**
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Sibling> $oldRest
     * @param array<\MarkupCarve\Carve\ReversiblePatch\Sibling> $newRest
     * @param bool $anchored
     *
     * @return array<\MarkupCarve\Carve\ReversiblePatch\Pairing>
     */
    private function editPairs(array $oldRest, array $newRest, bool $anchored): array
    {
        if (!$anchored && count($oldRest) === count($newRest)) {
            return array_map(
                static fn (Sibling $old, Sibling $next): Pairing => new Pairing($old->index, $next->index),
                $oldRest,
                $newRest,
            );
        }
        $byIndex = [];
        foreach ($newRest as $item) {
            $byIndex[$item->index] = $item;
        }
        $shift = count($newRest) - count($oldRest);
        $candidates = [];
        foreach ($oldRest as $old) {
            $best = $this->bestEdit($old, $byIndex, $shift);
            if ($best !== null && ($best[2] > 1 || $old->content === '' || $best[0] === $best[1])) {
                $candidates[] = $best;
            }
        }
        usort($candidates, $this->byScore(...));
        $usedNew = [];
        $pairs = [];
        foreach ($candidates as [$oldIndex, $newIndex]) {
            if (!isset($usedNew[$newIndex])) {
                $pairs[] = new Pairing($oldIndex, $newIndex);
                $usedNew[$newIndex] = true;
            }
        }

        return $pairs;
    }

    /**
     * @param array<int, Json> $before
     * @param array<int, Json> $after
     * @param string $beforePath
     * @param string $path
     */
    private function nodeArray(array $before, array $after, string $path, string $beforePath): void
    {
        $oldKeys = array_map(fn ($value): string => $this->key($value), $before);
        $newKeys = array_map(fn ($value): string => $this->key($value), $after);
        $matcher = new SiblingMatcher($oldKeys, $newKeys);
        $matches = $matcher->match();
        $duplicates = [];
        foreach (array_count_values([...$oldKeys, ...$newKeys]) as $key => $count) {
            if ($count > 2) {
                $duplicates[(string)$key] = true;
            }
        }
        $this->matchedChanges($before, $after, $path, $beforePath, $matches, $matcher->moving($matches));
        $this->unmatched($before, $after, $path, $beforePath, $matches, $duplicates);
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $old
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $next
     * @param bool $ast
     */
    private function canDescend(
        Absent|stdClass|array|string|float|int|bool|null $old,
        Absent|stdClass|array|string|float|int|bool|null $next,
        bool $ast,
    ): bool {
        if (!$ast) {
            return false;
        }
        if ($old instanceof stdClass && $next instanceof stdClass) {
            return true;
        }
        if (!is_array($old) || !is_array($next)) {
            return false;
        }
        $hasRecord = false;
        foreach ([...$old, ...$next] as $value) {
            if ($value instanceof stdClass) {
                if (is_string($value->type ?? null)) {
                    return true;
                }
                $hasRecord = true;
            }
        }

        return $hasRecord && count($old) === count($next);
    }

    private function field(stdClass $before, stdClass $after, string $key, string $path, bool $ast, string $beforePath): void
    {
        $old = $this->values->member($before, $key);
        $next = $this->values->member($after, $key);
        $type = $this->nodeType($after, $ast);
        $childAst = $ast && ($type === null || !isset(SummaryValues::OPAQUE[$key]));
        if ($this->canDescend($old, $next, $childAst) && !$old instanceof Absent && !$next instanceof Absent) {
            $this->compare(
                $old,
                $next,
                $path . '/' . $this->values->pointer($key),
                $childAst,
                $beforePath . '/' . $this->values->pointer($key),
            );

            return;
        }
        if (!$old instanceof Absent && !$next instanceof Absent && $this->equal($old, $next, $childAst)) {
            return;
        }
        $this->changes[] = new TreeChange(TreeChangeKind::Changed, $path, $type, field: $key);
    }

    private function fields(stdClass $before, stdClass $after, string $path, bool $ast, string $beforePath): void
    {
        $node = $this->nodeType($after, $ast) !== null;
        foreach ($this->values->keyOrder($this->values->members($before) + $this->values->members($after)) as $key) {
            if ($node && ($key === 'type' || isset(SummaryValues::GEOMETRY[$key]))) {
                continue;
            }
            $this->field($before, $after, $key, $path, $ast, $beforePath);
        }
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $before
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $after
     * @param string $beforePath
     * @param bool $ast
     * @param string $path
     */
    private function compare(
        stdClass|array|string|float|int|bool|null $before,
        stdClass|array|string|float|int|bool|null $after,
        string $path,
        bool $ast,
        string $beforePath,
    ): void {
        $this->paired[$path] = $beforePath;
        if ($this->equal($before, $after, $ast)) {
            return;
        }
        if (is_array($before) && is_array($after) && $ast) {
            $this->compareList($before, $after, $path, $beforePath);

            return;
        }
        if (!$before instanceof stdClass || !$after instanceof stdClass) {
            return;
        }
        $oldType = $this->nodeType($before, $ast);
        $newType = $this->nodeType($after, $ast);
        if ($oldType !== null && $newType !== null && $oldType !== $newType) {
            $this->nodeChange(TreeChangeKind::Removed, $before, $beforePath);
            $this->nodeChange(TreeChangeKind::Added, $after, $path);

            return;
        }
        $this->fields($before, $after, $path, $ast, $beforePath);
    }

    /**
     * @param array<array-key, Json> $before
     * @param array<array-key, Json> $after
     * @param string $beforePath
     * @param string $path
     */
    private function compareList(array $before, array $after, string $path, string $beforePath): void
    {
        foreach ([...$before, ...$after] as $value) {
            if ($this->nodeType($value, true) !== null) {
                $this->nodeArray(array_values($before), array_values($after), $path, $beforePath);

                return;
            }
        }
        foreach ($before as $index => $value) {
            $this->compare(
                $value,
                $after[$index] ?? null,
                $path . '/' . $index,
                true,
                $beforePath . '/' . $index,
            );
        }
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     * @param array<\MarkupCarve\Carve\ReversiblePatch\LocatedNode> $found
     */
    private function locate(stdClass|array|string|float|int|bool|null $value, string $path, array &$found): void
    {
        if (is_array($value)) {
            foreach ($value as $index => $child) {
                $this->locate($child, $path . '/' . $index, $found);
            }

            return;
        }
        if (!$value instanceof stdClass) {
            return;
        }
        $type = $this->nodeType($value, true);
        if ($type !== null) {
            $found[] = new LocatedNode($path, $value, $this->key($value), $type);
        }
        foreach ($this->values->members($value) as $field => $child) {
            if ($type === null || !isset(SummaryValues::OPAQUE[$field])) {
                $this->locate($child, $path . '/' . $this->values->pointer((string)$field), $found);
            }
        }
    }

    /**
     * A removal and an addition of one node whose key is unique in both trees and whose parent changed become a move.
     */
    private function reconcileCrossParentMoves(stdClass $before, stdClass $after): void
    {
        $kinds = array_map(static fn (TreeChange $change): TreeChangeKind => $change->kind, $this->changes);
        if (!in_array(TreeChangeKind::Removed, $kinds, true) || !in_array(TreeChangeKind::Added, $kinds, true)) {
            return;
        }
        $index = new CrossParentIndex($this->locator($before), $this->locator($after), $this->changes, $this->paired);
        $moved = $index->moves();
        if ($moved === []) {
            return;
        }
        $this->changes = $index->remaining();
        foreach ($moved as [$old, $next]) {
            $this->changes[] = new TreeChange(TreeChangeKind::Moved, $next->path, $next->type, $old->path, $next->path);
            if ($this->hostId($old->value) !== null) {
                $this->compare($old->value, $next->value, $next->path, true, $old->path);
            }
        }
    }

    /**
     * @return array<\MarkupCarve\Carve\ReversiblePatch\LocatedNode>
     */
    private function locator(stdClass $tree): array
    {
        $found = [];
        $this->locate($tree, '', $found);

        return $found;
    }
}
