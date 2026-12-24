<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\RoundGroupPasses;
use MarkupCarve\Carve\Writer\Check\TextLintEscapes;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteLossAndStandaloneChecks
{
    use WriteLineEndLosses;

    /**
     * A local loss can coexist with further losses found by the Stage B read-back (C2-W-117).
     * Keep the round's ordered report when it preserves the local spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     */
    private function localLossReadback(Node $tree, ?Layout $layout, array $options, WriteResult $local, ?string $parsed): ?WriteResult
    {
        // A CR absorbed by LF can change the parent or disappear with its block (C2-W-016, C2-W-124).
        // The group comparison can also recover a quoted cell from its authored table (C2-W-088).
        if ($this->needsLineEndReadback($tree, $local, $parsed === null)) {
            $removed = [];
            $trimmed = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
            $layout = LineEndBlanks::remapLayout($layout, $removed);
            $losses = [];
            $previous = $this->authoredGroupForm;
            [$candidate, , $refused] = $this->passesRepair($trimmed, $layout, $options, $losses, recoverGroups: true);
            // The candidate holds the authored groups already, and a form without losses would hide those of the CRs.
            $this->authoredGroupForm = $previous;
            if (!$refused) {
                return $this->lineEndLosses($tree, $local, new WriteResult($candidate, $this->lossDiagnostics($losses, $removed)));
            }
        }
        if ($parsed !== null || $local->diagnostics === [] || !$this->comparableShape($tree) || !$this->hasCellLineComment($tree)) {
            return null;
        }
        $rounds = $this->passesResult($tree, $layout, $options, null);

        return $rounds instanceof WriteResult && $rounds->source === $local->source ? $rounds : null;
    }

    private function hasCellLineComment(Node $tree): bool
    {
        $pending = [[$tree, false]];
        while (($entry = array_pop($pending)) !== null) {
            [$node, $inCell] = $entry;
            $inCell = $inCell || $this->nodeRead->is($node, NodeType::TableCell);
            if (
                $inCell && $this->nodeRead->is($node, NodeType::Comment)
                && $this->nodeRead->string($node, 'form') === 'line'
            ) {
                return true;
            }
            foreach ($this->nodeRead->childList($node) as $child) {
                $pending[] = [$child, $inCell];
            }
        }

        return false;
    }

    /**
     * `writeChecked()`, and where its write keeps a loss and its first local write left escapes to the read-back, the
     * checks again against what the escaped local write reads back as: a loss leaves no read-back equal to the tree, so
     * without a target the undecided escapes would all stay bare (C2-W-088, C2-W-090).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult|null $written A checked group before caching its standalone form.
     */
    private function writeLossChecked(Node $tree, ?Layout $layout, array $options, ?WriteResult $written = null): WriteResult
    {
        $parsed = $this->parsedSource;
        $outerLint = $this->lintCheckedSource;
        $this->lintCheckedSource = null;
        $outerPasses = $this->roundPasses;
        $this->roundPasses = $parsed === null ? new RoundGroupPasses($this->nodeRead) : null;
        $outer = $this->firstUndecided;
        $this->firstUndecided = null;
        try {
            $written ??= $this->writeChecked($tree, $layout, $options);
            // Shortcuts can settle a spelling before Stage B. Check its lint requests in the same round as pairs.
            $lint = new TextLintEscapes(($options['alignTables'] ?? false) === true);
            if ($this->needsLintCheck($written->source, $parsed) && $this->mayNeedRound($lint, $tree, $written, $parsed, $options)) {
                $read = $this->compare->read($written->source, $options);
                if ($lint->needsRound($written->source, $read)) {
                    if ($written->diagnostics !== [] && ($this->localRanges[0] ?? null) === $written->source) {
                        $lint->survivingBlocks($this->localRanges[1] ?? []);
                    }
                    // The verified spelling already includes C2-W-151 trimming and extension fallbacks.
                    [$candidate, $lost, , $authored] = $this->roundRepair($read, $layout, $options);
                    // A group that only its authored text spells keeps it, so the escapes of the other groups survive.
                    $candidate = $authored ?? $candidate;
                    if ($lost || $written->diagnostics !== [] || !$lint->sameSpelling($written->source, $candidate)) {
                        $retry = $this->compare->read($candidate, $options);
                        $candidate = $lint->merge($written, $read, $candidate, $retry, $tree);
                    }
                    if ($candidate !== $written->source && $this->readsBack($candidate, $this->compare->print($read), $options)) {
                        $written = new WriteResult($candidate, $written->diagnostics);
                    }
                }
            }
            $undecided = $this->firstUndecided();
        } finally {
            $this->lintCheckedSource = $outerLint;
            $this->roundPasses = $outerPasses;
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

    // The group passes of a supplied tree, for the lint round over its read-back.
    private ?RoundGroupPasses $roundPasses = null;

    // The group passes no kept one stood in for; tests hold their number.
    public int $groupPassesRun = 0;

    // Exact spelling from a complete, lossless group pass in this write.
    private ?string $lintCheckedSource = null;

    private function needsLintCheck(string $source, ?string $parsed): bool
    {
        return $parsed === null || $this->lintCheckedSource !== $source;
    }

    /**
     * `passesRepair()` of the read-back, whose unchanged groups take their first pass.
     *
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     *
     * @return array{string, bool, bool, string|null, bool}
     */
    private function roundRepair(Node $read, ?Layout $layout, array $options): array
    {
        if ($this->roundPasses !== null) {
            $this->roundPasses->inRound = true;
        }

        return $this->passesRepair($read, $layout, $options);
    }

    /**
     * Whether the read-back of the written source can hold a request of C2-W-146. Where the source is known to read back
     * as the tree, the texts of the tree decide it without that read-back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes $lint
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param string|null $parsed
     * @param array<string, mixed> $options
     */
    private function mayNeedRound(TextLintEscapes $lint, Node $tree, WriteResult $written, ?string $parsed, array $options): bool
    {
        if (!$lint->possible($written->source)) {
            return false;
        }
        $known = !isset($options['extensions'])
            && ($parsed === null ? $this->provenReadback($tree, $written) : $parsed === $written->source);

        return !$known || $lint->textMayAsk($written->source, $tree, $this->nodeRead);
    }

    private function rememberLintCheck(string $source, bool $checked, bool $lost, bool $refused, bool $authored): void
    {
        if ($checked && !$lost && !$refused && !$authored) {
            $this->lintCheckedSource = $source;
        }
    }

    private function firstUndecided(): bool
    {
        return $this->firstUndecided === true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $lossy
     * @param string|null $parsed
     */
    private function withLossTarget(Node $tree, ?Layout $layout, array $options, ?string $parsed, WriteResult $lossy): ?WriteResult
    {
        $escaped = $this->localWrite($tree, $layout, $options, true)[0]->source;
        $target = $this->compare->print($this->compare->unpositioned($escaped, $options));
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
        // C2-W-088 Stage B: a refusal of the local write that the procedure settled is no loss where the write reads back
        // as the tree itself.
        if ($checked->diagnostics === [] && $this->readsBack($checked->source, $this->trimmedPrint($tree, $layout, $options), $options)) {
            return $checked;
        }

        return new WriteResult($checked->source, $lossy->diagnostics);
    }

    /**
     * The local write, and its group ranges where the check is the outer one and a group carries risk.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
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
    private function firstWrite(Node $tree, ?Layout $layout, array $options, bool $risk, bool $supplied = false): array
    {
        // A nested write (an extension's read-back) must not reset the flag of the outer write.
        $outer = $this->text->suppliedTree;
        $this->text->suppliedTree = $supplied;
        $this->text->signEscapes = [];
        $records = [];
        $this->lossyRanges = null;
        $this->localRanges = null;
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
            $this->localRanges = $records[0];
        }
        $this->firstUndecided ??= $local[2];

        return [...$local, $records[0][1] ?? null];
    }

    /**
     * The local write where it reports a loss, else the result of the group check.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     * @param string|null $parsed
     * @param bool $risk
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function settled(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?array $groups,
        ?string $parsed,
        bool $risk,
    ): ?WriteResult {
        if ($result->diagnostics !== [] && ($this->lossTarget === null || $this->lossTarget[0] !== $tree)) {
            if ($layout?->source === null || !$this->recoverableLoss($result)) {
                return $result;
            }
            $previous = $this->authoredGroupForm;
            try {
                $losses = [];
                [$candidate, , $refused, $authored] = $this->passesRepair($tree, $layout, $options, $losses, recoverGroups: true);
            } finally {
                $this->authoredGroupForm = $previous;
            }
            $form = $authored ?? $candidate;
            if (!$refused && $this->readsBack($form, $this->trimmedPrint($tree, $layout, $options), $options)) {
                return new WriteResult($form, []);
            }

            return $result;
        }
        $alone = $risk && $groups !== null ? $this->checkedAlone($tree, $layout, $options, $result->source, $groups) : null;
        if ($alone !== null && ($alone === $parsed || $this->readsBack($alone, $this->trimmedPrint($tree, $layout, $options), $options))) {
            return new WriteResult($alone, []);
        }

        return $this->checkedGroups($tree, $layout, $options, $result->source, $groups, $parsed, $risk);
    }

    /**
     * C2-W-088 checks the whole group before accepting a loss from an isolated leaf.
     * Keep the local finding if a group refused repair or the restored source changes the tree.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     */
    private function recoverableLoss(WriteResult $local): bool
    {
        return array_diff($local->codes(), ['field-unspellable', 'structure-unspellable']) === [];
    }

    /**
     * C2-W-133 where the kinds of the bare form do not settle and every block is plain: each group is written as a
     * document of its own, as carve-js repairs group by group, and the join is read back once.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}>|null $groups The group ranges of the local write.
     * @param string|null $parsed
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function settledAlone(
        Node $tree,
        ?Layout $layout,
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, mixed> $options
     */
    private function plainGroups(Node $tree, array $options): bool
    {
        $children = $this->nodeRead->childList($tree);
        if (count($children) < 2 || isset($options['extensions'])) {
            return false;
        }
        foreach ($children as $child) {
            if (!$this->plain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A parsed document of independent groups can keep their canonical forms without first writing the whole tree.
     * Each distinct group is checked by the same alone writer used after the local write, and the join reads back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function canonicalRepeatedGroups(
        Node $tree,
        ?Layout $layout,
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
                    $sub = $this->nodeRead->withChildren($tree, [$child]);
                    [, $captures] = $this->recording(fn (): array => $this->localWrite($sub, $subLayout, $options, false), false);
                    [$local, $ranges] = $captures[0] ?? ['', null];
                    $text = $ranges === null || count($ranges) !== 1 ? null
                        : substr($local, $ranges[0][2], $ranges[0][3] - $ranges[0][2]);
                    $form = $text === null ? null
                        : $this->aloneForm($sub, $subLayout, $options, $text, 0, true, [$texts[$at], $verbatim]);
                    $forms[$key] = $form === null ? null
                        : rtrim($this->writeLossChecked($sub, $subLayout, $options, new WriteResult($form . "\n", []))->source, "\n");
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     *
     * @return array{array<int, \MarkupCarve\Carve\Ast\Node>, array<int, string>, array<int, string>}|null
     */
    private function canonicalGroupInputs(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?array
    {
        $children = array_values($this->nodeRead->childList($tree));
        $fields = array_filter($this->nodeRead->fields($tree), static fn ($value): bool => $value !== null);
        if (
            $parsed === null || $layout === null || $this->inGroups || $this->lossTarget !== null
            || array_diff(array_keys($fields), ['type', 'astVersion', 'children', 'srcByteLength', 'stages']) !== []
            || count($children) < 32 || strlen($parsed) < 4096
            || !$this->plainGroups($tree, $options)
        ) {
            return null;
        }
        if ($layout->bytes() !== $parsed) {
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
            $kinds[$at] = hash('xxh128', $this->compare->fingerprint($child) . "\0" . $texts[$at]);
        }

        return count(array_unique($kinds)) * 2 > count($children) ? null : [$children, $texts, $kinds];
    }

    /**
     * The sidecar facts that can change a group's bytes, without positions in the whole source. A group's own source
     * bytes and tree are separate parts of the key.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array<string, array<\MarkupCarve\Carve\Layout\OptionSpelling|\MarkupCarve\Carve\Layout\SourceFormat|array<\MarkupCarve\Carve\Layout\LayoutWrap>|string|int|bool|null>>
     */
    private function groupFactsKey(?Layout $layout): array
    {
        $facts = [];
        foreach ($this->facts($layout) as $path => $entry) {
            $facts[$path] = [
                $entry->bare, $entry->continuationLines, $entry->fenced, $entry->hardBreakOpener, $entry->headerRows,
                $entry->sourceFormat, $entry->wraps, $entry->rawRef, $entry->optionSpelling,
            ];
        }

        return $facts;
    }

    /**
     * The source spans of top-level blocks with one blank line between each pair. A block with a different boundary
     * needs the whole-document writer to decide its group.
     *
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param string $source
     * @param int $count
     *
     * @return array<int, array{int, int}>|null
     */
    private function separateSourceGroups(Layout $layout, int $count, string $source): ?array
    {
        $spans = [];
        foreach ($layout->nodes as $entry) {
            if (preg_match('~^/children/(\d+)$~', $entry->path, $match) !== 1) {
                continue;
            }
            $at = (int)$match[1];
            if ($at >= $count || isset($spans[$at]) || $entry->startOffset === null || $entry->endOffset === null) {
                return null;
            }
            $spans[$at] = [$entry->startOffset, $entry->endOffset];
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $source The local write.
     * @param array<int, array{int, int, int, int, bool}>|null $groups Its group ranges.
     * @param string|null $parsed
     * @param bool $risk Whether a group carries round risk.
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null
     */
    private function checkedGroups(
        Node $tree,
        ?Layout $layout,
        array $options,
        string $source,
        ?array $groups,
        ?string $parsed,
        bool $risk,
    ): ?WriteResult {
        $children = array_values($this->nodeRead->childList($tree));
        $kept = $risk && $groups !== null ? $this->keptGroups($children, $groups, $source) : null;
        if ($kept === null) {
            return null;
        }
        [$keep, $risky, $map, $expected] = $kept;
        $sub = $this->nodeRead->withChildren($tree, array_values(array_intersect_key($children, $map)));
        $subLayout = $layout === null ? null : $this->remapRoot($layout, $map);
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $source The local write.
     * @param array<int, array{int, int, int, int, bool}> $groups
     * @param array<int, true>|null $risky The groups to write alone, each kept only where its form is its local write
     *   or, for a single block the rounds stop on, its authored source; null for the risky groups of `aloneRisky()`.
     * @param bool $parsed Whether the tree is the parse of its sidecar source, so each group is the parse of its slice.
     */
    private function checkedAlone(
        Node $tree,
        ?Layout $layout,
        array $options,
        string $source,
        array $groups,
        ?array $risky = null,
        bool $parsed = false,
    ): ?string {
        $children = array_values($this->nodeRead->childList($tree));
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
            $sub = $this->nodeRead->withChildren($tree, array_slice($children, $first, $last - $first + 1));
            $subLayout = $this->remapRange($layout, $index, $first, $last);
            // A control comment reads the lines of the whole source around it (`ControlLines::keepAbove()`).
            $authored = $this->authoredGroup($subLayout);
            $key = str_contains($text, 'carve-lint-')
                ? null
                : md5(serialize([
                    $this->text->nodeKeys->inputs($this->nodeRead->childList($sub)), $this->facts($subLayout), $text, $authored,
                ]));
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
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    private function authoredGroup(?Layout $layout): ?string
    {
        $source = $layout?->bytes();
        $from = null;
        $to = null;
        foreach ($layout === null ? [] : $layout->nodes as $entry) {
            if (
                preg_match('~^/children/\d+$~', $entry->path) === 1 && $entry->startOffset !== null
                && $entry->endOffset !== null
            ) {
                $from = min($from ?? $entry->startOffset, $entry->startOffset);
                $to = max($to ?? $entry->endOffset, $entry->endOffset);
            }
        }

        return $source === null || $from === null ? null : substr($source, $from, (int)$to - $from);
    }

    /**
     * The risky groups where there are at least two and every other block is plain, else null.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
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
                $risk = $risk || (($child instanceof Node)
                    && $this->nodeHasRoundRisk($child, false, false));
                $plain = $plain && ($child instanceof Node) && $this->plain($child);
            }
            if (!$risk && !$plain) {
                return null;
            }
            $risky += $risk ? [$g => true] : [];
        }
        foreach ($children as $i => $child) {
            if (
                !isset($grouped[$i])
                && (!$this->plain($child))
            ) {
                return null;
            }
        }

        return count($risky) < 2 ? null : $risky;
    }

    /**
     * The checked form of one risky group written as its own document, null where it reports a loss or writes the
     * group otherwise than the local write of the whole document did.
     *
     * @param \MarkupCarve\Carve\Ast\Node $sub
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $text The group in the local write of the whole document.
     * @param int $last The index of its last block.
     * @param bool $kept Whether the group must keep its local write, or take its authored source where it is one block
     *   the rounds stop on (`settledAlone()`).
     * @param array{string|null, \MarkupCarve\Carve\Layout\Layout|null} $sources The source the group was parsed from, as
     *   `formatWithDiagnostics()` gives it, and the group's part of the layout with the verbatim reference texts.
     */
    private function aloneForm(
        Node $sub,
        ?Layout $layout,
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
