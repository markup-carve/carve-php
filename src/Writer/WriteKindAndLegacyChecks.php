<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteKindAndLegacyChecks
{
    /**
     * @phpstan-param BareRead|null $firstBare
     * @phpstan-param MarkedBare|null $markedBare
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param bool $noteSource
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param bool $bareFails
     * @param bool $gluedNodesOnly
     * @param bool $pairsOnly
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param string|null $wanted
     * @param array<mixed>|null $markedBare
     * @param array<mixed>|null $firstBare
     * @param bool $cellTicks
     * @param bool $unsettledByKind
     */
    private function checkedKindCandidate(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?string $parsed,
        bool $noteSource,
        array $localEscapes,
        array $localOwn,
        bool $pairsOnly,
        bool $gluedNodesOnly,
        bool $bareFails,
        ?array $plainBare,
        bool $cellTicks,
        ?string &$wanted,
        ?array &$firstBare,
        ?array &$markedBare,
        bool &$unsettledByKind,
    ): ?WriteResult {
        if (
            $parsed !== null && $this->verbatimLayout === null && $this->checkedKindEligible(
                $tree,
                $result,
                $parsed,
                $localEscapes,
                $pairsOnly,
                $gluedNodesOnly,
                $bareFails,
            )
        ) {
            // C2-W-088: with escapes every form carries, the form without escapes is taken only through `mayTakeBare()`.
            // Elsewhere the procedure form is tried first, and the form without escapes is written only where it fails.
            $ownFirst = $localOwn !== [] && !$this->mayTakeBare($tree, $localEscapes, $parsed);
            if ($ownFirst) {
                $wanted ??= $this->trimmedPrint($tree, $layout, $options);
                $procedure = $this->procedureForm($tree, $layout, $options, $localOwn, $wanted, null);
                if ($procedure !== null) {
                    return $procedure;
                }
            }
            $firstRanges = null;
            if ($plainBare !== null) {
                [$bare, $firstRanges, $bareRepaired] = $plainBare;
            } else {
                $bare = $this->recordedBare($tree, $layout, $options, [], $firstRanges);
                $bareRepaired = $this->bareRepaired;
            }
            // The source the tree was parsed from reads back as that tree, so a bare form equal to it holds unread.
            $sourceBare = $this->parsedBareCandidate(
                $tree,
                $layout,
                $options,
                $bare,
                $bareRepaired,
                $ownFirst,
                $localEscapes,
                $localOwn,
                $parsed,
                $wanted,
            );
            if ($sourceBare !== null) {
                return $sourceBare;
            }
            $readBare = $this->compare->read($bare, $options);
            $wanted ??= $this->trimmedPrint($tree, $layout, $options);
            $firstBare = [$bare, $readBare, ...$this->compare->parts($readBare), $wanted, $firstRanges];
            $bareHolds = $firstBare[2] === $wanted;
            if ($bareHolds && $this->mayTakeBare($tree, $localEscapes, $parsed) && Text::treePairOpeners($tree, []) === []) {
                return new WriteResult($bare, []);
            }
            $procedure = $bareRepaired || $ownFirst || $bare === $parsed ? null
                : $this->procedureForm($tree, $layout, $options, $localOwn, $wanted, [$bare, $readBare, $bareHolds]);
            if ($procedure !== null) {
                return $procedure;
            }
            if (!$bareHolds) {
                $kind = $this->reportedKindCandidate(
                    $tree,
                    $layout,
                    $options,
                    $bare,
                    $readBare,
                    $wanted,
                    $localEscapes,
                    $cellTicks,
                    $noteSource,
                    $markedBare,
                    $unsettledByKind,
                );
                if ($kind !== null) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param bool $ownFirst
     * @param bool $bareRepaired
     * @param string $bare
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param string|null $wanted
     * @param string $parsed
     */
    private function parsedBareCandidate(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        string $bare,
        bool $bareRepaired,
        bool $ownFirst,
        array $localEscapes,
        array $localOwn,
        string $parsed,
        ?string &$wanted,
    ): ?WriteResult {
        if ($bare === $parsed) {
            // With no escape every form carries and no pair escape, the procedure form is this bare form too.
            $noPairs = Text::treePairOpeners($tree, []) === [];
            if (
                $noPairs && ($this->mayTakeBare($tree, $localEscapes, $parsed)
                || (!$bareRepaired && $localOwn === [] && !$this->hasExtensionNode($tree)))
            ) {
                return new WriteResult($bare, []);
            }
            $wanted ??= $this->trimmedPrint($tree, $layout, $options);
            $procedure = $bareRepaired || $ownFirst ? null
                : $this->procedureForm($tree, $layout, $options, $localOwn, $wanted, [$bare, null, true]);
            if ($procedure !== null) {
                return $procedure;
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree
     * @param string $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $bareFails
     * @param bool $gluedNodesOnly
     * @param bool $pairsOnly
     */
    private function checkedKindEligible(
        Node|array $tree,
        WriteResult $result,
        string $parsed,
        array $localEscapes,
        bool $pairsOnly,
        bool $gluedNodesOnly,
        bool $bareFails,
    ): bool {
        return strlen($parsed) < 65536 && $result->diagnostics === [] && $localEscapes !== []
            && !$pairsOnly && !$gluedNodesOnly && !$bareFails && !RepairPlanner::hasTextNoteBeforeCaretPair($this->nodeRead, $tree);
    }

    /**
     * @phpstan-param MarkedBare|null $markedBare
     *
     * @param-out MarkedBare $markedBare
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $bare
     * @param \MarkupCarve\Carve\Ast\Generated\Document $readBare
     * @param string $wanted
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $cellTicks
     * @param bool $noteRound
     * @param array<mixed>|null $markedBare
     * @param bool $unsettledByKind
     */
    private function reportedKindCandidate(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        string $bare,
        Document $readBare,
        string $wanted,
        array $localEscapes,
        bool $cellTicks,
        bool $noteRound,
        ?array &$markedBare,
        bool &$unsettledByKind,
    ): ?WriteResult {
        $marked = $this->markedCandidate($tree, $layout, $options, [], $bare);
        $markedBare = [$bare, $marked];
        $reported = $this->compare->compare($marked, $readBare, $tree, $wanted, false)['openers'];
        $expanded = RepairPlanner::expandedKindEscapes($this->nodeRead, $tree, $reported, $localEscapes);
        $unsettledByKind = $expanded !== $localEscapes;
        if ($unsettledByKind && !$noteRound) {
            $reported = $this->compare->compare($marked, $readBare, $tree, $wanted, false, true)['openers'];
            $expanded = RepairPlanner::expandedKindEscapes($this->nodeRead, $tree, $reported, $localEscapes);
        }
        if ($unsettledByKind && !$noteRound && !$cellTicks && !$this->procedureRisk($tree, $bare)) {
            $byKind = $this->bareSource($tree, $layout, $options, $expanded);
            if (Text::treePairOpeners($tree, $expanded) === [] && $this->readsBack($byKind, $wanted, $options)) {
                return new WriteResult($byKind, []);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     * @param bool $unsettledByKind
     * @param bool $undecided
     * @param bool $risk
     * @param string|null $parsed
     * @param bool $depthCapSeen
     */
    private function checkedEarlySettlement(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?array $groups,
        ?string $parsed,
        bool $risk,
        bool $undecided,
        bool $unsettledByKind,
        bool $depthCapSeen,
    ): ?WriteResult {
        // `writeChecked()` tried the groups alone before the kind check where the tree has round risk or the plan is
        // undecided.
        $settled = match (true) {
            !$unsettledByKind => $this->settled($tree, $layout, $options, $result, $groups, $parsed, $risk),
            $risk || $undecided => null,
            default => $this->settledAlone($tree, $layout, $options, $result, $groups, $parsed),
        };
        if ($settled !== null) {
            return $settled;
        }
        if ($parsed !== null && $risk && !$undecided && !$depthCapSeen && $result->diagnostics === []) {
            $planned = $this->planCandidate($tree, $layout, $options);
            if ($planned !== null) {
                return $planned;
            }
        }
        $children = $this->nodeRead->children($tree);
        if (
            $parsed !== null && $this->simpleBracedSource($parsed) && $result->diagnostics === []
            && is_array($children) && count($children) === 1
            && $this->nodeRead->is($children[0], NodeType::Paragraph)
            && $this->onlyAddedBraceEscapes($parsed, $result->source)
        ) {
            // The local planner added only backslashes to text braces before braced-only marks. Bare ^ and ,
            // are text, so escaping those literal braces cannot change the parsed tree.
            return $result;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int, true>> $seed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param \MarkupCarve\Carve\Writer\RepairPlanner|null $planner
     * @param string $treePrint
     * @param array<string, array<int>> $removed
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     * @param string|null $repaired
     * @param array<int, array{int, int, string, string, string}>|null $spans
     */
    private function legacyPasses(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        array $seed,
        string $treePrint,
        ?RepairPlanner $planner,
        WriteResult $result,
        array $removed,
        ?array &$groups,
        ?string &$repaired,
        ?array &$spans,
    ): ?string {
            $passes = $planner === null ? [] : [$planner];
        if ($repaired === null) {
            // C2-W-088: where the kind rounds end with a node that did not read back, rounds that escape only the
            // reported openers write the group again.
            $openers = (new RepairPlanner($tree, $layout, $options, $seed, $treePrint, $this))->reportedOpenersAfter($planner);
            $passes[] = $openers;
            $repaired = $openers->repair() ?? $this->passSettled($openers, $tree, $options, $treePrint);
            $spans = null;
            if ($repaired === null) {
                // C2-W-125: where every form loses a node, the passes by kind and by reported opener run again and
                // retest the escapes they placed together.
                $byKind = (new RepairPlanner($tree, $layout, $options, $seed, $treePrint, $this))
                    ->chargedAfter($openers)->retestingAfter(null)->twinOf($planner);
                $passes[] = $byKind;
                $repaired = $byKind->repair() ?? $this->passSettled($byKind, $tree, $options, $treePrint);
                if ($repaired === null) {
                    $last = (new RepairPlanner($tree, $layout, $options, $seed, $treePrint, $this))
                        ->reportedOpenersAfter($byKind)->retestingAfter($byKind)->twinOf($openers);
                    $passes[] = $last;
                    $repaired = $last->repair() ?? $this->passSettled($last, $tree, $options, $treePrint);
                }
            }
        }
            // A group keeps the first form whose read-back settles all its blocks.
        $unsettled = $this->legacyJoinedPasses(
            $passes,
            $tree,
            $layout,
            $options,
            $treePrint,
            $result,
            $removed,
            $groups,
            $repaired,
        );

        return $unsettled;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\RepairPlanner> $passes
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param string $treePrint
     * @param array<string, array<int>> $removed
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     * @param string|null $repaired
     */
    private function legacyJoinedPasses(
        array $passes,
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        string $treePrint,
        WriteResult $result,
        array $removed,
        ?array &$groups,
        ?string &$repaired,
    ): ?string {
        $unsettled = null;
        if (count($passes) > 1 && ($repaired === null || end($passes)->resultEscapes() !== null)) {
            $local = null;
            if ($removed === [] && $result->diagnostics === []) {
                $groups ??= $this->recording(
                    fn (): string => $this->localWrite($tree, $layout, $options, false)[0]->source,
                    false,
                )[1][0][1] ?? null;
                $local = $groups === null ? null : [$result->source, $groups];
            }
            [$joined, $holds] = $this->groupPasses($passes, $local, $tree, $layout, $options, $treePrint) ?? [null, false];
            if ($holds) {
                $repaired = $joined;
            } elseif ($repaired === null) {
                $unsettled = $joined;
            }
        }

        return $unsettled;
    }

    /**
     * @phpstan-param BareRead|null $firstBare
     * @phpstan-param MarkedBare|null $markedBare
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int>> $removed
     * @param array<mixed>|null $firstBare
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $read
     * @param string|null $readPrint
     * @param array<string, string>|null $readParts
     * @param string|null $bareSource
     * @param array<int, array{int, int, int, int, bool}>|null $bareRanges
     * @param string $treePrint
     * @param array<string, string>|null $treeParts
     * @param array<string, array<int, true>>|null $localEscapes
     * @param array<string, array<int, true>> $localOwn
     * @param array<string, array<int, true>> $pairEscapes
     * @param bool $unchecked
     * @param array<mixed>|null $markedBare
     * @param array<string, mixed> $original
     * @param \MarkupCarve\Carve\Layout\Layout|null $originalLayout
     * @param array<int, array{int, int, int, int, bool}>|null $groups
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|array{
     *     string|null, array<int, array{int, int, string, string, string}>|null, string|null
     * }
     */
    private function legacyRepair(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?string $parsed,
        array $removed,
        ?array $firstBare,
        ?Document $read,
        ?string $readPrint,
        ?array $readParts,
        ?string $bareSource,
        ?array $bareRanges,
        string $treePrint,
        ?array $treeParts,
        ?array $localEscapes,
        array $localOwn,
        array $pairEscapes,
        bool $unchecked,
        ?array $markedBare,
        \MarkupCarve\Carve\Ast\Node|array $original,
        ?Layout $originalLayout,
        ?array $groups,
    ): WriteResult|array {
        [$glued, $bareSource, $bareRanges, $read, $readPrint, $readParts] = $this->legacyBareRead(
            $tree,
            $layout,
            $options,
            $removed,
            $firstBare,
            $read,
            $readPrint,
            $readParts,
            $bareSource,
            $bareRanges,
        );
        unset($firstBare);
        $seed = $glued;
        $planner = null;
        $scoped = null;
        if ($readPrint === $treePrint) {
            unset($read);
            if ($result->source === $bareSource || (!$unchecked && $this->readsBack($result->source, $treePrint, $options))) {
                // `$localEscapes` is gone where the branch above already tried the procedure form.
                $procedure = $parsed === null && $removed === [] && $result->source !== $bareSource
                    ? $this->suppliedProcedure(
                        $tree,
                        $layout,
                        $options,
                        $result,
                        $localEscapes ?? [],
                        $localOwn,
                        $pairEscapes,
                        $treePrint,
                    )
                    : null;

                return $procedure ?? $this->withPrunedNoteCarets($result, $treePrint, $options, $parsed);
            }
            // C2-W-091: the escapes of the local write can change how the text reads, as an escaped bracket that no
            // longer counts toward the depth limit of C2-I-118. The rounds go on from the local form.
            $local = $removed === [] ? ($localEscapes ?? $this->localWrite($original, $originalLayout, $options, false)[1]) : [];
            foreach ($local as $path => $offsets) {
                $seed[$path] = ($seed[$path] ?? []) + $offsets;
            }
        } else {
            $prints = [$treePrint, $treeParts];
            $scoped = $this->scopedRepair($tree, $layout, $options, $glued, $prints, $bareSource, $bareRanges, $read, $readParts);
            if ($scoped === null) {
                // The first round would write and read this same candidate again. Without glued ticks it is the
                // candidate the kind check above marked.
                $bare = $glued === [] && $removed === [] && $markedBare !== null && $markedBare[0] === $bareSource
                    ? $markedBare[1]
                    : $this->markedCandidate($tree, $layout, $options, $glued, $bareSource);
                $planner = new RepairPlanner($tree, $layout, $options, $glued, $treePrint, $this);
                $planner->startFrom($bare, $this->compare->compare($bare, $read, $tree, $treePrint, false), $readParts, $glued);
                unset($bare);
            }
            unset($read);
        }
        unset($markedBare);
        $spans = null;
        if ($scoped !== null) {
            [$repaired, $spans] = $scoped;
        } else {
            $planner ??= new RepairPlanner($tree, $layout, $options, $seed, $treePrint, $this);
            $repaired = $planner->repair() ?? $this->passSettled($planner, $tree, $options, $treePrint);
        }
        $unsettled = $this->legacyPasses(
            $tree,
            $layout,
            $options,
            $seed,
            $treePrint,
            $planner,
            $result,
            $removed,
            $groups,
            $repaired,
            $spans,
        );

        return [$repaired, $spans, $unsettled];
    }

    /**
     * @phpstan-param BareRead|null $firstBare
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param array<string, array<int>> $removed
     * @param array<mixed>|null $firstBare
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $read
     * @param string|null $readPrint
     * @param array<string, string>|null $readParts
     * @param string|null $bareSource
     * @param array<int, array{int, int, int, int, bool}>|null $bareRanges
     *
     * @throws \LogicException
     *
     * @return array{
     *     array<string, array<int, true>>, string, array<int, GroupRange>|null,
     *     \MarkupCarve\Carve\Ast\Generated\Document, string|null, array<string, string>|null
     * }
     */
    private function legacyBareRead(
        \MarkupCarve\Carve\Ast\Node|array $tree,
        ?Layout $layout,
        array $options,
        array $removed,
        ?array $firstBare,
        ?Document $read,
        ?string $readPrint,
        ?array $readParts,
        ?string $bareSource,
        ?array $bareRanges,
    ): array {
        $glued = RepairPlanner::gluedTicks($this->nodeRead, $tree);
        if ($read === null && $glued === [] && $removed === [] && $firstBare !== null) {
            // The rounds start from the bare form the kind check above wrote and read.
            [$bareSource, $read, $readPrint, $readParts, , $bareRanges] = $firstBare;
        } elseif ($read === null || $glued !== []) {
            $bareSource = $this->recordedBare($tree, $layout, $options, $glued, $bareRanges);
            $read = $this->compare->read($bareSource, $options);
            [$readPrint, $readParts] = $this->compare->parts($read);
        }
        if ($bareSource === null) {
            throw new LogicException('Legacy repair requires a bare source');
        }
        unset($firstBare);

        return [$glued, $bareSource, $bareRanges, $read, $readPrint, $readParts];
    }
}
