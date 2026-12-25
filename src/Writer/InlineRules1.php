<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation as ReadonlySmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Json\DeepJson;

/**
 * @internal
 */
trait InlineRules1
{
    private readonly NodeRead $read;

    public function __construct(private State $w, bool $inNote = false)
    {
        $this->read = $w->read;
        $this->noteDepth = $inNote ? 1 : 0;
    }

    /**
     * The counts of `/` and `*` in the leaf, for the pairing test (C2-W-093).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<string, int>
     */
    public static function counts(array $nodes): array
    {
        $counts = array_fill_keys(self::PAIRED, 0);
        self::count($nodes, $counts);

        return $counts;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<string, int> $counts
     *
     * @return void
     */
    private static function count(array $nodes, array &$counts): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ReadonlyText) {
                if (strpbrk($node->value, Marks::BARE_MARKS) !== false) {
                    foreach (self::PAIRED as $mark) {
                        $counts[$mark] += substr_count($node->value, $mark);
                    }
                }

                continue;
            }
            if ($node instanceof ReadonlySmartPunctuation) {
                $mark = self::PAIRED[NodeType::Emphasis->value];
                $counts[$mark] += substr_count($node->source, $mark);
            } elseif (isset(self::PAIRED[$node->type()->value])) {
                $counts[self::PAIRED[$node->type()->value]] += 2;
            }
            /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
            $children = $node->children ?? [];
            self::count($children, $counts);
        }
    }

    /**
     * Writes a list of inline nodes behind what `$c` says was written last.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path Path of the list, such as `/children/0/children`.
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next First character written behind the list, -1 at the end of the content.
     *
     * @return string
     */
    public function content(array $nodes, string $path, Context $c, int $next): string
    {
        if (isset($this->w->authoredSlots->content[$path])) {
            return $this->w->authoredSlots->content[$path];
        }
        // C2-W-088: with a sidecar source the repair stops for the authored-block fallback; without one the node is lost.
        foreach ((new CodeAcrossCloser($this->read, $this->w->sourceMatchesTree, $this->w->text->tickNodes))->lost($nodes) as $k) {
            if ($this->w->authoredSource) {
                $this->w->refuseRepair($path . '/' . $k);
            } else {
                $this->w->lose($path . '/' . $k, Kinds::name($nodes[$k]), null);
            }
        }
        if ($this->w->planMode && $c->flat === null) {
            $outer = $this->w->planLeafDepth === 0;
            $start = $c->lineStart ? Plan::LINE_START : Plan::AFTER_MARK;
            $end = $c->inLineBlock ? Plan::AS_LINE : Plan::AS_CONTENT;
            if (str_ends_with($path, '/title')) {
                $start = Plan::IN_TITLE;
                $end = Plan::AS_INLINES;
            }
            $flags = ($c->inCell ? 1 : 0) | ($c->bareBreaks ? 8 : 0);
            $this->w->planLeafDepth++;
            try {
                $out = $this->contentOnce($nodes, $path, $c, $next);
            } finally {
                $this->w->planLeafDepth--;
            }
            if ($outer && $this->w->plan !== null) {
                PlanModel::leaf($this->w, $nodes, $path, $end, $start, $flags);
            }

            return $out;
        }
        if ($c->flat !== null) {
            $siblings = $c->siblings;
            $c->siblings = $this->siblingFlat($nodes, $path, $next);
            try {
                return $this->contentOnce($nodes, $path, $c, $next);
            } finally {
                $c->siblings = $siblings;
            }
        }
        if ($this->w->repairTrace !== null) {
            return $this->contentOnce($nodes, $path, $c, $next);
        }
        // C2-W-088: a leaf whose repair escapes report kinds is written again with every potential opener of those
        // kinds escaped, until the kinds settle; the rounds are bounded by the kinds.
        // The kinds belong to the leaf block: content nested in it, as link text, reports them to the leaf.
        $outer = $c->runLog;
        $c->runLog = [];
        if ($this->leafDepth > 0) {
            $kinds = [];
            $out = $this->contentPairs($nodes, $path, $c, $next, clone $c, $kinds);
            // An entry without kinds adds nothing unless it replaces an earlier one of the same path: the pair test
            // reads it as a run of one, and the kind count takes the last entry of each path (carve-php#5722).
            if ($kinds !== [] || isset($this->kindPaths[$path])) {
                $outer[] = new RunEntry($path . '#', '', 0, [], '', array_keys($kinds));
                $this->kindPaths[$path] = true;
            }
            $c->runLog = $outer;

            return $out;
        }
        $this->leafDepth++;
        try {
            return $this->leafContent($nodes, $path, $c, $next);
        } finally {
            $this->leafDepth--;
            $c->runLog = $outer;
            // The kept answers hold the leaf's content arrays alive; no later leaf reads them.
            $this->emptyContent = [];
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function leafContent(array $nodes, string $path, Context $c, int $next): string
    {
        $first = clone $c;
        $kinds = [];
        $this->bareLeads = [];
        $losses = count($this->w->losses);
        $tickRounds = $this->w->text->tickKindRounds;
        $out = $this->contentPairs($nodes, $path, $c, $next, clone $c, $kinds);
        $reported = $out;
        $afterReported = $kinds === [] ? null : clone $c;
        // A first-line escape of the block writer reports its kind to the leaf before the first write (FirstLine).
        $applied = $c->kinds;
        while (array_diff_key($kinds, $applied) !== [] && $this->leftBare($kinds)) {
            $this->bareLeads = [];
            $applied += $kinds;
            $again = clone $first;
            $again->kinds = $applied;
            // The first write charged the reparse of its first line; the same line again is no new repair state.
            $again->writerState = null;
            $out = $this->rewrittenPairs($nodes, $path, $again, $next, $kinds);
            foreach (get_object_vars($again) as $name => $field) {
                $c->{$name} = $field;
            }
            $c->writerState = $first->writerState;
        }
        // C2-W-088: a leaf whose kind rounds would read back as other inline content keeps the reported escapes only.
        if ($afterReported !== null && $out !== $reported) {
            $outShape = $this->inlineShape($out, $c);
            if ($outShape !== $this->treeShape($nodes) && $outShape !== $this->inlineShape($reported, $c)) {
                foreach (get_object_vars($afterReported) as $name => $field) {
                    $c->{$name} = $field;
                }
                $out = $reported;
            }
        }
        // C2-W-088: where a node did not read back, the backtick kind rounds give way to the reported openers.
        if (count($this->w->losses) > $losses && $this->w->text->tickKindRounds > $tickRounds) {
            $again = clone $first;
            $again->kinds = $c->kinds;
            $again->tickReportedOnly = true;
            $again->writerState = null;
            $out = $this->rewrittenPairs($nodes, $path, $again, $next, $kinds);
            foreach (get_object_vars($again) as $name => $field) {
                $c->{$name} = $field;
            }
            $c->writerState = $first->writerState;
            $c->tickReportedOnly = false;
        }
        $c->kinds = [];

        return $this->w->smartRun ? $this->withJoinedSigns($nodes, $path, $c, $next, $first, $out) : $out;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return array<string, array<int, true>> The offsets of the characters that join a sign, by the path of their text.
     */
    private function signEscapes(array $nodes, string $path): array
    {
        $escapes = [];
        $texts = [];
        $signs = [];
        foreach ($nodes as $at => $node) {
            if ($node instanceof ReadonlyText) {
                $texts[$at] = $node->value;
            } elseif ($node instanceof ReadonlySmartPunctuation) {
                $signs[$at] = $node->source;
            } else {
                $escapes += $this->signEscapes($this->read->childList($node), $path . '/' . $at . '/children');
            }
        }
        foreach ((new SignRuns())->offsets($texts, $signs) as $at => $offsets) {
            $escapes[$path . '/' . $at] = array_fill_keys($offsets, true);
        }

        return $escapes;
    }

    /**
     * @return array<string>
     */
    private function signsOf(string $shape): array
    {
        preg_match_all('/\(smart_punctuation\{[^}]*\}/', $shape, $signs);

        return $signs[0];
    }

    /**
     * C2-W-090: a text that joins the sign beside it takes a backslash where the leaf reads back with it alone.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param \MarkupCarve\Carve\Writer\Context $first
     * @param string $out
     */
    private function withJoinedSigns(array $nodes, string $path, Context $c, int $next, Context $first, string $out): string
    {
        $escapes = $this->signEscapes($nodes, $path);
        if ($escapes === []) {
            return $out;
        }
        $shape = $this->treeShape($nodes);
        $before = $this->inlineShape($out, $c);
        if ($before === $shape) {
            return $out;
        }
        $again = clone $first;
        $again->runPairEscapes = $escapes;
        $again->writerState = null;
        $kinds = [];
        $signed = $this->rewrittenPairs($nodes, $path, $again, $next, $kinds);
        $read = $this->inlineShape($signed, $c);
        // Another node of the leaf can have a loss of its own.
        $signs = $this->signsOf($shape);
        if ($read !== $shape && ($this->signsOf($read) !== $signs || $this->signsOf($before) === $signs)) {
            return $out;
        }
        foreach (get_object_vars($again) as $name => $field) {
            $c->{$name} = $field;
        }
        $c->writerState = $first->writerState;
        $c->kinds = [];
        if ($read === $shape) {
            $this->w->text->signEscapes += $escapes;
        }

        return $signed;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param \MarkupCarve\Carve\Writer\Context $start
     * @param array<string, true> $kinds Set to the kinds of the repair escapes of the final write.
     *
     * @return string
     */
    private function contentPairs(array $nodes, string $path, Context $c, int $next, Context $start, array &$kinds): string
    {
        // C2-W-146: a pair across the text nodes of a run is tested on the whole content, which is written again
        // with the backslashes it asks for.
        $out = $this->contentOnce($nodes, $path, $c, $next);
        $forced = $start->runPairEscapes;
        for ($round = 0; $round < 64; $round++) {
            $asked = Text::runPairOpeners($c->runLog);
            $new = false;
            foreach ($asked as $at => $offsets) {
                foreach ($offsets as $i => $_) {
                    $new = $new || !isset($forced[$at][$i]);
                    $forced[$at][$i] = true;
                }
            }
            if (!$new) {
                break;
            }
            $again = clone $start;
            $again->runPairEscapes = $forced;
            // The first write charged the reparse of its first line; the same line again is no new repair state.
            $again->writerState = null;
            $rewrite = $this->rewrite;
            $this->rewrite = true;
            try {
                $out = $this->contentOnce($nodes, $path, $again, $next);
            } finally {
                $this->rewrite = $rewrite;
            }
            foreach (get_object_vars($again) as $name => $field) {
                $c->{$name} = $field;
            }
            $c->writerState = $start->writerState;
        }
        $kinds = $this->writtenKinds($c->runLog, $out);
        $c->runLog = [];

        return $out;
    }

    /**
     * `contentPairs()` of content the leaf wrote before.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param array<string, true> $kinds
     */
    private function rewrittenPairs(array $nodes, string $path, Context $c, int $next, array &$kinds): string
    {
        $rewrite = $this->rewrite;
        $this->rewrite = true;
        try {
            return $this->contentPairs($nodes, $path, $c, $next, clone $c, $kinds);
        } finally {
            $this->rewrite = $rewrite;
        }
    }

    /**
     * Whether a character of a kind stands bare in the leaf's text, so a round has an opener to escape.
     *
     * @param array<string, true> $kinds
     */
    private function leftBare(array $kinds): bool
    {
        foreach ($kinds as $kind => $_) {
            $lead = str_starts_with($kind, 'line') ? $kind[4] : $kind[0];
            if (isset($this->bareLeads[$lead])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The inline nodes one spelling of a leaf's content parses to.
     */
    private function inlineShape(string $text, Context $c): string
    {
        $context = new InlineContext();
        $context->linkKeys = $c->labels;
        $mode = $c->inCell ? Scanner::CELL : 0;

        return self::shape(InlineRunner::parse($text, self::lineSpans($text), $context, 0, $mode));
    }

    /**
     * The shape of the tree's own inline nodes, spelled as `shape()` spells parsed ones.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $numbered Without it the footnote numbers stay out, as an inline read alone gives none.
     */
    private function treeShape(array $nodes, bool $numbered = true): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $fields = (new ReadonlyInput(kinds: true, nodeIds: false))->fields($node);
            unset($fields['type'], $fields['children'], $fields['pos'], $fields[self::BRACED_FORM]);
            if (!$numbered) {
                unset($fields['number']);
            }
            ksort($fields);
            $children = $this->read->childList($node);
            $out .= '(' . (Kinds::name($node)) . (string)json_encode($fields, JSON_PARTIAL_OUTPUT_ON_ERROR, DeepJson::DEPTH)
                . $this->treeShape($children, $numbered) . ')';
        }

        return $out;
    }

    /**
     * @return array<int>
     */
    private static function lineSpans(string $text): array
    {
        $spans = [];
        $at = 0;
        foreach (explode("\n", $text) as $line) {
            $spans[] = $at;
            $spans[] = $at + strlen($line);
            $at += strlen($line) + 1;
        }

        return $spans;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private static function shape(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $fields = $node->f;
            ksort($fields);
            $out .= '(' . $node->type . (string)json_encode($fields, JSON_PARTIAL_OUTPUT_ON_ERROR, DeepJson::DEPTH)
                . self::shape($node->children ?? []) . ')';
        }

        return $out;
    }

    /**
     * C2-W-088: the kinds of the repair escapes in the last write of each text node.
     *
     * @param array<\MarkupCarve\Carve\Writer\RunEntry> $log
     * @param string $out The content as written; a backslash a later step took out gives no kind.
     *
     * @return array<string, true>
     */
    private function writtenKinds(array $log, string $out): array
    {
        $last = [];
        foreach ($log as $entry) {
            $last[$entry->path] = $entry->kinds;
            $this->bareLeads += self::bareMarks($entry->value, $entry->escaped);
        }
        $kinds = [];
        $seen = [];
        foreach ($last as $written) {
            foreach ($written as $kind) {
                // Each kind scans the content once, not once per escape of it.
                if (isset($seen[$kind])) {
                    continue;
                }
                $seen[$kind] = true;
                $escaped = str_starts_with($kind, 'line') ? $kind[4]
                    : ($kind === Tables::SMART_SOURCES['en_dash'] ? Atom::HYPHEN : $kind[0]);
                if (str_contains($out, Atom::ESCAPE . $escaped)) {
                    $kinds[$kind] = true;
                }
            }
        }

        return $kinds;
    }

    /**
     * The ASCII punctuation marks of a text that stand bare: the text holds more of the mark than it escapes.
     *
     * @param string $value
     * @param array<int, bool|int> $escaped
     *
     * @return array<string, true>
     */
    private static function bareMarks(string $value, array $escaped): array
    {
        if (strpbrk($value, self::ASCII_PUNCT) === false) {
            return [];
        }
        $counts = [];
        foreach (array_filter($escaped) as $at => $_) {
            $mark = $value[$at] ?? '';
            $counts[$mark] = ($counts[$mark] ?? 0) + 1;
        }
        // Each mark the text holds is counted once, found by skipping the runs without one.
        $bare = [];
        $seen = [];
        $n = strlen($value);
        for ($at = strcspn($value, self::ASCII_PUNCT); $at < $n; $at += 1 + strcspn($value, self::ASCII_PUNCT, $at + 1)) {
            $mark = $value[$at];
            if (!isset($seen[$mark])) {
                $seen[$mark] = true;
                if (substr_count($value, $mark) > ($counts[$mark] ?? 0)) {
                    $bare[$mark] = true;
                }
            }
        }

        return $bare;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function contentOnce(array $nodes, string $path, Context $c, int $next): string
    {
        if ($c->flat === null) {
            $c->flat = '';
            $c->labels = $this->w->labels;
            self::startLeaf($nodes, $path, $c);
            $this->flatten($nodes, $path, $c);
        }
        $this->markCaseEightLinks($nodes, $path);
        $out = '';
        $count = count($nodes);
        $visible = $c->lineStart ? -1 : $c->last;
        $visibleNode = null;
        $redo = null;
        // Each written part as three parallel int lists, its offset in `$out`, first and last node: one small array
        // per node would hold several times the memory on a long paragraph (carve-php#5664).
        $parts = [[], [], []];
        $hyphens = 0;
        $dots = 0;
        // The hyphen and dot runs feed only the escape decisions, and a traced write spells its texts bare.
        $traced = $c->writerState?->repairTrace !== null;
        [$dotted, $dotsAhead] = $this->contentDotsAhead($nodes, $traced);
        for ($at = 0; $at < $count; $at++) {
            $node = $nodes[$at];
            $type = $this->read->kind($node);
            $following = $nodes[$at + 1] ?? null;
            $text = $type === NodeType::Text;
            $firstFollowing = $this->prepareContentNode(
                $nodes,
                $node,
                $at,
                $path,
                $c,
                $next,
                $type,
                $text,
                $following,
                $traced,
                $hyphens,
                $dots,
                $dotsAhead,
                $visible,
                $visibleNode,
                $out,
            );
            $first = $at;
            if (
                $type === NodeType::Code && BraceBlock::of($node) === '' && ($following instanceof Node)
                && $following instanceof Code
            ) {
                [$part, $at] = $this->codeRun($nodes, $at, $path, $c);
            } else {
                // A continuation row can move the line start, which the first of a hard break reads.
                $part = $this->listed($nodes, $at, $path, $c, $next, $out, $redo, $firstFollowing);
            }
            // C2-W-125 case six: a reported braced opener in a paired node can take a trial beside it in the same
            // round. Force that trial at the closer mark which starts the following text, without giving it a kind.
            if ($type !== null && isset(self::PAIRED[$type->value])) {
                $this->markFollowingPairedEscape($node, $following, $part, $path, $at, $c, $traced);
            }
            $parts[0][] = strlen($out);
            $parts[1][] = $first;
            $parts[2][] = $at;
            if ($this->w->plan !== null) {
                $this->planInlinePart($this->w->plan, $node, $first, $at, $path, $part, $c, $text);
            }
            $out .= $part;
            $hyphens = $this->contentAfterNode($node, $part, $text, $hyphens, $dots, $dotted, $traced, $c, $visible, $visibleNode);
        }
        $this->finishContentOnce($nodes, $parts, $out, $path, $c);

        return $out;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $traced
     *
     * @return array{bool, array<int, int>}
     */
    private function contentDotsAhead(array $nodes, bool $traced): array
    {
        // C2-I-114: a list whose nodes hold no dot of their own has no dot runs.
        $dotted = false;
        foreach ($traced ? [] : $nodes as $node) {
            if ($this->read->textHolds($node, '.', 'children')) {
                $dotted = true;

                break;
            }
        }

        return [$dotted, $dotted ? $this->dotsAhead($nodes) : []];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array{array<int, int>, array<int, int>, array<int, int>} $parts
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $path
     * @param string $out
     */
    private function finishContentOnce(array $nodes, array $parts, string $out, string $path, Context $c): void
    {
        if (!$c->inCell && $this->w->repairTrace === null) {
            $this->readBack($nodes, $parts, $out, $path);
        }
        if ($this->w->plan !== null) {
            $this->w->planContents[$path] = $out;
        }
    }
}
