<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\TextRequests;

/**
 * The check of only the groups that need one (C2-W-133), and the join of their forms with the rest of the local write.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteCheckedGroups
{
    /**
     * @var array{string, array<int, GroupRange>}|null The source of the last `passesRepair()` with all its groups.
     */
    private ?array $repairedForm = null;

    /**
     * The groups a group check writes: the risky ones, and those the parse or resolve stage of the risky ones may
     * read; null where none is risky or they hold more than two thirds of the source. With them the old to new child
     * index of the kept children, and the child span of each kept group.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, GroupRange> $groups
     * @param array{array<int, true>, array<int, true>} $risks The first two of `groupRisks()`
     * @param string $source The bytes of the local write.
     *
     * @return array{array<int, true>, array<int, int>, array<int, array{int, int}>}|null
     */
    private function keptGroups(array $children, array $groups, array $risks, string $source): ?array
    {
        [$risky, $fed] = $risks;
        $keep = array_intersect_key($groups, $risky + $fed);
        $groupOf = [];
        foreach ($groups as $g => [$first, $last]) {
            $groupOf += array_fill($first, $last - $first + 1, $g);
        }
        $keptBytes = 0;
        foreach ($keep as [, , $start, $end]) {
            $keptBytes += $end - $start;
        }
        // The check of the kept groups and one read-back of the join cost less than the whole check (two writes and
        // a parse) only while the kept groups are at most two thirds of the source.
        if ($risky === [] || count($keep) === count($groups) || 3 * $keptBytes > 2 * strlen($source)) {
            return null;
        }
        $map = [];
        foreach ($children as $i => $child) {
            // A child that writes nothing is in no group; it stays where the parse may read it.
            if (isset($groupOf[$i]) ? isset($keep[$groupOf[$i]]) : !$this->plain($child)) {
                $map[$i] = count($map);
            }
        }
        $expected = [];
        foreach ($keep as [$first, $last]) {
            $expected[] = [$map[$first], $map[$last]];
        }

        return [array_fill_keys(array_keys($keep), true), $map, $expected];
    }

    /**
     * The groups whose own pass can change them, those the parse or resolve stage of another group may read, and the
     * groups of the second kind with a backslash.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<int, GroupRange> $groups
     * @param string $source The local write.
     * @param array<string, array<int, true>> $escapes Its escapes.
     *
     * @return array{array<int, true>, array<int, true>, array<int, true>}
     */
    private function groupRisks(Node $tree, array $groups, string $source, array $escapes): array
    {
        $children = array_values($this->nodeRead->childList($tree));
        $byBlock = $this->escapesByBlock($escapes);
        $risky = [];
        $fed = [];
        $escaped = [];
        foreach ($groups as $g => [$first, $last, $start, $end, $undecided]) {
            // An escape can be a local guess. Only the group's own pass can confirm it, unless no pass removes it.
            $blocks = array_slice($children, $first, $last - $first + 1, true);
            $text = substr($source, $start, $end - $start);
            $risk = $undecided || !$this->backslashesStand($text, $blocks, $byBlock);
            $plain = true;
            for ($i = $first; $i <= $last; $i++) {
                $child = $children[$i];
                $risk = $risk || $this->hasRoundRisk($child);
                $plain = $plain && $this->plain($child);
            }
            $risky += $risk ? [$g => true] : [];
            $fed += $plain ? [] : [$g => true];
            $escaped += !$plain && str_contains($text, '\\') ? [$g => true] : [];
        }

        return [$risky, $fed, $escaped];
    }

    /**
     * The groups with a text that may ask for a lint escape (C2-W-146). Their pass places it, where the lint round would
     * read the whole source again.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<int, GroupRange> $groups
     * @param string $source The local write.
     * @param array<string, DecodedValue> $options
     *
     * @return array<int, true>
     */
    private function askingGroups(Node $tree, array $groups, string $source, array $options): array
    {
        if (!$tree instanceof Document || isset($options['extensions'])) {
            return [];
        }
        $requests = new TextRequests($this->nodeRead);
        $blocks = $requests->blocks($tree, null, $requests->among($source, $groups));
        $asking = [];
        foreach ($groups as $g => [$first, $last]) {
            if (array_intersect_key(array_fill($first, $last - $first + 1, true), $blocks) !== []) {
                $asking[$g] = true;
            }
        }

        return $asking;
    }

    /**
     * @param array<int, array{int, int, int, int, bool}> $ranges
     *
     * @return array<int, array{int, int}>
     */
    private function spans(array $ranges): array
    {
        return array_map(fn (array $r): array => [$r[0], $r[1]], $ranges);
    }

    /**
     * C2-W-133: the read-back rounds of the groups that need them, with only those groups and the blocks the parse
     * and resolve stage read beside them. The other groups keep their local write, and the joined form is read back
     * once; null where a risky group writes otherwise alone or the join does not read back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $source The local write.
     * @param array<int, array{int, int, int, int, bool}> $groups Its group ranges.
     * @param string|null $parsed
     * @param array{array<int, true>, array<int, true>, array<int, true>} $risks `groupRisks()` of these groups.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function checkedGroups(
        Node $tree,
        ?Layout $layout,
        array $options,
        string $source,
        array $groups,
        ?string $parsed,
        array $risks,
    ): ?WriteResult {
        $children = array_values($this->nodeRead->childList($tree));
        [$risky, $fed] = $risks;
        $asking = $this->askingGroups($tree, array_diff_key($groups, $risky), $source, $options);
        $kept = $this->keptGroups($children, $groups, [$risky + $asking, $fed], $source);
        $passesAll = $kept !== null;
        if ($passesAll) {
            $risky += $asking;
        } elseif ($asking !== []) {
            // The lint round takes the groups that ask where the check would hold too much of the source with them.
            $kept = $this->keptGroups($children, $groups, $risks, $source);
        }
        if ($kept === null) {
            return null;
        }
        [$keep, $map, $expected] = $kept;
        $sub = $this->nodeRead->withChildren($tree, array_values(array_intersect_key($children, $map)));
        $subLayout = $layout === null ? null : $this->remapRoot($layout, $map);
        [$subResult, $captures] = $this->recording(fn (): WriteResult => $this->writeChecked($sub, $subLayout, $options), true);
        $finalRanges = $this->writtenRanges($subResult->source, $captures) ?? $this->repairedRanges($subResult->source);
        [$subLocal, $localRanges] = $captures[0] ?? ['', null];
        if ($subResult->diagnostics !== [] || $localRanges === null || $this->spans($localRanges) !== $expected) {
            return null;
        }
        $finalRanges ??= $this->readRanges($subResult->source, $expected, $options);
        if ($finalRanges === null || $this->spans($finalRanges) !== $expected) {
            return null;
        }
        $forms = [];
        $j = 0;
        foreach (array_keys($keep) as $g) {
            [, , $localStart, $localEnd] = $localRanges[$j];
            [, , $finalStart, $finalEnd] = $finalRanges[$j];
            $j++;
            if (!isset($risky[$g])) {
                continue;
            }
            // A risky group that writes otherwise alone is decided with its neighbors.
            [, , $start, $end] = $groups[$g];
            if (substr($subLocal, $localStart, $localEnd - $localStart) !== substr($source, $start, $end - $start)) {
                return null;
            }
            $forms[$g] = substr($subResult->source, $finalStart, $finalEnd - $finalStart);
        }
        [$joined, $joinedRanges] = $this->joinedForms($source, $groups, $forms);
        if ($joined !== $parsed && !$this->readsBack($joined, $this->trimmedPrint($tree, $layout, $options), $options)) {
            return null;
        }
        if ($passesAll) {
            // With these the lint round sees without a read that it leaves each group as it is.
            $this->localRanges = [$joined, $joinedRanges];
        }

        return new WriteResult($joined, []);
    }

    /**
     * The group ranges of the last recorded write that gave this source, null where none did.
     *
     * @param string $source
     * @param array<int, array{string, array<int, GroupRange>|null}> $captures
     *
     * @return array<int, GroupRange>|null
     */
    private function writtenRanges(string $source, array $captures): ?array
    {
        foreach (array_reverse($captures) as [$written, $ranges]) {
            if ($written === $source) {
                return $ranges;
            }
        }

        return null;
    }

    /**
     * The group ranges of the last repair, null where it gave another source.
     *
     * @return array<int, GroupRange>|null
     */
    private function repairedRanges(string $source): ?array
    {
        [$repaired, $ranges] = $this->repairedForm ?? [null, null];

        return $repaired === $source ? $ranges : null;
    }

    /**
     * The ranges of the groups in the read-back of a source, null where its blocks do not show them. A late step of the
     * write can give a spelling that no write recorded.
     *
     * @param string $source
     * @param array<int, array{int, int}> $spans The first and the last block of each group.
     * @param array<string, DecodedValue> $options
     *
     * @return array<int, GroupRange>|null
     */
    private function readRanges(string $source, array $spans, array $options): ?array
    {
        $blocks = array_values($this->nodeRead->childList($this->compare->read($source, $options)));
        $ranges = [];
        $next = 0;
        $at = 0;
        foreach ($spans as [$first, $last]) {
            $start = $this->nodeRead->offsets($blocks[$first] ?? null)[0] ?? -1;
            $end = $this->nodeRead->offsets($blocks[$last] ?? null)[1] ?? -1;
            if ($first !== $next || $start < $at || $end <= $start || strspn($source, "\n", $at, $start - $at) !== $start - $at) {
                return null;
            }
            $ranges[] = [$first, $last, $start, $end, false];
            $at = $end;
            $next = $last + 1;
        }

        return $next === count($blocks) && substr($source, $at) === "\n" ? $ranges : null;
    }

    /**
     * The local write with the given forms of its groups, and the group ranges of the join.
     *
     * @param string $source
     * @param array<int, GroupRange> $groups
     * @param array<int, string> $forms
     *
     * @return array{string, array<int, GroupRange>}
     */
    private function joinedForms(string $source, array $groups, array $forms): array
    {
        $joined = '';
        $ranges = [];
        $at = 0;
        foreach ($groups as $g => [$first, $last, $start, $end, $undecided]) {
            $joined .= substr($source, $at, $start - $at);
            $from = strlen($joined);
            $joined .= $forms[$g] ?? substr($source, $start, $end - $start);
            $ranges[$g] = [$first, $last, $from, strlen($joined), $undecided];
            $at = $end;
        }

        return [$joined . substr($source, $at), $ranges];
    }

    /**
     * C2-W-005: the first group stands below one blank line only where its passes put it there (carve-js `blankFirst`),
     * not where its bare form needed one.
     */
    private function firstGroupGap(string $between, bool $blankFirst, bool $written, bool $guarded, string $form): string
    {
        if ($written) {
            return $between;
        }
        if ($guarded) {
            $blankFirst = $this->needsFirstBlank($form . "\n", null);
        }
        if ($between === "\n" && !$blankFirst) {
            return '';
        }

        return $between === '' && $blankFirst ? "\n" : $between;
    }

    private function groupFormAfterGap(string $form, string $between): string
    {
        return str_ends_with($between, "\n") && str_starts_with($form, "\n") ? substr($form, 1) : $form;
    }
}
