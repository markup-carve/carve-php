<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;
use UnitEnum;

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
     * The fields whose values a write does not spell as nodes.
     *
     * @var array<string>
     */
    private const NON_NODE_FIELDS = ['attrs', 'metadata', 'data', 'pos', 'segments'];

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param array<string, true> $fallbackNodes
     * @param bool $decorative
     */
    private function findAttributeSlotLineFeeds(
        Node|array $value,
        string $path,
        array &$losses,
        array &$fallbackNodes,
        bool &$decorative,
    ): void {
        if ($value instanceof Node || $this->nodeRead->kind($value) instanceof NodeType) {
            $this->findAttributeLineFeeds($value, $path, $losses, $fallbackNodes, $decorative);

            return;
        }
        foreach ($value as $at => $part) {
            if (!$part instanceof Node && !is_array($part)) {
                continue;
            }
            // A text leaf without attributes has no nested node or other field this scan can report.
            if ($part instanceof ReadonlyText && $part->attrs === null) {
                continue;
            }
            if ($part instanceof Node && $this->scalarFields($part)) {
                $decorative = $decorative || $this->nodeRead->bool($part, 'decorative') === true;

                continue;
            }
            if ($part instanceof Node) {
                $step = is_int($at) ? (string)$at : str_replace(['~', '/'], ['~0', '~1'], $at);
                $this->findAttributeLineFeeds($part, $path . '/' . $step, $losses, $fallbackNodes, $decorative);

                continue;
            }
            // A node of scalar fields alone has no fallback, attributes or nodes in it.
            $leaf = $this->nodeRead->kind($part) instanceof NodeType;
            foreach ($leaf ? $part : [] as $field) {
                if (is_array($field)) {
                    $leaf = false;

                    break;
                }
            }
            if (!$leaf) {
                $step = is_int($at) ? (string)$at : str_replace(['~', '/'], ['~0', '~1'], $at);
                $this->findAttributeSlotLineFeeds($part, $path . '/' . $step, $losses, $fallbackNodes, $decorative);
            } elseif ($this->nodeRead->bool($part, 'decorative') === true) {
                $decorative = true;
            }
        }
    }

    /**
     * Whether a node holds no attributes, nodes or other records, as a scalar-only array node.
     */
    private function scalarFields(Node $node): bool
    {
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        foreach ((array)$node as $field) {
            if (is_array($field) || (is_object($field) && !$field instanceof UnitEnum)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-011: a decorative image is written as `![](x)`, so the read-back to compare with holds its empty alt. Null
     * where nothing at or below `$node` changes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    private function spelledDecorative(Node|array $node): Node|array|null
    {
        $spelled = $this->nodeRead->is($node, NodeType::Image) && $this->nodeRead->bool($node, 'decorative') === true
            && !$this->nodeRead->has($node, 'alt');
        if ($spelled) {
            $node = $this->nodeRead->with($this->nodeRead->without($node, 'decorative'), ['alt' => '']);
        }

        return $this->nodeRead->withEachNode($node, $this->spelledDecorative(...), self::NON_NODE_FIELDS)
            ?? ($spelled ? $node : null);
    }

    /**
     * A space for the line feed of each attribute value at or below `$node`; null where there is none. Only a tree with
     * a reported value changes, so the writer's other attribute paths share the same spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    private function spelledAttributeValues(Node|array $node): Node|array|null
    {
        $pairs = $this->nodeRead->keyValues($node);
        $spelled = false;
        foreach ($pairs as $at => [$key, $value]) {
            if (BraceBlock::isKey($key) && str_contains($value, "\n")) {
                $pairs[$at][1] = str_replace("\n", ' ', $value);
                $spelled = true;
            }
        }
        if ($spelled) {
            $node = $this->nodeRead->withKeyValues($node, $pairs);
        }
        $skip = $this->nodeRead->is($node, NodeType::IncludeNode) ? [...self::NON_NODE_FIELDS, 'children'] : self::NON_NODE_FIELDS;

        return $this->nodeRead->withEachNode($node, $this->spelledAttributeValues(...), $skip) ?? ($spelled ? $node : null);
    }

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function writeChecked(Node|array $tree, ?Layout $layout, array $options): WriteResult
    {
        $parsed = $this->parsedSource;
        $this->parsedSource = null;

        return $this->separateNoteGroups($tree, $layout, $options, $parsed)
            ?? $this->canonicalRepeatedGroups($tree, $layout, $options, $parsed)
            ?? $this->writeCheckedOrdinary($tree, $layout, $options, $parsed);
    }

    /**
     * C2-W-088: a separated group with a note opener takes its own rounds, including the authored-block fallback.
     * The joined form is kept only if the complete document reads back with its reference context.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function separateNoteGroups(Node|array $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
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
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     *
     * @return array{string, array<int, array{int, int}>}|null
     */
    private function separateNoteGroupSpans(Node|array $tree, ?Layout $layout, array $options, ?string $parsed): ?array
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
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function writeCheckedOrdinary(Node|array $tree, ?Layout $layout, array $options, ?string $parsed): WriteResult
    {
        $risk = $this->hasRoundRisk($tree);
        $noteSource = $this->noteRoundSource($tree, $layout, $parsed);
        [$first, $depthCapSeen] = $this->text->captureDepthCap(
            fn () => $this->firstWrite(
                $tree,
                $layout,
                $options,
                $risk || $this->plainGroups($tree, $options),
                $parsed === null,
            ),
        );
        [$result, $localEscapes, $undecided, $localDecided, $pairEscapes, $groups] = $first;
        $localOwn = $this->localOwn;
        $localSpelling = $this->localSpelling;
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
        $early = $this->earlyReadBack($result, $tree, $layout, $options, $parsed, $undecided, $risk, $groups, $marked);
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
        $unsettledByKind = false;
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
            $markedBare,
            $unsettledByKind,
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
            $unsettledByKind,
            $depthCapSeen,
        );
        if ($settled !== null) {
            return $settled;
        }
        // C2-W-124: a local write the heuristics call safe is still read back where the tree is a parse's; one that
        // reads as another tree goes to the rounds.
        $unchecked = !$undecided && !$risk;
        // A form equal to the source the tree was parsed from reads back as that tree, and a tree without ASCII
        // punctuation in its strings takes no escape decision that could misread.
        // Without the source, a braced opener in the text of its span goes to the rounds as a parse's tree does, and any
        // other tree is read back (C2-W-002).
        if ($unchecked && $this->readsBackUnread($tree, $parsed, $result, $options)) {
            $procedure = $parsed === null && !$this->bareRepeats($tree, $localEscapes, $localOwn, $pairEscapes, $localSpelling, $pairsOnly)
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
            $markedBare, $localEscapes, $conservativeLater,
        ] = $localRound;
        $spans = null;
        if (getenv('CARVE_LEGACY_REPAIR') === false) {
            $repaired = $this->passesResult($tree, $layout, $options, $parsed, $removed, $plainBare);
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
            $conservativeLater,
            $cellTicks,
            $unsettled,
            $spans,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param bool $undecided
     * @param string|null $parsed
     * @param bool $risk
     * @param array<int, array{int, int, int, int, bool}>|null $groups The group ranges of the local write.
     * @param array<string, mixed> $marked The paths of the local write's escapes and decisions.
     */
    private function earlyReadBack(
        WriteResult $result,
        Node|array $tree,
        ?Layout $layout,
        array $options,
        ?string $parsed,
        bool $undecided,
        bool $risk,
        ?array $groups,
        array $marked,
    ): ?WriteResult {
        // C2-A-175: as in carve-js, a tree that loses only nodes with no spelling is repaired around them.
        if ($this->onlyUnspelledLosses($tree, $result)) {
            return $this->unspelledRepair($tree, $layout, $options, $result, $marked);
        }
        if ($result->diagnostics !== [] && $undecided && $groups !== null && count($groups) > 1) {
            $losses = [];
            [$source, $lost] = $this->passesRepair($tree, $layout, $options, $losses);
            if ($lost) {
                return new WriteResult($source, $this->lossDiagnostics($losses));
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
     * @param array<string, mixed> $localDecided
     * @param array<string, mixed> $localOwn
     */
    private function gluedNodesOnly(array $localEscapes, bool $undecided, array $localDecided, array $localOwn): bool
    {
        return $localEscapes !== [] && !$undecided && $localDecided === [] && $localOwn === []
            && !$this->localGluedElsewhere;
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param array<string, mixed> $localOwn
     */
    private function bareFails(Node|array $tree, array $localEscapes, bool $undecided, array $localOwn): bool
    {
        return $this->localClosesFence && $localOwn === [] && !$undecided && $localEscapes !== []
            && RepairPlanner::settlesKinds($tree, $localEscapes, $this->nodeRead);
    }

    /**
     * @param array<string, mixed> $tree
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
        Node|array $tree,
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
            || !str_contains($result->source, '\\[') || $this->hasExtensionNode($tree)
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
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     * @param array{string, array<int, array{int, int, int, int, bool}>|null, bool}|null $plainBare
     * @param bool $depthCapSeen
     * @param bool $risk
     * @param bool $undecided
     */
    private function cappedEarlyPasses(
        Node|array $tree,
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
            || count($children) !== 1 || !is_array($children[0] ?? null)
            || !$this->nodeRead->is($children[0], NodeType::Paragraph) || isset($options['extensions'])
        ) {
            return null;
        }
        $rounds = $this->passesResult($tree, $layout, $options, $parsed, [], $plainBare);
        if (!is_string($rounds) || !$this->readsBack($rounds, $this->trimmedPrint($tree, $layout, $options), $options)) {
            return null;
        }

        return new WriteResult($rounds, []);
    }

    private function parsedCaretCandidate(?string $parsed, WriteResult $result): ?WriteResult
    {
        if (
            $parsed !== null && $result->diagnostics === []
            && (str_contains($parsed, '^[') || str_contains($parsed, '[^'))
            && !str_contains($parsed, '\\[') && !str_contains($parsed, '\\]')
            && $this->onlyAddedEscapes($parsed, $result->source, '[](!^')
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
        return $parsed !== null && (str_contains($parsed, '^[') || str_contains($parsed, '[^'));
    }

    /**
     * A note opener in every separate block can affect each block's local escape decisions.
     * A note in only one of several blocks does not change the rounds of its neighbors.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param string|null $parsed
     */
    private function noteRoundSource(Node|array $tree, ?Layout $layout, ?string $parsed): bool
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
