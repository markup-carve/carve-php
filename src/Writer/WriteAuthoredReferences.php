<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Node as TreeNode;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteAuthoredReferences
{
    /**
     * C2-W-134: the nearest source and the report, before the structural recovery of `writeWithDiagnostics()`.
     *
     * @param array<string, mixed> $tree A decoded 2.0 tree.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout A layout record (`source-layout.md`).
     * @param array<string, mixed> $options
     * @param bool $readsSupplied False for the importer's own trees (`$readsSupplied`).
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    private function writeOnceWithDiagnostics(
        Node|array $tree,
        ?Layout $layout,
        array $options,
        bool $readsSupplied,
    ): WriteResult {
        $tree = (new WriterInput())->node($tree);
        if (!$tree instanceof Document) {
            throw new InvalidArgumentException('Writer input must be a document');
        }
        // A minimal empty document has no nodes or root fields to audit, and needs only C2-W-022's final line feed.
        if (
            $layout === null && $options === [] && $tree->children === []
            && $tree == new Document([], AstVersion::CURRENT)
        ) {
            return new WriteResult("\n", []);
        }
        // C2-W-011: a root field has no spelling and no effect on the text, so its loss decides no escape of a block.
        $rootLost = new State($this->facts(null), false, false, $this->text, $this->compare);
        $this->rootLosses($tree, $rootLost);
        if ($rootLost->losses !== []) {
            $written = $this->writeWithDiagnostics($this->withoutRootFields($tree), $layout, $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, [...$rootLost->losses, ...$written->diagnostics]));
        }
        $leadBreaks = false;
        $flat = FlatSlots::of($this->nodeRead, $tree, $leadBreaks);
        if ($flat !== null) {
            $flatTree = $this->nodeRead->withChildren($tree, $flat->children);
            $written = $this->writeWithDiagnostics($flatTree, $flat->layout($layout), $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, $flat->losses($written->diagnostics)));
        }
        $lead = $leadBreaks ? new CaptionLeadBreaks($this->nodeRead) : null;
        $leadChildren = $lead?->children($tree);
        if ($lead !== null && $leadChildren !== null) {
            $leadTree = $this->nodeRead->withChildren($tree, $leadChildren);
            $written = $this->writeWithDiagnostics($leadTree, $lead->layout($layout), $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, $lead->losses($written->diagnostics)));
        }

        // A write nested in another, as of an extension body, keeps its own group check.
        $captured = $this->captured;
        $inGroups = $this->inGroups;
        $lossReported = $this->lossReported;
        $outerReadsSupplied = $this->readsSupplied;
        $readPrints = $this->readPrints;
        $trimmedPrints = $this->trimmedPrints;
        $outerReadback = $this->lastWrittenReadback;
        $this->lastWrittenReadback = null;
        $this->readPrints ??= [];
        $this->trimmedPrints ??= [];
        $this->readsSupplied = $readsSupplied && $outerReadsSupplied;
        $this->captured = null;
        $this->inGroups = false;
        try {
            $parsedSource = $this->parsedSource;
            $findings = $this->attributeValueFindings($tree);
            $tree = $this->attributeValuesSpelled($tree, $findings);
            $this->lossReported = $findings->losses !== [];
            // C2-W-088, C2-W-075 (carve-js#5201): the rounds write every reference from the tree, so the escapes
            // outside a reference never depend on its authored spelling; the verbatim texts are taken after them.
            $verbatim = $this->verbatimTexts($tree, $layout, $options);
            $writeLayout = $verbatim === [] ? $layout : $this->withoutRawRefs($layout);
            $outerVerbatim = $this->verbatimLayout;
            $outerSettles = $this->lossSettles;
            $outerAuthored = $this->authoredGroupForm;
            $this->authoredGroupForm = null;
            $this->verbatimLayout = $verbatim === [] ? null : $layout;
            $this->lossSettles = fn (WriteResult $lossy): bool => $this->settledAfterRounds(
                $lossy,
                $verbatim,
                $tree,
                $layout,
                $options,
            )->diagnostics === [];
            try {
                $written = $this->compare->memoized(fn (): WriteResult => $this->text->withLeadMemo(
                    fn (): WriteResult => $this->plan->scoped(
                        fn (): WriteResult => $this->compare->withGlueMemo(
                            fn (): WriteResult => $this->writeLossChecked($tree, $writeLayout, $options),
                        ),
                    ),
                ));
                $written = $this->settledAfterRounds($written, $verbatim, $tree, $layout, $options);
                // The authored group comes last, after the authored leaves (carve-js `settleLosses`).
                $authoredForm = $this->authoredGroupForm();
                if ($authoredForm !== null && $written->diagnostics !== []) {
                    $written = new WriteResult($authoredForm, []);
                }
            } finally {
                $this->verbatimLayout = $outerVerbatim;
                $this->lossSettles = $outerSettles;
                $this->authoredGroupForm = $outerAuthored;
            }

            $written = $this->withAttributeValueLosses($written, $findings->losses, $findings->fallbackNodes);
            $written = $this->withUnreadLosses($written, $tree, $layout, $options);
            $written = $this->withUnspelledTextField($written, $tree);
            $written = $this->withLostTextShape($written, $tree);
            $written = $this->withEmptyCodeLosses($written, $tree);
            $written = (new AltLineEndLosses($this->nodeRead))->with($tree, $written);
            if (!$this->readsSupplied) {
                $written = $this->withReferenceKeyLosses($written, $tree, $options);
            }
            $last = $this->takeLastWrittenReadback($written->source);
            $written = ReferenceHrefLosses::apply($this->nodeRead, $tree, $written, $options, $last);
            $written = $this->withJoinedTextLosses($tree, $written, $options, $last);
            $written = $this->withFinalLineFeed($tree, $written);

            return $this->uniqueLosses($tree, $written);
        } finally {
            $this->captured = $captured;
            $this->inGroups = $inGroups;
            $this->lossReported = $lossReported;
            $this->readsSupplied = $outerReadsSupplied;
            $this->readPrints = $readPrints;
            $this->trimmedPrints = $trimmedPrints;
            $this->lastWrittenReadback = $outerReadback;
        }
    }

    /**
     * C2-W-117: the local write and the read-back can each find the same lost node.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     */
    private function uniqueLosses(Node $tree, WriteResult $written): WriteResult
    {
        if (count($written->diagnostics) < 2) {
            return $written;
        }
        $seen = [];
        $diagnostics = [];
        foreach ($written->diagnostics as $entry) {
            $key = $entry->code->value . "\0" . $entry->path . "\0" . $entry->message;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $diagnostics[] = $entry;
            }
        }

        return new WriteResult($written->source, EntryOrder::sort($tree, $diagnostics));
    }

    /**
     * C2-W-022 applies to the returned document, including one whose only block disappeared.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     */
    private function withFinalLineFeed(Node $tree, WriteResult $written): WriteResult
    {
        if (!$this->nodeRead->is($tree, NodeType::Document) || str_ends_with($written->source, "\n")) {
            return $written;
        }

        return new WriteResult($written->source . "\n", $written->diagnostics);
    }

    /**
     * The verbatim reference texts, then the authored blocks, for a write the rounds left lossy.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, array{string, bool}> $verbatim
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function settledAfterRounds(
        WriteResult $written,
        array $verbatim,
        Node $tree,
        ?Layout $layout,
        array $options,
    ): WriteResult {
        // The loss is judged after the verbatim texts are restored, so a refused rounds form may still read back.
        if ($verbatim !== [] && ($written->diagnostics === [] || $this->onlyRefused($written))) {
            $written = $this->withVerbatimReferences($written, $verbatim, $tree, $layout, $options);
        }

        return $this->withAuthoredBlock($written, $tree, $layout, $options);
    }

    /**
     * C2-W-088 (carve#6813, carve#6846, carve#6848): where the repair stops, the leaf blocks whose subtree does not
     * read back take their authored source from the sidecar, cumulatively in document order, until the whole output
     * reads back; failing that, the remaining blocks whose spelling differs from their authored slice follow. A tree
     * without a sidecar `source` keeps the loss (C2-W-117). The fallback runs under `normalize` too (C2-W-127).
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function withAuthoredBlock(WriteResult $written, Node $tree, ?Layout $layout, array $options): WriteResult
    {
        $authored = $layout?->bytes();
        // Only the repair's own stop: a loss another clause reports (C2-W-016) stays.
        if ($authored === null || !$this->onlyRefused($written)) {
            return $written;
        }
        $parsed = $this->compare->readWithLayout($written->source, $options);
        // The offsets give the line prefixes the written blocks spell; equality ignores them.
        $read = $this->compare->withForms($parsed->tree);
        $from = $this->blockSpans($layout);
        $to = $this->blockSpans($parsed->layout);
        $print = $this->trimmedPrint($tree, $layout, $options);
        $authoredLeaves = null;
        [$failing, $rest] = [[], []];
        foreach ($this->leafPaths($tree, '') as $path => $leaf) {
            if (!isset($from[$path], $to[$path])) {
                continue;
            }
            $block = $this->authoredBlock($authored, $from[$path], $authoredLeaves, $options, $written->source, $to[$path], $read, $path);
            $readLeaf = $this->nodeAt($read, $path);
            if (!$readLeaf instanceof Node || !$this->compare->readEquals($readLeaf, $leaf)) {
                $failing[$path] = $block;
            } elseif ($block !== substr($written->source, $to[$path][0], $to[$path][1] - $to[$path][0])) {
                $rest[$path] = $block;
            }
        }
        // Each replacement is kept for the trials after it, also across the passes.
        $taken = [];
        $early = new EarlyMisread($this->compare, $this->nodeRead, $this->trimmedTree($tree, $layout, $options));
        foreach ([$failing, $rest] as $pass) {
            $trials = 0;
            foreach ($pass as $path => $block) {
                $taken[$path] = $block;
                if (++$trials > self::MAX_AUTHORED_TRIALS && $trials < count($pass)) {
                    continue;
                }
                $trial = $this->withBlocks($written->source, $to, $taken);
                $trialRead = $this->compare->unpositioned($trial, $options);
                if ($this->readsBack($trial, $print, $options, read: $trialRead)) {
                    return new WriteResult($trial, []);
                }
                if ($early->staysIn($trial, $trialRead, array_diff_key($failing + $rest, $taken))) {
                    return $written;
                }
            }
        }

        return $written;
    }

    /**
     * The write the passes left with every lossy group in its authored source, if one reads back that way.
     */
    private function authoredGroupForm(): ?string
    {
        return $this->authoredGroupForm;
    }

    private function onlyRefused(WriteResult $written): bool
    {
        $codes = array_map(fn (Diagnostic $d): string => $d->code->value, $written->diagnostics);

        return array_unique($codes) === ['writer-refused'];
    }

    /**
     * The authored source of a block as the writer writes it: a CR before an LF dropped (C2-B-010, C2-W-016), and no
     * space or tab at a line end (C2-W-022), which leaves a hard break its backslash alone (C2-W-079).
     */
    private function authoredSlice(string $authored, int $from, int $to): string
    {
        $slice = str_replace("\r\n", "\n", substr($authored, $from, $to - $from));
        $next = $authored[$to] ?? "\n";
        if (str_ends_with($slice, "\r") && $next === "\n") {
            $slice = substr($slice, 0, -1);
        }
        $slice = (string)preg_replace('/[ \t]+(?=\n)/', '', $slice);

        return $next === "\n" || $next === "\r" ? rtrim($slice, " \t") : $slice;
    }

    /**
     * C2-W-088 (carve-js `authoredContent`): the written block with its inline content taken as authored, each line
     * without the container prefix or lazy quote markers and blanks it starts with, behind the prefix the written
     * block spells. The authored slice of the block where no line of it starts behind a prefix or blanks, and where the
     * positions do not give the content.
     *
     * @param string $authored
     * @param array{int, int} $block The block in `$authored`.
     * @param \MarkupCarve\Carve\Writer\AuthoredLeaves|null $authoredLeaves The leaves of `$authored`, read when first
     *   needed.
     * @param array<string, mixed> $options
     * @param string $source
     * @param array{int, int} $span The written block in `$source`.
     * @param \MarkupCarve\Carve\Ast\Node\Document $writtenRead The read of `$source`, with offsets.
     * @param string $path
     */
    private function authoredBlock(
        string $authored,
        array $block,
        ?AuthoredLeaves &$authoredLeaves,
        array $options,
        string $source,
        array $span,
        Document $writtenRead,
        string $path,
    ): string {
        $slice = $this->authoredSlice($authored, $block[0], $block[1]);
        // A heading keeps its written marker; only its content is taken as authored (carve#7701).
        $written = $this->nodeAt($writtenRead, $path);
        $heading = Kinds::name($written) === 'heading';
        // A block whose written attribute lines read as its text takes only its content as authored (carve-php#7130).
        $swallowed = str_starts_with($slice, Marks::LBRACE) && $written !== null && ($this->inlineRange($written)[0] ?? null) === $span[0];
        if (
            !$heading && !$swallowed && ($block[0] === 0 || $authored[$block[0] - 1] === "\n")
            && preg_match('/\n[ \t>]/', $slice) !== 1
        ) {
            return $slice;
        }
        $authoredLeaves ??= $this->authoredLeaves($this->authoredRead($authored, $options));

        return $this->authoredContentBlock(
            $authored,
            $authoredLeaves->within($block[0], $block[1]),
            $source,
            $span,
            $written,
            $block[0],
        )
            ?? $slice;
    }

    /**
     * @param string $authored
     * @param \MarkupCarve\Carve\Ast\Node|null $authoredLeaf
     * @param string $source
     * @param array{int, int} $span
     * @param \MarkupCarve\Carve\Ast\Node|null $writtenLeaf
     * @param int $start Where the authored block starts.
     */
    private function authoredContentBlock(
        string $authored,
        ?Node $authoredLeaf,
        string $source,
        array $span,
        ?Node $writtenLeaf,
        int $start,
    ): ?string {
        $content = $authoredLeaf === null ? null : $this->authoredContent($authored, $authoredLeaf);
        $range = $writtenLeaf === null || $this->nodeRead->kind($writtenLeaf) !== $this->nodeRead->kind($authoredLeaf)
            ? null : $this->inlineRange($writtenLeaf);
        if ($content === null || $range === null || $range[0] < $span[0] || $range[1] > $span[1]) {
            return null;
        }
        // The written read took the attribute lines above the content as its text (carve-php#7130).
        $swallowed = $range[0] === $span[0] && ($this->inlineRange($authoredLeaf)[0] ?? $start) > $start;
        $prefix = $swallowed || str_contains($content, "\n") ? $this->continuationPrefix($source, $writtenLeaf, $range) : '';
        if ($prefix === null) {
            return null;
        }
        $from = $range[0];
        if ($swallowed) {
            // Those lines keep their written spelling; only the content lines are taken as authored (carve-js
            // `authoredLeaves`).
            $from = $this->writtenContentStart($source, $range, substr_count($content, "\n") + 1, $prefix);
            if ($from === null) {
                return null;
            }
        }

        return substr($source, $span[0], $from - $span[0]) . str_replace("\n", "\n" . $prefix, $content)
            . substr($source, $range[1], $span[1] - $range[1]);
    }

    /**
     * Authored leaf content without container prefixes or repeated quote markers up to the original depth.
     *
     * @param string $authored
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     */
    private function authoredContent(string $authored, Node $leaf): ?string
    {
        $range = $this->inlineRange($leaf);
        if ($range === null) {
            return null;
        }
        [$from, $to] = $range;
        $decode = fn (int $start, int $end): string => str_replace("\r\n", "\n", substr($authored, $start, $end - $start));
        $prefix = $this->firstPrefix($authored, $leaf) ?? '';
        $newline = $from === 0 ? false : strrpos($authored, "\n", $from - 1 - strlen($authored));
        $lineStart = $newline === false ? 0 : $newline + 1;
        $depth = substr_count(substr($authored, $lineStart, $from - $lineStart), Shape::QUOTE);
        $quotes = $depth === 0 ? null : '/^(?:[ \t]*' . Position::QUOTE_PREFIX . '){1,' . $depth . '}/';
        $breaks = $this->lineBreaks($this->nodeRead->childList($leaf));
        $text = '';
        $at = $from;
        foreach ($breaks as $node) {
            $pos = $this->nodeRead->offsets($node);
            if ($pos === null || $pos[0] < $at) {
                return null;
            }
            $spelled = $decode($pos[0], $pos[1]);
            $end = strpos($spelled, "\n");
            if ($end === false) {
                // C2-W-079: a final hard break spells only its backslash.
                if ($pos[1] !== $to) {
                    return null;
                }
                $text .= $this->withoutPrefixes($decode($at, $pos[0]), $prefix, $quotes) . $spelled;
                $at = $to;

                continue;
            }
            $text .= $this->withoutPrefixes($decode($at, $pos[0]), $prefix, $quotes)
                . rtrim(substr($spelled, 0, $end), " \t\r") . "\n";
            $prefix = substr($spelled, $end + 1);
            $at = $pos[1];
        }
        $text .= $this->withoutPrefixes($decode($at, $to), $prefix, $quotes);

        return (new AuthoredContent($this->nodeRead))->normalize($text, $leaf, $authored, $from, $prefix, $quotes);
    }

    /**
     * The container prefix of the written leaf's later lines: the one its first line break spells, or, where only a
     * node such as a multiline comment breaks its lines, its first line's prefix with the markers blanked (carve-js
     * `emitLines`).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     * @param array{int, int} $range The leaf's inline content in `$source`.
     */
    private function continuationPrefix(string $source, Node $leaf, array $range): ?string
    {
        if ($this->lineBreaks($this->nodeRead->childList($leaf)) !== []) {
            return $this->firstPrefix($source, $leaf);
        }
        $newline = $range[0] === 0 ? false : strrpos($source, "\n", $range[0] - 1 - strlen($source));
        $start = $newline === false ? 0 : $newline + 1;

        return (string)preg_replace('/[^>]/', ' ', substr($source, $start, $range[0] - $start));
    }

    /**
     * The container prefix the first line break of `$leaf` spells behind its line end: '' where it has none, null where
     * its position is not known.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     */
    private function firstPrefix(string $source, Node $leaf): ?string
    {
        $breaks = $this->lineBreaks($this->nodeRead->childList($leaf));
        if ($breaks === []) {
            return '';
        }
        $first = $this->nodeRead->offsets($breaks[0]);
        if ($first === null) {
            return null;
        }
        $spelled = str_replace("\r\n", "\n", substr($source, $first[0], $first[1] - $first[0]));
        $end = strpos($spelled, "\n");

        return $end === false ? '' : substr($spelled, $end + 1);
    }

    /**
     * `$text` with `$prefix` taken off each line after the first that holds it; a line that does not drops the leading
     * quote markers `$quotes` matches.
     */
    private function withoutPrefixes(string $text, string $prefix, ?string $quotes): string
    {
        if (!str_contains($text, "\n") || ($prefix === '' && $quotes === null)) {
            return $text;
        }
        $lines = explode("\n", $text);
        foreach ($lines as $at => $line) {
            if ($at === 0) {
                continue;
            }
            if ($prefix !== '' && str_starts_with($line, $prefix)) {
                $lines[$at] = substr($line, strlen($prefix));
            } elseif ($quotes !== null) {
                $lines[$at] = (string)preg_replace($quotes, '', $line);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Where the last `$lines` lines of the written range start, behind their container prefix; null where the range
     * holds no line above them.
     *
     * @param string $source
     * @param array{int, int} $range
     * @param int $lines
     * @param string $prefix
     */
    private function writtenContentStart(string $source, array $range, int $lines, string $prefix): ?int
    {
        $breaks = substr_count($source, "\n", $range[0], $range[1] - $range[0]);
        if ($breaks < $lines) {
            return null;
        }
        $at = $range[0];
        for ($i = $breaks - $lines + 1; $i > 0; $i--) {
            $at = (int)strpos($source, "\n", $at) + 1;
        }

        return str_starts_with(substr($source, $at), $prefix) ? $at + strlen($prefix) : null;
    }

    /**
     * The bytes from the first inline node of `$leaf` to the end of its last.
     *
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     *
     * @return array{int, int}|null
     */
    private function inlineRange(Node $leaf): ?array
    {
        $children = array_values($this->nodeRead->childList($leaf));
        $head = $children[0] ?? null;
        $tail = $children[count($children) - 1] ?? null;
        $first = $this->nodeRead->offsets($head);
        $last = $this->nodeRead->offsets($tail);

        return $first === null || $last === null || $last[1] < $first[0] ? null : [$first[0], $last[1]];
    }

    /**
     * The soft and hard breaks below `$nodes`, in document order.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function lineBreaks(array $nodes): array
    {
        $breaks = [];
        foreach ($nodes as $node) {
            $type = $this->nodeRead->kind($node);
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $breaks[] = $node;
            }
            foreach ($this->nodeRead->children($node) !== null ? $this->lineBreaks($this->nodeRead->children($node)) : [] as $below) {
                $breaks[] = $below;
            }
        }

        return $breaks;
    }

    /**
     * `$source` with the block at each path of `$taken` replaced, the spans of `$to` read in `$source`.
     *
     * @param string $source
     * @param array<string, array{int, int}> $to
     * @param array<string, string> $taken
     */
    private function withBlocks(string $source, array $to, array $taken): string
    {
        $spans = [];
        foreach ($taken as $path => $block) {
            $spans[] = [$to[$path][0], $to[$path][1], $block];
        }
        usort($spans, fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);
        $out = '';
        $at = 0;
        foreach ($spans as [$start, $end, $block]) {
            $out .= substr($source, $at, $start - $at) . $block;
            $at = $end;
        }

        return $out . substr($source, $at);
    }

    /**
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array<string, array{int, int}>
     */
    private function blockSpans(?Layout $layout): array
    {
        $spans = [];
        foreach ($layout === null ? [] : $layout->nodes as $entry) {
            if ($entry->startOffset !== null && $entry->endOffset !== null) {
                $spans[$entry->path] ??= [$entry->startOffset, $entry->endOffset];
            }
        }

        return $spans;
    }

    /**
     * The leaf blocks of `$node` by path, in document order.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function leafPaths(Node $node, string $path): array
    {
        $leaves = [];
        foreach ($this->nodeRead->childList($node) as $k => $child) {
            $at = $path . '/children/' . $k;
            if (isset(TreeNode::INLINE_PARENTS[$this->nodeRead->kind($child)->value ?? ''])) {
                $leaves[$at] = $child;
            } else {
                $leaves += $this->leafPaths($child, $at);
            }
        }

        return $leaves;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function nodeAt(Node $root, string $path): ?Node
    {
        $node = $root;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $next = $this->nodeRead->step($node, $step);
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        return $node instanceof Node ? $node : null;
    }

    /**
     * C2-W-075: the verbatim text of each reference whose sidecar records one, by path, as the writer spells it there:
     * the second field says whether the reference is an image, whose text starts behind its `!`.
     *
     * The paths are those of the read-back, which holds no line-end blank (C2-W-151).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     *
     * @return array<string, array{string, bool}>
     */
    private function verbatimTexts(Node $tree, ?Layout $layout, array $options): array
    {
        $facts = array_filter($this->facts($layout), fn (LayoutNode $entry): bool => $entry->rawRef !== null);
        // C2-W-127: `normalize` writes as if there were no sidecar.
        if ($facts === [] || ($options['normalize'] ?? false) === true) {
            return [];
        }
        $removed = [];
        $tree = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
        if ($removed !== []) {
            $facts = $this->facts(LineEndBlanks::remapLayout($layout, $removed));
        }
        $texts = [];
        foreach ($facts as $path => $entry) {
            $raw = $entry->rawRef;
            if ($raw === null) {
                continue;
            }
            $node = $tree;
            $inCell = false;
            foreach (explode('/', trim($path, '/')) as $part) {
                $node = $this->nodeRead->step($node, $part);
                if ($node === null) {
                    break;
                }
                $inCell = $inCell || ($node instanceof Node && $this->nodeRead->is($node, NodeType::TableCell));
            }
            if (!$node instanceof Node) {
                continue;
            }
            $type = $this->nodeRead->kind($node);
            if (($type === NodeType::Link || $type === NodeType::Image) && $this->nodeRead->has($node, 'key')) {
                $texts[$path] = [Inline::verbatimReference($raw, $inCell), $type === NodeType::Image];
            }
        }

        return $texts;
    }

    /**
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    private function withoutRawRefs(?Layout $layout): ?Layout
    {
        return $layout?->withNodes(array_map(static fn (LayoutNode $entry): LayoutNode => $entry->withoutRawRef(), $layout->nodes));
    }

    /**
     * C2-W-075, C2-W-088 (carve-js `takeVerbatimReferences`): the references take their verbatim text together where the
     * source reads back with them; otherwise each top-level block decides its own, together where it reads back and else
     * one by one in document order. The others keep their spelling from the tree.
     *
     * Inline content does not reach across blocks, so one parse per round judges every block by its own subtree. Where
     * the result does not read back as a whole, the trials run on the whole document instead.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, array{string, bool}> $verbatim
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function withVerbatimReferences(
        WriteResult $written,
        array $verbatim,
        Node $tree,
        ?Layout $layout,
        array $options,
    ): WriteResult {
        $source = $written->source;
        $treePrint = $this->trimmedPrint($tree, $layout, $options);
        // Like carve-js's all-reference trial, keep the direct verbatim write where it reads back. A tree-form escape
        // records a round's canonical choice, which a new bare write could drop even if both forms read back.
        if (!str_contains($source, Atom::ESCAPE)) {
            $direct = $this->bareSource($tree, $layout, $options, []);
            if ($this->readsBack($direct, $treePrint, $options)) {
                return new WriteResult($direct, []);
            }
        }
        $spans = $this->verbatimSpans($source, $verbatim, $tree, $layout, $options);
        if ($spans === []) {
            return $this->alignedVerbatimReferences($written, $verbatim, $treePrint, $layout, $options) ?? $written;
        }
        $all = $this->spliced($source, $spans);
        $read = $this->readDocument($all, $options, false);
        if ($this->compare->print($read) === $treePrint) {
            return new WriteResult($all, []);
        }
        if (in_array(-1, array_column($spans, 3), true)) {
            $found = $this->verbatimOneByOne($written, $spans, $treePrint, $options);

            return $this->alignedVerbatimReferences($found, $verbatim, $treePrint, $layout, $options) ?? $found;
        }
        $removed = [];
        $trimmed = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
        $final = $this->verbatimByBlock($source, $spans, $read, $trimmed, $options);
        if ($final === []) {
            return $this->alignedVerbatimReferences($written, $verbatim, $treePrint, $layout, $options) ?? $written;
        }
        $out = $this->spliced($source, $final);
        if (TreeEquality::fingerprint($this->readTree($out, $options)) === $treePrint) {
            return new WriteResult($out, []);
        }

        $found = $this->verbatimOneByOne($written, $spans, $treePrint, $options);

        return $this->alignedVerbatimReferences($found, $verbatim, $treePrint, $layout, $options) ?? $found;
    }
}
