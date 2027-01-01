<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\AttributeQuotes;
use MarkupCarve\Carve\Writer\Check\GroupPassMemo;
use MarkupCarve\Carve\Writer\Check\GroupSource;
use MarkupCarve\Carve\Writer\Check\LintRoundRequests;
use MarkupCarve\Carve\Writer\Check\Node as CheckNode;
use MarkupCarve\Carve\Writer\Check\RoundGroupPasses;
use MarkupCarve\Carve\Writer\Check\RoundGroups;
use MarkupCarve\Carve\Writer\Check\TextLintEscapes;
use MarkupCarve\Carve\Writer\Check\TextRequests;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * The lint round (C2-W-146) after the first write, and what it takes from that write.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteLintRound
{
    /**
     * @var string The start of a quoted value, without which no block needs the test for one.
     */
    private const QUOTED_VALUE = '/=\\\\?["\']/';

    // The group passes of a supplied tree, for the lint round over its read-back.
    private ?RoundGroupPasses $roundPasses = null;

    // The groups of a parsed tree the lint round can leave as they are.
    private ?RoundGroups $roundGroups = null;

    // The tree whose read-back the lint round passes.
    private ?Document $readTree = null;

    // The group passes no kept one stood in for; tests hold their number.
    public int $groupPassesRun = 0;

    /**
     * Whether a proven group skips its pass. Off only in the test that compares both ways.
     */
    public bool $certifiesGroups = true;

    /**
     * The lint round (C2-W-146) over the read-back of `written`: the first write, or its spelling with the escapes the
     * round found. Where the source is known to read back as the tree, the texts of the tree show without that read-back
     * that no text asks for an escape.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param string|null $parsed
     */
    private function lintRound(Node $tree, ?Layout $layout, array $options, WriteResult $written, ?string $parsed): WriteResult
    {
        // Shortcuts can settle a spelling before Stage B. Check its lint requests in the same round as pairs.
        $lint = new TextLintEscapes(($options['alignTables'] ?? false) === true);
        $quotes = $this->quoteBlocks($tree, $written);
        if ($quotes === [] && !$lint->possible($written->source)) {
            return $written;
        }
        $round = $this->lintRequests($tree, $options, $written, $parsed, $lint->pairContext($written->source));
        if ($round->asking === [] && !$round->pairs && $quotes === []) {
            return $written;
        }
        if ($this->roundPasses !== null) {
            $this->roundPasses->inRound = true;
        }
        if ($this->settledUnread($tree, $options, $written, $round)) {
            return $written;
        }
        $read = $this->compare->read($written->source, $options);
        if ($round->core && !$round->same && $round->asking !== []) {
            $round->asking = (new TextRequests($this->nodeRead))->blocks($read, $written->source, $round->asking);
            if ($this->allSettled($this->roundForm($read, $options, $written, $this->blockStarts($read, $round->asking)))) {
                return $written;
            }
        }
        $findings = $lint->findings($written->source, $read, $round->asking);
        $quotesOnly = $findings === [] && !$round->pairs;
        if ($quotesOnly && $quotes === []) {
            return $written;
        }
        if ($written->diagnostics !== [] && ($this->localRanges[0] ?? null) === $written->source) {
            $lint->survivingBlocks($this->localRanges[1] ?? []);
        }
        $asked = array_map(static fn (Diagnostic $finding): int => $finding->range->startOffset ?? 0, $findings);
        $form = $quotesOnly ? $this->quoteForm($read, $written, $quotes) : $this->roundForm($read, $options, $written, $asked);
        $lint->plain = $quotes !== [];

        return $this->allSettled($form) ? $written : $this->markerLintEscapes(
            $tree,
            $options,
            $lint,
            $this->lintPass($tree, $read, $layout, $options, $written, $lint, $round, $form),
        );
    }

    /**
     * The top-level blocks of a lossy write whose text opens a quoted value. The write can keep the local form of such a
     * block, and the read-back takes the repair of the value.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<int, true>
     */
    private function quoteBlocks(Node $tree, WriteResult $written): array
    {
        if ($written->diagnostics === [] || preg_match(self::QUOTED_VALUE, $written->source) !== 1) {
            return [];
        }
        $quotes = new AttributeQuotes();
        $opening = [];
        foreach ($this->maybeQuoted($this->nodeRead->childList($tree), $written->source) as $index => $block) {
            if ($quotes->opensIn([$this->passesMirror($block)])) {
                $opening[$index] = true;
            }
        }

        return $opening;
    }

    /**
     * The blocks of the groups whose source shows a quoted value; all where the groups of the source are not known.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $source
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function maybeQuoted(array $blocks, string $source): array
    {
        [$local, $groups] = $this->localRanges ?? [null, null];
        if ($local !== $source || $groups === null) {
            return $blocks;
        }
        $shown = [];
        foreach ($groups as [$first, $last, $start, $end]) {
            if (preg_match(self::QUOTED_VALUE, substr($source, $start, $end - $start)) === 1) {
                $shown += array_fill($first, $last - $first + 1, true);
            }
        }

        return array_intersect_key($blocks, $shown);
    }

    /**
     * The written source with its groups, of which the round passes only those with a block of `$quotes`; null where the
     * groups do not match the read-back.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<int, true> $quotes
     *
     * @return array{string, array<int, GroupRange>, array<int, true>}|null
     */
    private function quoteForm(Document $read, WriteResult $written, array $quotes): ?array
    {
        [$source, $groups] = $this->localRanges ?? [null, null];
        if ($source !== $written->source || $groups === null) {
            return null;
        }
        $blocks = $this->nodeRead->childList($read);
        $ranges = [];
        $settled = [];
        $next = 0;
        foreach ($groups as [$first, $last, $start, $end, $undecided]) {
            // A block without a spelling is not in the read-back.
            $stop = $next + $last - $first;
            $from = $this->nodeRead->offsets($blocks[$next] ?? null)[0] ?? -1;
            if ($from < $start || ($this->nodeRead->offsets($blocks[$stop] ?? null)[1] ?? $end + 1) > $end) {
                return null;
            }
            $ranges[] = [$next, $stop, $start, $end, $undecided];
            if (array_intersect_key(array_fill($first, $last - $first + 1, true), $quotes) === []) {
                $settled[$next] = true;
            }
            $next = $stop + 1;
        }

        return $next === count($blocks) ? [$written->source, $ranges, $settled] : null;
    }

    /**
     * What is known about the round before any read-back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param string|null $parsed
     * @param bool $pairs
     */
    private function lintRequests(Node $tree, array $options, WriteResult $written, ?string $parsed, bool $pairs): LintRoundRequests
    {
        if (isset($options['extensions']) || !$tree instanceof Document) {
            return new LintRoundRequests(false, false, false, $pairs);
        }
        $requests = new TextRequests($this->nodeRead);
        if ($parsed === $written->source) {
            return new LintRoundRequests(true, true, true, $pairs, $requests->blocks($tree, $written->source));
        }
        if (!$this->provenReadback($tree, $written)) {
            // An import is written without a read-back. A text only a misread would show is no text to escape.
            $silent = $written->diagnostics === [] && $requests->blocks($tree, null) === [];

            return new LintRoundRequests(true, false, false, $pairs, $silent ? [] : null);
        }
        [$local, $groups] = $this->localRanges ?? [null, null];
        $groups = $local === $written->source ? $groups : null;
        $among = $groups === null ? null : $requests->among($written->source, $groups);

        return new LintRoundRequests(true, false, true, $pairs, $requests->blocks($tree, null, $among), $groups);
    }

    /**
     * Whether the round changes nothing, as far as the tree shows it without a read-back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Writer\Check\LintRoundRequests $round
     */
    private function settledUnread(Node $tree, array $options, WriteResult $written, LintRoundRequests $round): bool
    {
        if (!$tree instanceof Document || $round->asking === null) {
            return false;
        }
        if ($round->same) {
            return $this->allSettled($this->roundForm($tree, $options, $written, $this->blockStarts($tree, $round->asking)));
        }

        return $round->groups !== null && $this->settledAsWritten($tree, $written, $round->groups, $round->asking);
    }

    /**
     * Passes the read-back of `written` with its lint requests, and returns the spelling that reads back the same.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes $lint
     * @param \MarkupCarve\Carve\Writer\Check\LintRoundRequests $round
     * @param array{string, array<int, GroupRange>, array<int, true>}|null $form
     */
    private function lintPass(
        Node $tree,
        Document $read,
        ?Layout $layout,
        array $options,
        WriteResult $written,
        TextLintEscapes $lint,
        LintRoundRequests $round,
        ?array $form,
    ): WriteResult {
        // The verified spelling already includes C2-W-151 trimming and extension fallbacks.
        $losses = [];
        $this->readTree = $round->core && $tree instanceof Document ? $tree : null;
        $this->plainKept = false;
        try {
            [$candidate, $lost, , $authored] = $this->passesRepair($read, $layout, $options, $losses, form: $form);
        } finally {
            $this->readTree = null;
        }
        $quoted = $lint->plain;
        $lint->plain = $this->plainKept;
        if ($quoted) {
            $lint->plain = true;
        }
        // A group that only its authored text spells keeps it, so the escapes of the other groups survive.
        $candidate = $authored ?? $candidate;
        if ($lost || $written->diagnostics !== [] || !$lint->sameSpelling($written->source, $candidate)) {
            $retry = $this->compare->read($candidate, $options);
            $candidate = $lint->merge($written, $read, $candidate, $retry, $tree);
        }
        if ($candidate === $written->source) {
            return $written;
        }
        $print = $this->compare->print($round->known && $tree instanceof Document ? $tree : $read);

        return $this->readsBack($candidate, $print, $options) ? new WriteResult($candidate, $written->diagnostics) : $written;
    }

    /**
     * @param array{string, array<int, GroupRange>, array<int, true>}|null $form
     */
    private function allSettled(?array $form): bool
    {
        return $form !== null && count($form[1]) === count($form[2]);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param array<int, true> $blocks
     *
     * @return list<int>
     */
    private function blockStarts(Document $read, array $blocks): array
    {
        $starts = [];
        foreach (array_intersect_key($this->nodeRead->childList($read), $blocks) as $block) {
            $starts[] = $this->nodeRead->offsets($block)[0] ?? 0;
        }

        return $starts;
    }

    /**
     * Whether the round leaves each group of the first write as it is, for a source that is that write and reads back as
     * the tree, so that no read-back is needed to see it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<int, GroupRange> $groups
     * @param array<int, true> $asking
     */
    private function settledAsWritten(Document $tree, WriteResult $written, array $groups, array $asking): bool
    {
        if ($this->roundGroups === null || $written->diagnostics !== [] || $groups === []) {
            return false;
        }
        $asked = [];
        foreach ($groups as [$first, $last, $start]) {
            for ($block = $first; $block <= $last; $block++) {
                if (isset($asking[$block])) {
                    $asked[] = $start;
                }
            }
        }

        return count($this->roundGroups->settled($groups, $tree, $written->source, $asked)) === count($groups);
    }

    /**
     * The written source as the form the round starts from, with its groups and those the round leaves as they are.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read-back of the written source.
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param list<int> $asked The offsets of the requests.
     *
     * @return array{string, array<int, GroupRange>, array<int, true>}|null
     */
    private function roundForm(Document $read, array $options, WriteResult $written, array $asked): ?array
    {
        if ($this->roundGroups === null || $written->diagnostics !== [] || isset($options['extensions'])) {
            return null;
        }
        $ranges = $this->roundGroups->ranges($read, $written->source);

        return $ranges === null ? null : [
            $written->source,
            $ranges,
            $this->roundGroups->settled($ranges, $read, $written->source, $asked),
        ];
    }

    /**
     * The memo of the group passes of one write. It keeps none for a write with extensions, and gives the lint
     * round only those of a write without a layout and an authored source (`plain`).
     */
    private function groupPassMemo(bool $extended, bool $plain, ReadbackScope $scope): GroupPassMemo
    {
        $round = !$extended && $plain && $this->verbatimLayout === null
            && $this->coreSources === null && !$this->noteRetry && !$this->legacyRecovery
            ? $this->roundPasses?->in($scope) : null;

        return new GroupPassMemo(!$extended, $this->coreSources !== null, $round);
    }

    /**
     * Runs the Stage B pass of a group into `w`, or replays the pass `memo` kept for the same group, and returns the
     * lines `recoverOrEscape()` gives.
     *
     * @param \MarkupCarve\Carve\Writer\Check\GroupPassMemo $memo
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\GroupSource|null $source The layout and the authored source of the group.
     * @param array{int, string, bool} $at The index of the group's first block, its bare form and whether it
     *   is written first.
     * @param string|null $authored
     * @param array{int|null, int|null} $span
     * @param bool $recoverGroups
     *
     * @return list<string>|null
     */
    private function passGroup(
        GroupPassMemo $memo,
        WriterState &$w,
        CheckNode $document,
        array $group,
        ?GroupSource $source,
        array $at,
        ?string $authored,
        array $span,
        bool $recoverGroups,
    ): ?array {
        [$index, $bare, $lead] = $at;
        $chars = $w->shared->chars;
        $rewritten = $w->shared->rewritten;
        // A recovered group reads its place in the source.
        $place = $source !== null && $recoverGroups ? null : $memo->place($group, $lead, $index, $bare, $source);
        $roundKey = $recoverGroups ? null : $memo->round?->key($group, $lead, $index, $bare);
        $kept = $memo->replay($place, $w, $group);
        if ($kept !== null || $memo->round?->replay($roundKey, $w)) {
            $this->notesToRetry = $this->notesToRetry || $w->lost !== [];

            return $kept?->authored;
        }
        $this->groupPassesRun++;
        $lines = $this->runGroup($w, $document, $group, [$index, $lead], $authored, $span, $recoverGroups);
        if ($lines === null && !$recoverGroups) {
            $this->roundGroups?->passed($w, $lead);
        }
        // `keepLocalGroup()` reads the place of a group with a loss, so that group is not kept.
        if (!$recoverGroups || $w->lost === []) {
            $memo->record($place, $w, $group, $chars, $rewritten, $lines);
            $memo->round?->record($roundKey, $w, $chars, $rewritten);
        }

        return $lines;
    }
}
