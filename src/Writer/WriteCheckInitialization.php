<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteCheckInitialization
{
    /**
     * @var array<string> Fields whose values a write does not spell as nodes.
     */
    private const NON_NODE_FIELDS = ['attrs', 'metadata', 'data', 'pos', 'segments'];

    /**
     * C2-W-011: a decorative image is written as `![](x)`, so the read-back to compare with holds its empty alt. Null
     * where nothing at or below `$node` changes.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function spelledDecorative(Node $node): ?Node
    {
        $spelled = $this->nodeRead->is($node, NodeType::Image) && $this->nodeRead->bool($node, 'decorative') === true
            && !$this->nodeRead->has($node, 'alt');
        if ($spelled) {
            $node = $this->nodeRead->with($this->nodeRead->without($node, 'decorative'), ['alt' => '']);
        }

        return $this->nodeRead->withEachNode($node, $this->text->keepingBlanks($this->spelledDecorative(...)), self::NON_NODE_FIELDS)
            ?? ($spelled ? $node : null);
    }

    /**
     * `$node` with the attributes at or below it as `AttributeSpelling` gives them; null where nothing changes. Only a tree
     * with a reported value changes, so the writer's other attribute paths share the same spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function spelledAttributeValues(Node $node): ?Node
    {
        $spelled = (new AttributeSpelling($this->nodeRead, $this->coreSources))->of($node);
        $node = $spelled ?? $node;
        $skip = $this->nodeRead->is($node, NodeType::IncludeNode) ? [...self::NON_NODE_FIELDS, 'children'] : self::NON_NODE_FIELDS;
        $copied = $this->text->keepingBlanks($this->spelledAttributeValues(...));

        return $this->nodeRead->withEachNode($node, $copied, $skip) ?? $spelled;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function writeChecked(Node $tree, ?Layout $layout, array $options): WriteResult
    {
        $parsed = $this->parsedSource;
        $this->parsedSource = null;
        $this->sourceForWrite = $parsed;
        $result = $this->separateNoteGroups($tree, $layout, $options, $parsed)
            ?? $this->canonicalRepeatedGroups($tree, $layout, $options, $parsed)
            ?? $this->checkedSoftBreakLines($tree, $layout, $options, $parsed)
            ?? $this->directCappedPass($tree, $layout, $options, $parsed)
            ?? $this->writeCheckedOrdinary($tree, $layout, $options, $parsed);

        if (
            $parsed !== null || $result->diagnostics !== [] || !$this->hasBracketCapRisk($result->source)
            || $this->readsBackAsTree($tree, $result->source, $options)
        ) {
            return $result;
        }
        $rounds = $this->passesResult($tree, $layout, $options, $parsed);
        if ($rounds instanceof WriteResult) {
            return $rounds;
        }
        if ($this->readsBackAsTree($tree, $rounds, $options)) {
            return new WriteResult($rounds, []);
        }

        return $this->unrepaired($tree, new WriteResult($rounds, []), $options);
    }

    /**
     * C2-W-088: a separated group with a note opener takes its own rounds, including the authored-block fallback.
     * The joined form is kept only if the complete document reads back with its reference context.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function separateNoteGroups(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
    {
        $input = $this->separateNoteGroupSpans($tree, $layout, $options, $parsed);
        if ($input === null) {
            return null;
        }
        [$parsed, $spans] = $input;
        $forms = [];
        $joined = [];
        foreach ($spans as [$start, $end]) {
            $text = substr($parsed, $start, $end - $start) . "\n";
            if (!array_key_exists($text, $forms)) {
                $written = $this->formatWithDiagnostics($text, $options);
                $forms[$text] = $written->diagnostics === [] && str_ends_with($written->source, "\n")
                    ? substr($written->source, 0, -1) : null;
            }
            if ($forms[$text] === null) {
                return null;
            }
            // A note in another group does not choose this group's spelling.
            if (!$this->hasNoteOpener($text) && $forms[$text] !== substr($text, 0, -1)) {
                return null;
            }
            $joined[] = $forms[$text];
        }
        $candidate = implode("\n\n", $joined) . "\n";

        return $candidate === $parsed || $this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options)
            ? new WriteResult($candidate, []) : null;
    }

    /**
     * The blank-line-separated paragraphs and their source, where each group can be formatted alone.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     *
     * @return array{string, array<int, array{int, int}>}|null
     */
    private function separateNoteGroupSpans(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?array
    {
        $children = array_values($this->nodeRead->childList($tree));
        if (
            $parsed === null || !$this->hasNoteOpener($parsed) || $layout === null || $this->inGroups || $this->lossTarget !== null
            || count($children) < 2 || !$this->nodeRead->is($tree, NodeType::Document) || isset($options['extensions'])
        ) {
            return null;
        }
        foreach ($children as $child) {
            if ($this->nodeRead->is($child, NodeType::Paragraph)) {
                continue;
            }

            return null;
        }
        if ($layout->bytes() !== $parsed) {
            return null;
        }
        $spans = $this->separateSourceGroups($layout, count($children), $parsed);

        return $spans === null ? null : [$parsed, $spans];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function writeCheckedOrdinary(Node $tree, ?Layout $layout, array $options, ?string $parsed): WriteResult
    {
        $risk = $this->hasRoundRisk($tree);
        $noteSource = $this->noteRoundSource($tree, $layout, $parsed);
        [[$first, $depthCapSeen], $plusEscaped] = $this->tracingPlusEscapes(fn () => $this->text->captureDepthCap(
            fn () => $this->firstWrite($tree, $layout, $options, $risk || $this->plainGroups($tree, $options), $parsed === null),
        ));
        [$result, $localEscapes, $undecided, $localDecided, $pairEscapes, $groups] = $first;
        $risk = $risk || $plusEscaped;
        $localRanges = $this->localRanges;
        $localOwn = $this->localOwn;
        $localSpelling = $this->localSpelling;
        $localSourceForm = $this->localSourceForm(
            $tree,
            $parsed,
            $result,
            $localEscapes,
            $pairEscapes,
            $plusEscaped,
            $undecided,
            $depthCapSeen,
            isset($options['extensions']),
        );
        $cellTicks = $this->cellTicks;
        // C2-I-060: a brace glued before the opener of a node takes the node's mark, so the bare form never reads back,
        // and its backslash gives no kind (C2-W-088). A local write whose only escapes are such braces needs no kind
        // check (carve-js `leavesKind`).
        $gluedNodesOnly = $this->gluedNodesOnly($localEscapes, $undecided, $localDecided, $localOwn);
        // A text line the plan escaped closes its fenced block bare, so the form without escapes does not hold. Where the
        // plan also settles its kinds, the first kind check is decided as the second one is, without a read.
        $bareFails = $this->bareFails($tree, $localEscapes, $undecided, $localOwn);
        // C2-W-088: the backslashes a row's pairing across a pipe gives were placed as the first round places them;
        // where that form reads back, the procedure ends there.
        $marked = $this->localMarks($result, [$localEscapes, $localDecided, $pairEscapes, $localOwn]);
        $early = $this->earlyReadBack(
            $result,
            $tree,
            $layout,
            $options,
            $parsed,
            $undecided,
            $risk,
            $groups,
            $marked,
            $localSourceForm,
        );
        $quoteOnly = $localEscapes === $localDecided && $pairEscapes === [];
        $early = $this->certifiedGeneratedWrite($early, $tree, $layout, $options, $result, $localEscapes, $undecided, $risk, $quoteOnly);
        if ($early !== null) {
            return $early;
        }
        // A local bracket decision is no reported kind when the write without it already reads back as the tree.
        // Check only leaves whose local spelling actually contains an escaped bracket.
        // The bare form without escapes, its group ranges and `$bareRepaired`: the checks below write it once.
        $plainBare = null;
        $wanted = null;
        $localBare = $this->localBareCandidate(
            $tree,
            $layout,
            $options,
            $result,
            $parsed,
            $localOwn,
            $plainBare,
            $wanted,
            $depthCapSeen,
            $risk,
            $undecided,
        );
        if ($localBare !== null) {
            return $localBare;
        }
        $parsedCaret = $this->parsedCaretCandidate($parsed, $result);
        if ($parsedCaret !== null) {
            return $parsedCaret;
        }
        $firstBare = null;
        // The marked candidate of the bare form, which the first round of the repair below would write again.
        $markedBare = null;
        // C2-W-146 places its pair escapes after the procedure of C2-W-088, for pairs of bare marks that stay text, so a
        // write whose escapes are all of these and that reads back reads so bare too: no kind round, no bare read-back.
        $pairPrint = null;
        $pairsOnly = $this->checkedPairsOnly(
            $tree,
            $layout,
            $options,
            $result,
            $localEscapes,
            $pairEscapes,
            $parsed,
            $wanted,
            $pairPrint,
        );
        $kind = $this->checkedKindCandidate(
            $tree,
            $layout,
            $options,
            $result,
            $parsed,
            $noteSource,
            $localEscapes,
            $localOwn,
            $pairsOnly,
            $gluedNodesOnly,
            $bareFails,
            $plainBare,
            $cellTicks,
            $wanted,
            $firstBare,
        );
        if ($kind !== null) {
            return $kind;
        }
        $settled = $this->checkedEarlySettlement(
            $tree,
            $layout,
            $options,
            $result,
            $groups,
            $parsed,
            $risk,
            $undecided,
            $depthCapSeen,
            $localEscapes,
        );
        if ($settled !== null) {
            return $settled;
        }
        // C2-W-124: a local write the heuristics call safe is still read back where the tree is a parse's; one that
        // reads as another tree goes to the rounds.
        $unchecked = !$undecided && !$risk && !(new OwnMarkPair($this->nodeRead))->atRisk($tree, $localEscapes);
        // A form equal to the source the tree was parsed from reads back as that tree, and a tree without ASCII
        // punctuation in its strings takes no escape decision that could misread.
        // Without the source, a braced opener in the text of its span goes to the rounds as a parse's tree does, and any
        // other tree is read back (C2-W-002).
        $local = $localEscapes === [] || $pairsOnly;
        if ($unchecked && $local && $this->readsBackUnread($tree, $parsed, $result, $options)) {
            $procedure = !$this->bareRepeats($tree, $localEscapes, $localOwn, $pairEscapes, $localSpelling, $pairsOnly)
                ? $this->suppliedProcedure($tree, $layout, $options, $result, $localEscapes, $localOwn, $pairEscapes) : null;

            return $procedure ?? $this->uncheckedPruned($result, $parsed, $tree, $layout, $options);
        }
        // C2-W-151: compare the supplied tree after trimming trailing line blanks.
        $removed = [];
        $original = $tree;
        $originalLayout = $layout;
        $treeParts = null;
        $treePrint = null;
        $trimmed = $this->checkedTrimmedTree(
            $tree,
            $layout,
            $options,
            $removed,
            $firstBare,
            $pairPrint,
            $plainBare,
            $result,
            $treeParts,
            $treePrint,
        );
        if ($trimmed !== null) {
            return $trimmed;
        }
        $localRound = $this->checkedLocalRound(
            $tree,
            $layout,
            $options,
            $result,
            $parsed,
            $noteSource,
            $removed,
            $firstBare,
            $markedBare,
            $treePrint,
            $localEscapes,
            $localOwn,
            $pairEscapes,
            $unchecked,
            $undecided,
            $localDecided,
            $pairsOnly,
            $gluedNodesOnly,
            $bareFails,
            $cellTicks,
        );
        if ($localRound instanceof WriteResult) {
            return $localRound;
        }
        [
            $bareSource, $bareRanges, $read, $readPrint, $readParts,
            $markedBare, $localEscapes,
        ] = $localRound;
        $spans = null;
        if (getenv('CARVE_LEGACY_REPAIR') === false) {
            $localForm = $this->localForm($localRanges, $result->source, $removed, $localSpelling !== null);
            $repaired = $this->passesResult(
                $tree,
                $layout,
                $options,
                $parsed,
                $removed,
                $plainBare,
                $localForm,
                $localSourceForm,
            );
            if ($repaired instanceof WriteResult) {
                return $repaired;
            }
            $unsettled = null;
        } else {
            $legacy = $this->legacyRepair(
                $tree,
                $layout,
                $options,
                $result,
                $parsed,
                $removed,
                $firstBare,
                $read,
                $readPrint,
                $readParts,
                $bareSource,
                $bareRanges,
                $treePrint,
                $treeParts,
                $localEscapes ?? null,
                $localOwn,
                $pairEscapes,
                $unchecked,
                $markedBare,
                $original,
                $originalLayout,
                $groups,
            );
            if ($legacy instanceof WriteResult) {
                return $legacy;
            }
            [$repaired, $spans, $unsettled] = $legacy;
        }

        return $this->finishCheckedRepair(
            $repaired,
            $tree,
            $original,
            $originalLayout,
            $options,
            $result,
            $risk,
            $treePrint,
            $cellTicks,
            $unsettled,
            $spans,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param bool $undecided
     * @param string|null $parsed
     * @param bool $risk
     * @param array<int, array{int, int, int, int, bool}>|null $groups The group ranges of the local write.
     * @param array<string, mixed> $marked The paths of the local write's escapes and decisions.
     * @param array{string, array<int, GroupRange>, array<int, true>}|null $localSourceForm
     */
    private function earlyReadBack(
        WriteResult $result,
        Node $tree,
        ?Layout $layout,
        array $options,
        ?string $parsed,
        bool $undecided,
        bool $risk,
        ?array $groups,
        array $marked,
        ?array $localSourceForm,
    ): ?WriteResult {
        $lossReadback = $this->verifiedUnneededEscapes($tree, $layout, $options, $result)
            ?? $this->localLossReadback($tree, $layout, $options, $result, $parsed);
        if ($lossReadback !== null) {
            return $lossReadback;
        }
        $certified = $this->certifiedSourceResult($tree, $layout, $options, $parsed, $localSourceForm);
        if ($certified !== null) {
            return $certified;
        }
        // A stable plain paragraph or independently escaped caret line settles with one read-back. A source with a
        // backslash is not settled here: Stage B may escape reported openers or restore the authored source (C2-W-088).
        if (
            $parsed !== null && $result->diagnostics === [] && !$undecided && !$risk
            && !str_contains($parsed, Atom::ESCAPE) && !str_contains($result->source, '\\{')
            && (
                ($parsed === $result->source && $this->stablePlainParagraph($tree, $parsed))
                || $this->onlyLineCaretEscapes($parsed, $result->source)
            )
        ) {
            if ($this->readsBack($result->source, $this->trimmedPrint($tree, $layout, $options), $options)) {
                return $result;
            }
        }
        // C2-A-175: as in carve-js, a tree that loses only nodes with no spelling is repaired around them.
        if ($this->onlyUnspelledLosses($tree, $result)) {
            return $this->unspelledRepair($tree, $layout, $options, $result, $marked);
        }
        $severalUndecided = $undecided && $groups !== null && count($groups) > 1;
        $crsOnly = $parsed === null && $this->escapesBesideLineEndCrs($tree, $result);
        if ($result->diagnostics !== [] && ($crsOnly || $severalUndecided)) {
            $losses = [];
            [$source, $lost, $refused] = $this->passesRepair($tree, $layout, $options, $losses);
            if (($severalUndecided && $lost) || ($crsOnly && !$refused && $losses === [])) {
                return $this->withLineEndLosses($tree, $result, new WriteResult($source, $this->lossDiagnostics($losses)));
            }
        }
        if ($this->cellKinds && $result->diagnostics === []) {
            $read = $this->readBackResult($result, $tree, $layout, $options, $parsed);
            if ($read !== null) {
                return $read;
            }
        }

        // C2-W-125 case five: the plan placed the escapes the rounds would add one link per round.
        if ($this->localCaseFive && !$undecided && $result->diagnostics === []) {
            return $this->readBackResult($result, $tree, $layout, $options, $parsed);
        }

        // C2-W-088 repairs group by group (carve-php#6119 ruling): where each group alone settles, the whole-document
        // checks after this one are not needed.
        return $risk || $undecided ? $this->settledAlone($tree, $layout, $options, $result, $groups, $parsed) : null;
    }

    /**
     * A text-only paragraph with no pair escape left for C2-W-146.
     */
    private function stablePlainParagraph(Node $tree, string $source): bool
    {
        $blocks = $this->nodeRead->childList($tree);
        if (count($blocks) !== 1 || !$this->nodeRead->is($blocks[0], NodeType::Paragraph)) {
            return false;
        }
        foreach ($this->nodeRead->childList($blocks[0]) as $child) {
            if (!$this->nodeRead->isAny($child, [NodeType::Text, NodeType::SoftBreak])) {
                return false;
            }
        }

        return strpbrk($source, Position::PAIR_STARTS) === false || Text::treePairOpeners($tree, []) === [];
    }

    /**
     * The paths the local write escaped or decided, where it reports a loss.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param list<array<string, mixed>> $marks
     *
     * @return array<string, mixed>
     */
    private function localMarks(WriteResult $result, array $marks): array
    {
        return $result->diagnostics === [] ? [] : array_merge(...$marks);
    }

    /**
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param array<string, array<int, true>> $localDecided
     * @param array<string, mixed> $localOwn
     */
    private function gluedNodesOnly(array $localEscapes, bool $undecided, array $localDecided, array $localOwn): bool
    {
        return $localEscapes !== [] && !$undecided && $localDecided === [] && $localOwn === []
            && !$this->localGluedElsewhere;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param array<string, mixed> $localOwn
     */
    private function bareFails(Node $tree, array $localEscapes, bool $undecided, array $localOwn): bool
    {
        return $this->localClosesFence && $localOwn === [] && !$undecided && $localEscapes !== []
            && RepairPlanner::settlesKinds($tree, $localEscapes, $this->nodeRead);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localOwn
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param string|null $wanted
     * @param bool $depthCapSeen
     * @param bool $risk
     * @param bool $undecided
     */
    private function localBareCandidate(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        ?string $parsed,
        array $localOwn,
        ?array &$plainBare,
        ?string &$wanted,
        bool $depthCapSeen,
        bool $risk,
        bool $undecided,
    ): ?WriteResult {
        if (
            $result->diagnostics !== [] || $this->inGroups || isset($options['linkKeys'])
            || str_contains($result->source, '\\>')
            || (!str_contains($result->source, '\\[') && !str_contains($result->source, '\\*['))
            || $this->hasExtensionNode($tree) || $this->textHoldsOuterMark($tree, '')
        ) {
            return null;
        }
        if ($localOwn === []) {
            $plainRanges = null;
            $bare = $this->recordedBare($tree, $layout, $options, [], $plainRanges);
            $plainBare = [$bare, $plainRanges, $this->bareRepaired];
        } else {
            $bare = $this->bareSource($tree, $layout, $options, $localOwn);
        }
        if ($bare !== $result->source && !$this->bareRepaired && Text::treePairOpeners($tree, $localOwn) === []) {
            $wanted = $this->trimmedPrint($tree, $layout, $options);
            if ($this->readsBack($bare, $wanted, $options)) {
                return new WriteResult($this->prunedNoteCarets($bare, $wanted, $options, $parsed), []);
            }
            if ($plainBare !== null) {
                // The rounds start from this bare form and read it again.
                $this->compare->pin($bare);
            }
        }

        // A capped, parsed paragraph whose bare form did not settle already needs the group rounds. Run them before
        // the additional local kind checks; a settled group is checked against the whole tree before it is returned.
        return $this->cappedEarlyPasses($tree, $layout, $options, $parsed, $plainBare, $depthCapSeen, $risk, $undecided);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param bool $depthCapSeen
     * @param bool $risk
     * @param bool $undecided
     */
    private function cappedEarlyPasses(
        Node $tree,
        ?Layout $layout,
        array $options,
        ?string $parsed,
        ?array $plainBare,
        bool $depthCapSeen,
        bool $risk,
        bool $undecided,
    ): ?WriteResult {
        $children = $this->nodeRead->children($tree);
        if (
            $parsed === null || !$depthCapSeen || !$risk || $undecided || !is_array($children)
            || count($children) !== 1 || !isset($children[0])
            || !$this->nodeRead->is($children[0], NodeType::Paragraph) || isset($options['extensions'])
        ) {
            return null;
        }
        $rounds = $this->passesResult($tree, $layout, $options, $parsed, [], $plainBare);
        if (!is_string($rounds) || !$this->cappedReadsBack($tree, $rounds, $layout, $options)) {
            return null;
        }

        return new WriteResult($rounds, []);
    }

    /**
     * C2-I-118 only counts openers still on the bracket stack, not earlier closed spans.
     */
    private function hasBracketCapRisk(string $source): bool
    {
        if (substr_count($source, Atom::OPEN) < Tables::INLINE_DEPTH) {
            return false;
        }
        // Inline content ends at a blank line, so the cap needs that many brackets inside one block.
        $blocks = preg_split('/\n[ \t]*\n/', $source) ?: [$source];
        if (max(array_map(static fn (string $block): int => substr_count($block, Atom::OPEN), $blocks)) < Tables::INLINE_DEPTH) {
            return false;
        }
        $depth = 0;
        $codeClosers = str_contains($source, Atom::TICK) ? $this->codeSpanClosers($source) : [];
        for ($at = 0, $length = strlen($source); $at < $length;) {
            $at += strcspn($source, Atom::OPEN . Atom::CLOSE . Atom::ESCAPE . Atom::TICK, $at);
            if ($at >= $length) {
                break;
            }
            $char = $source[$at++];
            if ($char === Atom::ESCAPE) {
                $at++;

                continue;
            }
            if ($char === Atom::TICK) {
                $width = strspn($source, Atom::TICK, $at - 1);
                $at += $width - 1;
                $close = $codeClosers[$at - $width] ?? null;
                if ($close !== null && strcspn($source, "\n", $at, $close - $at) < $close - $at) {
                    // A line break may end the inline block before this apparent closer.
                    return true;
                }
                $at = $close ?? $at;

                continue;
            }
            if ($char === Atom::OPEN) {
                if (++$depth >= Tables::INLINE_DEPTH) {
                    return true;
                }

                continue;
            }
            if ($char === Atom::CLOSE && $depth > 0) {
                $depth--;
            }
        }

        return false;
    }

    /**
     * The next equal-width run closes a code span. Index all runs once so unmatched runs cannot make the probe
     * quadratic, and leave brackets after an unmatched run visible.
     *
     * @return array<int, int> Opener byte offset to closer end offset.
     */
    private function codeSpanClosers(string $source): array
    {
        $closers = [];
        foreach (preg_split('/\n[ \t]*\n/', $source, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$block, $offset]) {
            $runs = [];
            for ($at = strpos($block, Atom::TICK); $at !== false; $at = strpos($block, Atom::TICK, $at + $run)) {
                $run = strspn($block, Atom::TICK, $at);
                $runs[] = [$at, $run];
            }
            $next = [];
            for ($at = count($runs) - 1; $at >= 0; $at--) {
                [$start, $width] = $runs[$at];
                if (isset($next[$width])) {
                    $closers[$offset + $start] = $offset + $next[$width];
                }
                $next[$width] = $start + $width;
            }
        }

        return $closers;
    }

    private function parsedCaretCandidate(?string $parsed, WriteResult $result): ?WriteResult
    {
        if (
            $parsed !== null && $result->diagnostics === []
            && (str_contains($parsed, Atom::NOTE) || str_contains($parsed, Atom::REFERENCE))
            && !str_contains($parsed, '\\[') && !str_contains($parsed, '\\]')
            && !str_contains($parsed, '![') && $this->onlyAddedEscapes($parsed, $result->source, '[](!^')
            && substr_count($result->source, '\\^ ') === substr_count($parsed, '\\^ ')
        ) {
            return new WriteResult(str_ends_with($parsed, "\n") ? $parsed : $parsed . "\n", []);
        }

        return null;
    }

    /**
     * A note opener in the parsed source can leave local bracket decisions that the group rounds must compare.
     */
    private function hasNoteOpener(?string $parsed): bool
    {
        return $parsed !== null && (str_contains($parsed, Atom::NOTE) || str_contains($parsed, Atom::REFERENCE));
    }

    /**
     * A note opener in every separate block can affect each block's local escape decisions.
     * A note in only one of several blocks does not change the rounds of its neighbors.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param string|null $parsed
     */
    private function noteRoundSource(Node $tree, ?Layout $layout, ?string $parsed): bool
    {
        if ($parsed === null || !$this->hasNoteOpener($parsed)) {
            return false;
        }
        $count = count($this->nodeRead->childList($tree));
        if ($count <= 1) {
            return substr_count(rtrim($parsed, "\n"), "\n") === 0;
        }
        $spans = $layout === null ? null : $this->separateSourceGroups($layout, $count, $parsed);
        if ($spans === null) {
            return false;
        }
        foreach ($spans as [$start, $end]) {
            $part = substr($parsed, $start, $end - $start);
            if (!$this->hasNoteOpener($part) || str_contains($part, "\n")) {
                return false;
            }
        }

        return true;
    }
}
