<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\AffectedLeaves;
use MarkupCarve\Carve\Writer\Check\AuthoredSlots;
use MarkupCarve\Carve\Writer\Check\BlankCrLines;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteLocalAndUnspelledRepair
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_RUBY_SMALL_CAPS = [NodeType::Ruby, NodeType::SmallCaps];

    /**
     * @phpstan-param BareRead|null $firstBare
     * @phpstan-param MarkedBare|null $markedBare
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param bool $noteSource
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int>> $removed
     * @param array<mixed>|null $markedBare
     * @param array<mixed>|null $firstBare
     * @param string $treePrint
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param array<string, array<int, true>> $pairEscapes
     * @param bool $undecided
     * @param bool $unchecked
     * @param array<string, array<int, true>> $localDecided
     * @param bool $cellTicks
     * @param bool $bareFails
     * @param bool $gluedNodesOnly
     * @param bool $pairsOnly
     *
     * @return array{
     *     string|null,
     *     array<int, array{int, int, int, int, bool}>|null,
     *     \MarkupCarve\Carve\Ast\Node\Document|null,
     *     string|null,
     *     array<string, string>|null,
     *     MarkedBare|null,
     *     array<string, array<int, true>>|null
     * }|\MarkupCarve\Carve\Writer\WriteResult
     */
    private function checkedLocalRound(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?string $parsed,
        bool $noteSource,
        array $removed,
        ?array $firstBare,
        ?array $markedBare,
        string $treePrint,
        array $localEscapes,
        array $localOwn,
        array $pairEscapes,
        bool $unchecked,
        bool $undecided,
        array $localDecided,
        bool $pairsOnly,
        bool $gluedNodesOnly,
        bool $bareFails,
        bool $cellTicks,
    ): WriteResult|array {
        $local = $localEscapes === [] || $pairsOnly;
        // C2-W-088: where the local plan placed escapes, only the passes settle the tree; the bare read-back and its
        // marked candidate below serve the local form and the legacy repair alone.
        if (!$local && getenv('CARVE_LEGACY_REPAIR') === false) {
            return [null, null, null, null, null, $markedBare, $localEscapes];
        }
        [$bareSource, $bareRanges, $read, $readPrint, $readParts] = $this->checkedInitialBare(
            $tree,
            $layout,
            $options,
            $removed,
            $firstBare,
            $localEscapes,
            $pairsOnly,
            $gluedNodesOnly,
            $unchecked,
            $undecided,
            $localDecided,
            $bareFails,
        );
        $needsKindRound = (new OwnMarkPair($this->nodeRead))->atRisk($tree, $localEscapes);
        if ($read !== null && $bareSource !== null && $readPrint !== $treePrint) {
            $bare = $this->markedCandidate($tree, $layout, $options, [], $bareSource);
            $markedBare = [$bareSource, $bare];
            $bareCompared = $this->compare->compare($bare, $read, $tree, $treePrint, false);
            $reported = $bareCompared['openers'];
            $needsKindRound = $needsKindRound
                || RepairPlanner::expandedKindEscapes($this->nodeRead, $tree, $reported, $localEscapes) !== $localEscapes;
            // C2-W-088, C2-W-125: a span the parse reads on a node's own opener with another extent is that node, which
            // reports nothing; the rounds repair it, not the local heuristics.
            $needsKindRound = $needsKindRound || ($reported === [] && $bareCompared['moved'] !== []);
            unset($bareCompared, $bare);
        }
        $noteRound = $noteSource && $localDecided !== [];
        if ($local && !$needsKindRound && !$noteRound && $unchecked) {
            $procedure = $parsed === null && $removed === []
                ? $this->suppliedProcedure($tree, $layout, $options, $result, $localEscapes, $localOwn, $pairEscapes, $treePrint)
                : null;
            if ($procedure !== null) {
                return $procedure;
            }
            // The record is rebuilt where the rounds need it, so the read-back does not hold it beside a second tree.
            // So are the bare read-back and its marked candidate.
            unset($localEscapes);
            $read = null;
            $markedBare = null;
            if ($pairsOnly || $this->readsBack($result->source, $treePrint, $options)) {
                return $this->withPrunedNoteCarets($result, $treePrint, $options, $parsed);
            }
        }

        return [
            $bareSource, $bareRanges, $read, $readPrint, $readParts,
            $markedBare, $localEscapes ?? null,
        ];
    }

    /**
     * @phpstan-param BareRead|null $firstBare
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int>> $removed
     * @param array<mixed>|null $firstBare
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param bool $unchecked
     * @param bool $gluedNodesOnly
     * @param bool $pairsOnly
     * @param array<string, array<int, true>> $localDecided
     * @param bool $bareFails
     *
     * @return array{
     *     string|null, array<int, GroupRange>|null, \MarkupCarve\Carve\Ast\Node\Document|null,
     *     string|null, array<string, string>|null
     * }
     */
    private function checkedInitialBare(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        array $removed,
        ?array $firstBare,
        array $localEscapes,
        bool $pairsOnly,
        bool $gluedNodesOnly,
        bool $unchecked,
        bool $undecided,
        array $localDecided,
        bool $bareFails,
    ): array {
        $bareSource = null;
        $bareRanges = null;
        $read = null;
        $readPrint = null;
        $readParts = null;
        $needsKindRound = false;
        if (
            $localEscapes !== [] && !$pairsOnly && !$gluedNodesOnly
            && ($this->takesLocalForm($unchecked, $undecided, $localDecided) || $undecided)
            && ($undecided || !($bareFails || RepairPlanner::settlesKinds($tree, $localEscapes, $this->nodeRead)))
        ) {
            // Without trimmed line-end blanks the tree is the one the first bare read-back was taken of.
            if ($removed === [] && $firstBare !== null) {
                [$bareSource, $read, $readPrint, $readParts, , $bareRanges] = $firstBare;
            } else {
                $bareSource = $this->recordedBare($tree, $layout, $options, [], $bareRanges);
                $read = $this->compare->read($bareSource, $options);
                [$readPrint, $readParts] = $this->compare->parts($read);
            }
        }

        return [$bareSource, $bareRanges, $read, $readPrint, $readParts];
    }

    /**
     * @param string|null $repaired
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $original
     * @param \MarkupCarve\Carve\Layout\Layout|null $originalLayout
     * @param array<string, mixed> $options
     * @param string|null $unsettled
     * @param bool $cellTicks
     * @param string $treePrint
     * @param bool $risk
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, string, string, string}>|null $spans
     */
    private function finishCheckedRepair(
        ?string $repaired,
        AstNode $tree,
        AstNode $original,
        ?Layout $originalLayout,
        array $options,
        WriteResult $result,
        bool $risk,
        string $treePrint,
        bool $cellTicks,
        ?string $unsettled,
        ?array $spans,
    ): WriteResult {
        $fallback = null;
        if ($repaired === null) {
            // C2-W-125, case eight: the conservative form escapes the bracket of every `^[`, which lets a caret pair the
            // span of a text `^[` keeps ordinary open.
            if ($cellTicks && !RepairPlanner::hasTextNoteBeforeCaretPair($this->nodeRead, $tree)) {
                // The local write left the cell backticks to the rounds, so the conservative form stands where they stop.
                $result = $this->conservativeWrite($original, $originalLayout, $options, $treePrint)[0];
                $fallback = $this->conservativeFallback($result, $risk, $original, $treePrint, $options);
            }

            return $this->unrepairedOr($fallback, $tree, $unsettled === null ? $result : new WriteResult($unsettled, []), $options);
        }

        $repaired = $this->prunedEmptyLabelBrackets($repaired, $treePrint, $options, $spans);

        return new WriteResult($repaired, []);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $pairEscapes
     * @param string|null $pairPrint
     * @param string|null $wanted
     * @param string|null $parsed
     */
    private function checkedPairsOnly(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $localEscapes,
        array $pairEscapes,
        ?string $parsed,
        ?string &$wanted,
        ?string &$pairPrint,
    ): bool {
        $pairsOnly = $localEscapes !== [] && $result->diagnostics === []
            && $this->onlyPairEscapes($tree, $localEscapes, $pairEscapes, $result->source)
            && ($parsed === null || !$this->mayTakeBare($tree, $localEscapes, $parsed))
            // C2-W-146 reads the pairs of a whole run of text and soft breaks, as lint does on the written source.
            && Text::treePairOpeners($tree, []) == $localEscapes;
        $pairPrint = null;
        if ($pairsOnly) {
            $pairPrint = $wanted ??= $this->trimmedPrint($tree, $layout, $options);
            $pairsOnly = $this->readsBack($result->source, $pairPrint, $options);
        }

        return $pairsOnly;
    }

    /**
     * @phpstan-param BareRead|null $firstBare
     *
     * @param-out string $treePrint
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int>> $removed
     * @param array<mixed>|null $firstBare
     * @param string|null $pairPrint
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, string>|null $treeParts
     * @param string|null $treePrint
     */
    private function checkedTrimmedTree(
        AstNode &$tree,
        ?Layout &$layout,
        array $options,
        array &$removed,
        ?array $firstBare,
        ?string $pairPrint,
        ?array $plainBare,
        WriteResult $result,
        ?array &$treeParts,
        ?string &$treePrint,
    ): ?WriteResult {
        $tree = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
        $layout = LineEndBlanks::remapLayout($layout, $removed);
        // `trimmedPrint()` of the supplied tree, which the first bare read-back compared with.
        $treeParts = null;
        $preprint = $firstBare[4] ?? $pairPrint;
        if ($preprint === null) {
            // The session's prints keep this hash for `trimmedPrint()` of the same trimmed tree later in the call.
            [$treePrint, $treeParts] = $tree instanceof Document ? $this->compare->parts($tree) : RepairPlanner::readPrints($tree);
        } else {
            $treePrint = $preprint;
        }
        // A nested link does not split the bracket pairs of the text around it. At the inline depth cap, the local
        // plan can still propose escapes for those pairs; C2-W-088 ends after round one if its bare form reads back.
        $knownBare = null;
        if ($removed === [] && $plainBare !== null) {
            $knownBare = [$plainBare[0], $firstBare !== null && $firstBare[0] === $plainBare[0] ? $firstBare[2] === $treePrint : null];
        }
        $bareNestedLink = $this->bareNestedLink($tree, $layout, $options, $treePrint, $result->source, $knownBare);
        if ($bareNestedLink !== null) {
            return $bareNestedLink;
        }

        return null;
    }

    /**
     * C2-W-089 (carve-js `writeDocument` on the repair path): each top-level group the bare write gives is written
     * through `Check\Passes`, and the forms take the ranges of their groups in the bare source, so the blank lines
     * between groups stay those of the block writer. With the form comes whether a group lost a node.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $losses Takes the losses of each group.
     * @param array{\MarkupCarve\Carve\Writer\WriteResult, array<string, mixed>}|null $local The local write of a tree
     *   that loses only nodes with no spelling and the paths it marked, whose groups `unspelledSettled()` may keep bare.
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, array<int, true>|null}|null $form A source with its
     *   group ranges and the groups, by first block, that keep their range in it; the bare write is not made.
     * @param array{string, array<int, array{int, int, int, int, bool}>, bool}|null $localForm The local write, its groups
     *   and whether it recorded every backslash it wrote.
     * @param bool $recoverGroups Use each verified fallback independently when checking line endings.
     *
     * @return array{string, bool, bool, string|null, bool} The source, whether a group lost a node or field, whether one
     *   refused, the authored fallback, and whether Stage B already verified the exact returned source.
     */
    private function passesRepair(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        array &$losses = [],
        ?array $local = null,
        ?array $form = null,
        ?array $localForm = null,
        bool $recoverGroups = false,
    ): array {
        $plainWrite = $layout === null && !isset($options['extensions']);
        $ranges = null;
        [$bare, $ranges, $settled, $standIn] = $this->passesStart($form, $localForm, $plainWrite)
            ?? [$this->recordedBare($tree, $layout, $options, [], $ranges), $ranges, null, false];
        $children = array_values($this->nodeRead->childList($tree));
        $document = $this->passesMirror($tree);
        $nodes = $document->children();
        $read = fn (string $source): Document => $this->compare->read($source, $options);
        $settled ??= $local !== null && $ranges !== null
            ? $this->unspelledSettled($tree, $layout, $options, $local[0], $local[1], $bare, $ranges)
            : $this->bareSettledGroups($tree, $plainWrite, $read, [$bare, $ranges, $standIn], $localForm, $nodes);
        $ranges ??= $children === [] ? [] : [[0, count($children) - 1, 0, strlen($bare), false]];
        [$scope, $foldedScope] = $this->passesScope($children, $options);
        $parseOptions = isset($options['extensions']) ? ['extensions' => $options['extensions']] : [];
        $joined = '';
        $joinedAuthored = '';
        $authoredUsed = false;
        $authoredMissing = false;
        $at = 0;
        $written = false;
        $lost = false;
        $refused = false;
        $verifiedSource = null;
        $checked = true;
        $layoutIndex = $this->layoutIndex($layout);
        $verbatimIndex = $this->layoutIndex($this->verbatimLayout);
        $authored = $this->authoredSource($layout);
        $sourceBytes = $authored !== null ? strlen($authored) : 0;
        $blockSpans = $this->authoredSpans($children, $ranges, $layout, $parseOptions);
        $planWhy = $this->passesPlanWhy($tree, $layout, $options, $children, $nodes, $authored);
        $charged = 0;
        $rewritten = 0;
        $groupMemo = $this->groupPassMemo($plainWrite && $authored === null);
        foreach ($ranges as [$first, $last, $start, $end]) {
            if (isset($settled[$first])) {
                $checked = false;
                $joined .= substr($bare, $at, $end - $at);
                $joinedAuthored .= substr($bare, $at, $end - $at);
                $at = $end;
                $written = $written || $end > $start;

                continue;
            }
            $w = $this->passesGroupState(
                $layout,
                $layoutIndex,
                $verbatimIndex,
                $options,
                $first,
                $last,
                $sourceBytes,
                strlen($joined) + $end - $start,
                $charged,
                $rewritten,
                $scope,
                $foldedScope,
                $parseOptions,
                $authored,
                $planWhy,
            );
            $groupNodes = array_slice($nodes, $first, $last - $first + 1);
            $span = $this->authoredExtent($blockSpans, $first, $last);
            // The whole-document write already guarded line one against frontmatter and a leading BOM.
            $guarded = !$written && $start === 1 && $bare[0] === "\n";
            $authoredLines = $this->passGroup(
                $groupMemo,
                $w,
                $document,
                $groupNodes,
                [$first, $end - $start, !$written && !$guarded],
                $authored,
                $span,
                $recoverGroups,
            );
            $verifiedSource = $w->verifiedStageBSource;
            $checked = $checked && $w->lintChecked;
            $charged = $w->shared->chars;
            $rewritten = $w->shared->rewritten;
            $lost = $lost || $w->lost !== [];
            $refused = $refused || $w->refused() || $w->exhausted();
            array_push($losses, ...$w->lossLog);
            $between = substr($bare, $at, $start - $at);
            $form = implode("\n", $w->lines);
            $between = $this->firstGroupGap($between, $w->blankFirst, $written, $guarded, $form);
            // A standalone group can need a line-one guard that the document's existing gap already supplies.
            $joined .= $between . $this->groupFormAfterGap($form, $between);
            $authoredGroup = $authoredLines === null ? $form : implode("\n", $authoredLines);
            $joinedAuthored .= $between . $this->groupFormAfterGap($authoredGroup, $between);
            $authoredUsed = $authoredUsed || $authoredLines !== null;
            $authoredMissing = $authoredMissing || ($authoredLines === null && $w->lost !== []);
            $at = $end;
            $written = $written || $w->lines !== [];
        }

        $authoredForm = $authoredUsed && !$authoredMissing ? $joinedAuthored . substr($bare, $at) : null;
        $this->authoredGroupForm = $authoredForm ?? $this->authoredGroupForm;

        $source = $joined . substr($bare, $at);
        $this->rememberLintCheck($source, $checked, $lost, $refused, $authoredUsed);

        return [$source, $lost, $refused, $authoredForm, $verifiedSource !== null && $source === $verifiedSource && !$authoredUsed];
    }

    /**
     * C2-W-088 (carve#7872): a group the Stage B fallback left with a loss can take its authored source where that reads
     * back, whose lines are returned; only where it does not, the deferred kind rescue runs, and a rescue that reads back
     * takes the losses back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param string|null $authored
     * @param array{int|null, int|null} $span The byte span of the group's blocks in the authored source.
     *
     * @return list<string>|null
     */
    private function deferredKindRescue(WriterState $w, array $group, bool $first, ?string $authored, array $span): ?array
    {
        if ($w->lost === []) {
            $w->deferredRescue = null;

            return null;
        }
        $early = $authored !== null && (new AffectedLeaves($w))->any($group);
        $lines = $early
            ? $this->recoverGroup($w, $group, $first, $authored, $span) : null;
        if ($lines !== null) {
            $w->deferredRescue = null;

            return $lines;
        }
        // Where a sign needs a backslash that no parse reports, a loss-free authored spelling comes first (CC-8484).
        if (!$early && $authored !== null && $w->rescuesSigns()) {
            $lines = $this->recoverGroup($w, $group, $first, $authored, $span, slotsOnly: true);
            if ($lines !== null) {
                $w->deferredRescue = null;

                return $lines;
            }
        }
        if ($w->deferredRescue !== null && $w->passes()->deferredKindRescue($group, $first)) {
            $w->lossLog = [];
            $w->lost = [];
            $w->lostKeys = [];
        } elseif (!$early && $authored !== null) {
            return $this->recoverGroup($w, $group, $first, $authored, $span, slotsOnly: true);
        }

        return null;
    }

    /**
     * The lines of the authored source of the group's blocks where they read back as the group (carve-js
     * `authoredGroupReadsBack`), else null.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param string $authored
     * @param array{int|null, int|null} $span
     * @param bool $slotsOnly Keep whole-group fallback limited to the original block leaves.
     *
     * @return list<string>|null
     */
    private function recoverGroup(WriterState $w, array $group, bool $first, string $authored, array $span, bool $slotsOnly = false): ?array
    {
        [$start, $end] = $span;
        if ($start === null || $end === null || $start < 0 || $end > strlen($authored) || $end <= $start) {
            return null;
        }
        $text = str_replace("\r\n", "\n", substr($authored, $start, $end - $start));
        // C2-W-016: a CR at a line end has no writer spelling, even in an authored fallback.
        if ($this->endsLineInCr($text)) {
            return null;
        }
        $slots = new AuthoredSlots();
        $slots->collect($w, $group, $text, $this->authoredContent(...));
        if ($slots->content !== []) {
            $lines = $w->passes()->recoveredLines($group, $first, $slots);
            if ($lines !== null) {
                return $lines;
            }
        }
        if ($slotsOnly || (new BlankCrLines())->written($w)) {
            return null;
        }
        $written = $this->authoredLeafLines($w, $text) ?? $w->lines;
        $lines = explode("\n", preg_replace('/\n$/', '', $text) ?? $text);
        $same = count($lines) === count($written);
        foreach ($lines as $at => $line) {
            $lines[$at] = $this->authoredLine($line, $same ? $written[$at] : null);
        }
        $parsed = Compare::parseChunk($w, ($first ? '' : "\n") . implode("\n", $lines) . "\n");

        return $w->roundState()->groupEqual($group, $parsed->children()) ? $lines : null;
    }

    private function endsLineInCr(string $text): bool
    {
        return preg_match('/\r[ \t]*(?:\n|$)/', $text) === 1;
    }

    /**
     * An authored line as the fallback writes it: no blank ends it but the one space of a hard break behind an odd run of
     * backslashes, and where it differs from the written line only in one run of spaces the written line stands.
     */
    private function authoredLine(string $line, ?string $written): string
    {
        $core = $written === null ? null : rtrim($written, " \t");
        if (
            $core !== null && preg_match('/[ \t]$/', (string)$written) === 1
            && str_ends_with(rtrim($line, " \t"), $core)
        ) {
            return $line;
        }
        // Trailing blanks go, but one stays after an odd backslash run, which escapes it.
        $even = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)[ \t]+$/', '$1', $line) ?? $line;
        $trimmed = preg_replace('/\\\\[ \t]+$/', '\\\\ ', $even) ?? $even;
        if ($written === null) {
            return $trimmed;
        }
        $mismatch = 0;
        $length = min(strlen($trimmed), strlen($written));
        while ($mismatch < $length && $trimmed[$mismatch] === $written[$mismatch]) {
            $mismatch++;
        }
        if ($mismatch === 0) {
            return $trimmed;
        }

        return ltrim(substr($trimmed, $mismatch), " \t") === ltrim(substr($written, $mismatch), " \t") ? $written : $trimmed;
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

    /**
     * The authored source the layout carries (C2-W-133), decoded from base64 where the layout says so.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    private function authoredSource(?Layout $layout): ?string
    {
        return $layout?->bytes();
    }

    /**
     * C2-A-175: whether every loss of the local write is a ruby or small caps, which have no spelling of their own.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     */
    private function onlyUnspelledLosses(AstNode $tree, WriteResult $result): bool
    {
        if ($result->diagnostics === [] || getenv('CARVE_LEGACY_REPAIR') !== false) {
            return false;
        }
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->code->value !== 'structure-unspellable') {
                return false;
            }
            $node = $tree;
            foreach (explode('/', ltrim((string)$diagnostic->path, '/')) as $step) {
                $node = $node === null ? null : $this->nodeRead->step($node, $step);
            }
            if (!$node instanceof AstNode || !in_array($this->nodeRead->kind($node), self::KINDS_RUBY_SMALL_CAPS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The groups the passes would leave as their bare form, by the index of their first block: each block is `plain()`,
     * lost no node, took no escape or decision in the local write, takes no pair escape (C2-W-146) and reads back bare,
     * both in the whole bare form and alone, as a pass reads its group.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param array<string, mixed> $marked
     * @param string $bare
     * @param array<int, array{int, int, int, int, bool}> $ranges
     *
     * @return array<int, true>
     */
    private function unspelledSettled(
        AstNode $tree,
        ?Layout $layout,
        array $options,
        WriteResult $local,
        array $marked,
        string $bare,
        array $ranges,
    ): array {
        $children = $this->nodeRead->childList($tree);
        if ($layout !== null || isset($options['extensions']) || $this->inGroups || !array_is_list($children)) {
            return [];
        }
        $skip = $this->lostBlocks($local);
        // Where every block lost a node, no group skips the passes.
        if ($skip === null || count($skip) === count($children) || !$this->markedBlocks($skip, array_keys($marked))) {
            return [];
        }
        $candidates = $this->bareCandidates($children, $ranges, $skip);
        if ($candidates === []) {
            return [];
        }
        $read = $this->readDocument($bare, $options);
        if (count($this->nodeRead->childList($read)) !== count($children)) {
            return [];
        }
        $treeParts = RepairPlanner::readPrints($tree)[1];
        $readParts = RepairPlanner::readPrints($read)[1];
        $settled = [];
        foreach ($candidates as [$first, $last, $start, $end]) {
            $form = substr($bare, $start, $end - $start);
            if ($this->readsBareGroup($children, $first, $last, $treeParts, $readParts, $form, $options)) {
                $settled[$first] = true;
            }
        }

        return $settled;
    }

    /**
     * Adds the top-level block of each path to `$skip`; false where a path is not inside one.
     *
     * @param array<int, true> $skip
     * @param array<array-key> $paths
     */
    private function markedBlocks(array &$skip, array $paths): bool
    {
        foreach ($paths as $path) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', (string)$path, $m) !== 1) {
                return false;
            }
            $skip[(int)$m[1]] = true;
        }

        return true;
    }

    /**
     * The group ranges whose blocks are all `plain()`, outside `$skip` and take no pair escape (C2-W-146).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, array{int, int, int, int, bool}> $ranges
     * @param array<int, true> $skip
     *
     * @return list<array{int, int, int, int, bool}>
     */
    private function bareCandidates(array $children, array $ranges, array $skip): array
    {
        $candidates = [];
        foreach ($ranges as $range) {
            for ($i = $range[0]; $i <= $range[1]; $i++) {
                $child = $children[$i] ?? null;
                if (isset($skip[$i]) || (!$child instanceof AstNode) || !$this->plain($child)) {
                    continue 2;
                }
            }
            $blocks = array_slice($children, $range[0], $range[1] - $range[0] + 1);
            if (Text::treePairOpeners($this->nodeRead->document($blocks), []) === []) {
                $candidates[] = $range;
            }
        }

        return $candidates;
    }

    /**
     * Whether the blocks `$first` to `$last` read back from the whole bare form, and from their own bare form `$form`
     * read alone.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param int $first
     * @param int $last
     * @param array<string, string> $treeParts
     * @param array<string, string> $readParts
     * @param string $form
     * @param array<string, mixed> $options
     */
    private function readsBareGroup(
        array $children,
        int $first,
        int $last,
        array $treeParts,
        array $readParts,
        string $form,
        array $options,
    ): bool {
        for ($i = $first; $i <= $last; $i++) {
            if (($treeParts['/children/' . $i] ?? null) !== ($readParts['/children/' . $i] ?? '')) {
                return false;
            }
        }
        $alone = $this->readDocument($form . "\n", $options);

        $blocks = array_slice($children, $first, $last - $first + 1);

        return RepairPlanner::readPrints($this->nodeRead->document($blocks))[0]
            === RepairPlanner::readPrints($this->nodeRead->document($this->nodeRead->childList($alone)))[0];
    }

    /**
     * The top-level blocks that hold a loss of the write, null where a loss is not inside one.
     *
     * @return array<int, true>|null
     */
    private function lostBlocks(WriteResult $result): ?array
    {
        $lost = [];
        foreach ($result->diagnostics as $diagnostic) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', (string)$diagnostic->path, $m) !== 1) {
                return null;
            }
            $lost[(int)$m[1]] = true;
        }

        return $lost;
    }
}
