<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteLossAndStandaloneChecks
{
    /**
     * `writeChecked()`, and where its write keeps a loss and its first local write left escapes to the read-back, the
     * checks again against what the escaped local write reads back as: a loss leaves no read-back equal to the tree, so
     * without a target the undecided escapes would all stay bare (C2-W-088, C2-W-090).
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     */
    private function writeLossChecked(array $tree, ?array $layout, array $options): WriteResult
    {
        $parsed = $this->parsedSource;
        $outer = $this->firstUndecided;
        $this->firstUndecided = null;
        try {
            $written = $this->writeChecked($tree, $layout, $options);
            $undecided = $this->firstUndecided();
        } finally {
            $this->firstUndecided = $outer;
        }
        if ($written->diagnostics === [] || !$undecided || $this->lossTarget !== null) {
            return $written;
        }
        // A loss the fallbacks after the rounds settle needs no second check of the whole tree (carve-js `settleLosses`).
        if ($this->onlyRefused($written) && $this->lossSettles !== null && ($this->lossSettles)($written)) {
            return $written;
        }

        return $this->withLossTarget($tree, $layout, $options, $parsed, $written) ?? $written;
    }

    private function firstUndecided(): bool
    {
        return $this->firstUndecided === true;
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $lossy
     * @param string|null $parsed
     */
    private function withLossTarget(array $tree, ?array $layout, array $options, ?string $parsed, WriteResult $lossy): ?WriteResult
    {
        $escaped = $this->localWrite($tree, $layout, $options, true)[0]->source;
        $parseOptions = isset($options['extensions']) ? ['extensions' => $options['extensions']] : [];
        $target = TreeEquality::fingerprint(TreeEncoder::decodedForWriter(Engine::parse($escaped, $parseOptions), kinds: true));
        $this->lossTarget = [$tree, $target];
        $this->parsedSource = $parsed;
        $outer = $this->firstUndecided;
        try {
            $checked = $this->writeChecked($tree, $layout, $options);
        } finally {
            $this->lossTarget = null;
            $this->firstUndecided = $outer;
        }
        if ($checked->source === $lossy->source || !$this->readsBack($checked->source, $target, $options)) {
            return null;
        }

        return new WriteResult($checked->source, $lossy->diagnostics);
    }

    /**
     * The local write, and its group ranges where the check is the outer one and a group carries risk.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param bool $risk
     * @param bool $supplied Whether the tree is no parse of a source, so no round reads the local write back.
     *
     * @return array{
     *     \MarkupCarve\Carve\Writer\WriteResult,
     *     array<string, array<int, true>>,
     *     bool,
     *     array<string, array<int, true>>,
     *     array<string, array<int, true>>,
     *     array<int, array{int, int, int, int, bool}>|null
     * }
     */
    private function firstWrite(array $tree, ?array $layout, array $options, bool $risk, bool $supplied = false): array
    {
        // A nested write (an extension's read-back) must not reset the flag of the outer write.
        $outer = $this->text->suppliedTree;
        $this->text->suppliedTree = $supplied;
        $records = [];
        $this->lossyRanges = null;
        try {
            if ($this->inGroups || !$risk) {
                $this->keepLossyRanges = !$this->inGroups;
                $local = $this->localWrite($tree, $layout, $options, false);
            } else {
                [$local, $records] = $this->recording(fn (): array => $this->localWrite($tree, $layout, $options, false), false);
            }
        } finally {
            $this->text->suppliedTree = $outer;
            $this->keepLossyRanges = false;
        }
        if ($records !== []) {
            $this->lossyRanges = $records[0];
        }
        $this->firstUndecided ??= $local[2];

        return [...$local, $records[0][1] ?? null];
    }

    /**
     * The local write where it reports a loss, else the result of the group check.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     * @param string|null $parsed
     * @param bool $risk
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function settled(
        array $tree,
        ?array $layout,
        array $options,
        WriteResult $result,
        ?array $groups,
        ?string $parsed,
        bool $risk,
    ): ?WriteResult {
        if ($result->diagnostics !== [] && ($this->lossTarget === null || $this->lossTarget[0] !== $tree)) {
            return $result;
        }
        $alone = $risk && $groups !== null ? $this->checkedAlone($tree, $layout, $options, $result->source, $groups) : null;
        if ($alone !== null && ($alone === $parsed || $this->readsBack($alone, $this->trimmedPrint($tree, $layout, $options), $options))) {
            return new WriteResult($alone, []);
        }

        return $this->checkedGroups($tree, $layout, $options, $result->source, $groups, $parsed, $risk);
    }

    /**
     * C2-W-133 where the kinds of the bare form do not settle and every block is plain: each group is written as a
     * document of its own, as carve-js repairs group by group, and the join is read back once.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}>|null $groups The group ranges of the local write.
     * @param string|null $parsed
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function settledAlone(
        array $tree,
        ?array $layout,
        array $options,
        WriteResult $result,
        ?array $groups,
        ?string $parsed,
    ): ?WriteResult {
        if ($result->diagnostics !== [] || $this->inGroups || !$this->plainGroups($tree, $options)) {
            return null;
        }
        if ($groups === null || count($groups) < 2) {
            return null;
        }
        $all = [];
        foreach (array_keys($groups) as $g) {
            $all[$g] = true;
        }
        $alone = $this->checkedAlone($tree, $layout, $options, $result->source, $groups, $all, $parsed !== null);
        if ($alone !== null && ($alone === $parsed || $this->readsBack($alone, $this->trimmedPrint($tree, $layout, $options), $options))) {
            return new WriteResult($alone, []);
        }

        return null;
    }

    /**
     * Whether the document has two or more top-level blocks and each is plain, so no block feeds the parse or resolve
     * stage of another.
     *
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $options
     */
    private function plainGroups(array $tree, array $options): bool
    {
        $children = is_array($tree['children'] ?? null) ? $tree['children'] : [];
        if (count($children) < 2 || isset($options['extensions'])) {
            return false;
        }
        foreach ($children as $child) {
            if (!is_array($child) || !$this->plain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A parsed document of independent groups can keep their canonical forms without first writing the whole tree.
     * Each distinct group is checked by the same alone writer used after the local write, and the join reads back.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function canonicalRepeatedGroups(
        array $tree,
        ?array $layout,
        array $options,
        ?string $parsed,
    ): ?WriteResult {
        $input = $this->canonicalGroupInputs($tree, $layout, $options, $parsed);
        if ($input === null || $layout === null) {
            return null;
        }
        [$children, $texts, $kinds] = $input;
        $index = $this->rootIndex($layout);
        $verbatimIndex = $this->verbatimLayout === null ? null : $this->rootIndex($this->verbatimLayout);
        $forms = [];
        $joined = [];
        $outerUndecided = $this->firstUndecided;
        try {
            foreach ($children as $at => $child) {
                $subLayout = $this->remapRange($layout, $index, $at, $at);
                $verbatim = $verbatimIndex === null ? null
                    : $this->remapRange($this->verbatimLayout, $verbatimIndex, $at, $at);
                $key = hash('xxh128', serialize([
                    $kinds[$at], $this->groupFactsKey($subLayout), $this->groupFactsKey($verbatim),
                ]));
                if (!array_key_exists($key, $forms)) {
                    $sub = $tree;
                    $sub['children'] = [$child];
                    [, $captures] = $this->recording(fn (): array => $this->localWrite($sub, $subLayout, $options, false), false);
                    [$local, $ranges] = $captures[0] ?? ['', null];
                    $text = $ranges === null || count($ranges) !== 1 ? null
                        : substr($local, $ranges[0][2], $ranges[0][3] - $ranges[0][2]);
                    $forms[$key] = $text === null ? null
                        : $this->aloneForm($sub, $subLayout, $options, $text, 0, true, [$texts[$at], $verbatim]);
                }
                if ($forms[$key] === null) {
                    return null;
                }
                $joined[] = $forms[$key];
            }
        } finally {
            $this->firstUndecided = $outerUndecided;
        }
        $candidate = implode("\n\n", $joined) . "\n";
        if ($candidate === $parsed || $this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options)) {
            return new WriteResult($candidate, []);
        }

        return null;
    }

    /**
     * Groups that the parsed source separates and repeats often enough to profit from an alone write.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     *
     * @return array{array<int, mixed>, array<int, string>, array<int, string>}|null
     */
    private function canonicalGroupInputs(array $tree, ?array $layout, array $options, ?string $parsed): ?array
    {
        $children = is_array($tree['children'] ?? null) ? array_values($tree['children']) : [];
        if (
            $parsed === null || $layout === null || $this->inGroups || $this->lossTarget !== null
            || array_diff(array_keys($tree), ['type', 'astVersion', 'children', 'srcByteLength', 'stages']) !== []
            || count($children) < 32 || strlen($parsed) < 4096
            || !$this->plainGroups($tree, $options)
        ) {
            return null;
        }
        $source = $layout['source'] ?? null;
        if (is_string($source) && ($layout['encoding'] ?? null) === 'base64') {
            $source = base64_decode($source, true);
        }
        if ($source !== $parsed) {
            return null;
        }
        $spans = $this->separateSourceGroups($layout, count($children), $parsed);
        if ($spans === null) {
            return null;
        }
        $texts = [];
        $kinds = [];
        foreach ($children as $at => $child) {
            $texts[$at] = substr($parsed, $spans[$at][0], $spans[$at][1] - $spans[$at][0]) . "\n";
            $kinds[$at] = hash('xxh128', TreeEquality::fingerprint($child) . "\0" . $texts[$at]);
        }

        return count(array_unique($kinds)) * 2 > count($children) ? null : [$children, $texts, $kinds];
    }

    /**
     * The sidecar facts that can change a group's bytes, without positions in the whole source. A group's own source
     * bytes and tree are separate parts of the key.
     *
     * @param array<mixed>|null $layout
     *
     * @return array<string, array<mixed>>
     */
    private function groupFactsKey(?array $layout): array
    {
        $used = array_fill_keys([
            'bare', 'continuationLines', 'fenced', 'hardBreakOpener', 'headerRows', 'sourceFormat', 'wraps', 'rawRef',
            'optionSpelling',
        ], true);
        $facts = [];
        foreach ($this->facts($layout) as $path => $entry) {
            $facts[$path] = array_intersect_key($entry, $used);
        }

        return $facts;
    }

    /**
     * The source spans of top-level blocks with one blank line between each pair. A block with a different boundary
     * needs the whole-document writer to decide its group.
     *
     * @param array<mixed> $layout
     * @param string $source
     * @param int $count
     *
     * @return array<int, array{int, int}>|null
     */
    private function separateSourceGroups(array $layout, int $count, string $source): ?array
    {
        $spans = [];
        foreach (is_array($layout['nodes'] ?? null) ? $layout['nodes'] : [] as $entry) {
            if (
                !is_array($entry) || !is_string($entry['path'] ?? null)
                || preg_match('~^/children/(\d+)$~', $entry['path'], $match) !== 1
            ) {
                continue;
            }
            $at = (int)$match[1];
            if (
                $at >= $count || isset($spans[$at]) || !is_int($entry['startByte'] ?? null)
                || !is_int($entry['endByte'] ?? null)
            ) {
                return null;
            }
            $spans[$at] = [$entry['startByte'], $entry['endByte']];
        }
        if (count($spans) !== $count) {
            return null;
        }
        ksort($spans);
        $end = 0;
        foreach ($spans as $at => [$start, $stop]) {
            if (
                $start < $end || $stop < $start || $stop > strlen($source)
                || substr($source, $end, $start - $end) !== ($at === 0 ? '' : "\n\n")
            ) {
                return null;
            }
            $end = $stop;
        }

        return strspn($source, "\n", $end) === strlen($source) - $end ? $spans : null;
    }

    /**
     * C2-W-133: the read-back rounds of the groups that need them, with only those groups and the blocks the parse
     * and resolve stage read beside them. The other groups keep their local write, and the joined form is read back
     * once; null where a risky group writes otherwise alone or the join does not read back.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string $source The local write.
     * @param array<int, array{int, int, int, int, bool}>|null $groups Its group ranges.
     * @param string|null $parsed
     * @param bool $risk Whether a group carries round risk.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function checkedGroups(
        array $tree,
        ?array $layout,
        array $options,
        string $source,
        ?array $groups,
        ?string $parsed,
        bool $risk,
    ): ?WriteResult {
        $children = is_array($tree['children'] ?? null) ? array_values($tree['children']) : [];
        $kept = $risk && $groups !== null ? $this->keptGroups($children, $groups, strlen($source)) : null;
        if ($kept === null) {
            return null;
        }
        [$keep, $risky, $map, $expected] = $kept;
        $sub = $tree;
        $sub['children'] = array_values(array_intersect_key($children, $map));
        $subLayout = $this->remapRoot($layout, $map);
        [$subResult, $captures] = $this->recording(fn (): WriteResult => $this->writeChecked($sub, $subLayout, $options), true);
        $finalRanges = null;
        foreach ($captures as [$written, $ranges]) {
            if ($written === $subResult->source) {
                $finalRanges = $ranges;
            }
        }
        [$subLocal, $localRanges] = $captures[0] ?? ['', null];
        if (
            $subResult->diagnostics !== [] || $localRanges === null || $finalRanges === null
            || $this->spans($localRanges) !== $expected || $this->spans($finalRanges) !== $expected
        ) {
            return null;
        }
        $joined = '';
        $at = 0;
        $j = 0;
        foreach ($groups as $g => [, , $start, $end]) {
            $joined .= substr($source, $at, $start - $at);
            $at = $end;
            $text = substr($source, $start, $end - $start);
            $j += isset($keep[$g]) ? 1 : 0;
            if (!isset($risky[$g])) {
                $joined .= $text;

                continue;
            }
            [, , $localStart, $localEnd] = $localRanges[$j - 1];
            [, , $finalStart, $finalEnd] = $finalRanges[$j - 1];
            // A risky group that writes otherwise alone is decided with its neighbors.
            if (substr($subLocal, $localStart, $localEnd - $localStart) !== $text) {
                return null;
            }
            $joined .= substr($subResult->source, $finalStart, $finalEnd - $finalStart);
        }
        $joined .= substr($source, $at);

        return $joined === $parsed || $this->readsBack($joined, $this->trimmedPrint($tree, $layout, $options), $options)
            ? new WriteResult($joined, [])
            : null;
    }

    /**
     * C2-W-133 where no block outside the risky groups feeds their parse or resolve stage: each risky group is checked
     * as a document of its own, as carve-js repairs group by group, so a round reads only the group it changes. Groups
     * with the same blocks, sidecar facts and local write take the same form, which is written once. Returns the
     * joined source, unread, or null where a block may feed another group or a group writes otherwise alone.
     *
     * @param array<string, mixed> $tree
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string $source The local write.
     * @param array<int, array{int, int, int, int, bool}> $groups
     * @param array<int, true>|null $risky The groups to write alone, each kept only where its form is its local write
     *   or, for a single block the rounds stop on, its authored source; null for the risky groups of `aloneRisky()`.
     * @param bool $parsed Whether the tree is the parse of its sidecar source, so each group is the parse of its slice.
     */
    private function checkedAlone(
        array $tree,
        ?array $layout,
        array $options,
        string $source,
        array $groups,
        ?array $risky = null,
        bool $parsed = false,
    ): ?string {
        $children = is_array($tree['children'] ?? null) ? array_values($tree['children']) : [];
        $kept = $risky !== null;
        $risky ??= $this->aloneRisky($children, $groups);
        if ($risky === null) {
            return null;
        }
        $forms = [];
        $joined = '';
        $at = 0;
        $index = $this->rootIndex($layout);
        $verbatimIndex = $this->rootIndex($this->verbatimLayout);
        foreach ($groups as $g => [$first, $last, $start, $end]) {
            $joined .= substr($source, $at, $start - $at);
            $at = $end;
            $text = substr($source, $start, $end - $start);
            if (!isset($risky[$g])) {
                $joined .= $text;

                continue;
            }
            $sub = $tree;
            $sub['children'] = array_slice($children, $first, $last - $first + 1);
            $subLayout = $this->remapRange($layout, $index, $first, $last);
            // A control comment reads the lines of the whole source around it (`ControlLines::keepAbove()`).
            $authored = $this->authoredGroup($subLayout);
            $key = str_contains($text, 'carve-lint-')
                ? null
                : md5(serialize([$sub['children'], $this->facts($subLayout), $text, $authored]));
            $groupParsed = $parsed && $authored !== null ? $authored . "\n" : null;
            $verbatim = $this->verbatimLayout === null ? null : $this->remapRange($this->verbatimLayout, $verbatimIndex, $first, $last);
            $form = $key !== null && array_key_exists($key, $forms)
                ? $forms[$key]
                : $this->aloneForm($sub, $subLayout, $options, $text, $last - $first, $kept, [$groupParsed, $verbatim]);
            if ($form === null) {
                return null;
            }
            if ($key !== null) {
                $forms[$key] = $form;
            }
            $joined .= $form;
        }

        return $joined . substr($source, $at);
    }

    /**
     * The sidecar bytes of the top-level blocks of a group's layout, which its authored-block fallback reads.
     *
     * @param array<mixed>|null $layout
     */
    private function authoredGroup(?array $layout): ?string
    {
        $source = $layout['source'] ?? null;
        if (is_string($source) && ($layout['encoding'] ?? null) === 'base64') {
            $source = base64_decode($source, true);
        }
        $source = is_string($source) ? $source : null;
        $from = null;
        $to = null;
        foreach (is_array($layout['nodes'] ?? null) ? $layout['nodes'] : [] as $entry) {
            if (
                is_array($entry) && is_string($entry['path'] ?? null) && preg_match('~^/children/\d+$~', $entry['path']) === 1
                && is_int($entry['startByte'] ?? null) && is_int($entry['endByte'] ?? null)
            ) {
                $from = min($from ?? $entry['startByte'], $entry['startByte']);
                $to = max($to ?? $entry['endByte'], $entry['endByte']);
            }
        }

        return $source === null || $from === null ? null : substr($source, $from, (int)$to - $from);
    }

    /**
     * The risky groups where there are at least two and every other block is plain, else null.
     *
     * @param array<int, mixed> $children
     * @param array<int, array{int, int, int, int, bool}> $groups
     *
     * @return array<int, true>|null
     */
    private function aloneRisky(array $children, array $groups): ?array
    {
        $grouped = [];
        $risky = [];
        foreach ($groups as $g => [$first, $last, , , $undecided]) {
            $risk = $undecided;
            $plain = true;
            for ($i = $first; $i <= $last; $i++) {
                $grouped[$i] = true;
                $child = $children[$i] ?? null;
                $risk = $risk || (is_array($child) && $this->nodeHasRoundRisk($child, false, false));
                $plain = $plain && is_array($child) && $this->plain($child);
            }
            if (!$risk && !$plain) {
                return null;
            }
            $risky += $risk ? [$g => true] : [];
        }
        foreach ($children as $i => $child) {
            if (!isset($grouped[$i]) && (!is_array($child) || !$this->plain($child))) {
                return null;
            }
        }

        return count($risky) < 2 ? null : $risky;
    }

    /**
     * The checked form of one risky group written as its own document, null where it reports a loss or writes the
     * group otherwise than the local write of the whole document did.
     *
     * @param array<string, mixed> $sub
     * @param array<mixed>|null $layout
     * @param array<string, mixed> $options
     * @param string $text The group in the local write of the whole document.
     * @param int $last The index of its last block.
     * @param bool $kept Whether the group must keep its local write, or take its authored source where it is one block
     *   the rounds stop on (`settledAlone()`).
     * @param array{string|null, array<mixed>|null} $sources The source the group was parsed from, as
     *   `formatWithDiagnostics()` gives it, and the group's part of the layout with the verbatim reference texts.
     */
    private function aloneForm(
        array $sub,
        ?array $layout,
        array $options,
        string $text,
        int $last,
        bool $kept = false,
        array $sources = [null, null],
    ): ?string {
        $outerVerbatim = $this->verbatimLayout;
        [$this->parsedSource, $this->verbatimLayout] = $sources;
        try {
            [$result, $captures] = $this->recording(fn (): WriteResult => $this->writeChecked($sub, $layout, $options), true);
        } finally {
            $this->verbatimLayout = $outerVerbatim;
        }
        $final = null;
        foreach ($captures as [$written, $ranges]) {
            if ($written === $result->source) {
                $final = $ranges;
            }
        }
        [$local, $localRanges] = $captures[0] ?? ['', null];
        if (
            $localRanges === null || $final === null
            || $this->spans($localRanges) !== [[0, $last]] || $this->spans($final) !== [[0, $last]]
            || substr($local, $localRanges[0][2], $localRanges[0][3] - $localRanges[0][2]) !== $text
        ) {
            return null;
        }
        [, , $start, $end] = $final[0];
        if ($result->diagnostics === []) {
            $form = substr($result->source, $start, $end - $start);

            return !$kept || $form === $text ? $form : null;
        }
        if (!$kept || $last !== 0 || !$this->onlyRefused($result)) {
            return null;
        }
        // C2-W-088: a block the rounds stop on takes the authored-block fallback alone (carve-js `settleLosses`).
        $authored = $this->withAuthoredBlock($result, $sub, $layout, $options);
        $after = strlen($result->source) - $end;
        if (
            $authored->diagnostics !== [] || strlen($authored->source) < $start + $after
            || substr($authored->source, 0, $start) !== substr($result->source, 0, $start)
            || substr($authored->source, strlen($authored->source) - $after) !== substr($result->source, $end)
        ) {
            return null;
        }

        return substr($authored->source, $start, strlen($authored->source) - $after - $start);
    }
}
