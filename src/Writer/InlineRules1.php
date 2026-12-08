<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\SmartPunctuation as ReadonlySmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\Scanner;

/**
 * @internal
 */
trait InlineRules1
{
    private readonly NodeRead $read;

    public function __construct(private State $w)
    {
        $this->read = $w->read;
    }

    /**
     * The counts of `/` and `*` in the leaf, for the pairing test (C2-W-093).
     *
     * @param array<mixed> $nodes
     *
     * @return array<string, int>
     */
    public static function counts(array $nodes): array
    {
        $counts = ['/' => 0, '*' => 0];
        self::count($nodes, $counts);

        return $counts;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, int> $counts
     *
     * @return void
     */
    private static function count(array $nodes, array &$counts): void
    {
        $read = new NodeRead();
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                self::countNode($node, $counts);

                continue;
            }
            if (!is_array($node)) {
                continue;
            }
            $type = $read->kind($node);
            $value = $read->string($node, $type === NodeType::Text ? 'value' : 'source');
            if ($type === NodeType::Text && $value !== null) {
                if (strpbrk($value, '/*') !== false) {
                    $counts['/'] += substr_count($value, '/');
                    $counts['*'] += substr_count($value, '*');
                }
            } elseif ($type === NodeType::SmartPunctuation && $value !== null) {
                $counts['/'] += substr_count($value, '/');
            } elseif ($type !== null && isset(self::PAIRED[$type->value])) {
                $counts[self::PAIRED[$type->value]] += 2;
            }
            $children = $read->children($node);
            if ($children !== null) {
                self::count($children, $counts);
            }
        }
    }

    /**
     * `count()` of a readonly node.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, int> $counts
     */
    private static function countNode(Node $node, array &$counts): void
    {
        if ($node instanceof ReadonlyText) {
            if (strpbrk($node->value, '/*') !== false) {
                $counts['/'] += substr_count($node->value, '/');
                $counts['*'] += substr_count($node->value, '*');
            }

            return;
        }
        if ($node instanceof ReadonlySmartPunctuation) {
            $counts['/'] += substr_count($node->source, '/');
        } elseif (isset(self::PAIRED[$node->type()->value])) {
            $counts[self::PAIRED[$node->type()->value]] += 2;
        }
        foreach ($node->children ?? [] as $child) {
            self::countNode($child, $counts);
        }
    }

    /**
     * Writes a list of inline nodes behind what `$c` says was written last.
     *
     * @param array<mixed> $nodes
     * @param string $path Path of the list, such as `/children/0/children`.
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next First character written behind the list, -1 at the end of the content.
     *
     * @return string
     */
    public function content(array $nodes, string $path, Context $c, int $next): string
    {
        // C2-W-088: with a sidecar source the repair stops for the authored-block fallback; without one the node is lost.
        foreach ((new CodeAcrossCloser($this->read))->lost($nodes) as $k) {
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
     * @param array<mixed> $nodes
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
        $fastAdded = [];
        $hashOnlyText = false;
        $only = count($nodes) === 1 && is_array($nodes[0] ?? null) && $this->read->is($nodes[0], NodeType::Text)
            ? $this->read->string($nodes[0], 'value') : null;
        if (
            $only !== null && $kinds === ['#' => true]
            && $c->runPairEscapes === [] && !$c->inCell && $this->leftBare($kinds)
            && !str_contains($only, "\n") && rtrim($only, " \t") === $only
        ) {
            $fast = Text::expandedHashKind($only, $out, $c);
            if ($fast !== null) {
                [$out, $fastAdded] = $fast;
                $applied['#'] = true;
                // A leaf with only text and no other mark cannot acquire another inline kind when hashes are escaped.
                $hashOnlyText = strspn($only, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 #{}')
                === strlen($only);
            }
        }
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
        if ($afterReported !== null && $out !== $reported && !$hashOnlyText) {
            $outShape = $this->inlineShape($out, $c);
            if ($outShape !== $this->treeShape($nodes) && $outShape !== $this->inlineShape($reported, $c)) {
                foreach (get_object_vars($afterReported) as $name => $field) {
                    $c->{$name} = $field;
                }
                $out = $reported;
                $fastAdded = [];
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
            $fastAdded = [];
        }
        if ($fastAdded !== []) {
            $this->w->text->recordExpandedHash($c, $fastAdded);
        }
        $c->kinds = [];

        return $out;
    }

    /**
     * @param array<mixed> $nodes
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
        $forced = [];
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
     * @param array<mixed> $nodes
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
     * @param array<mixed> $nodes
     * @param bool $numbered Without it the footnote numbers stay out, as an inline read alone gives none.
     */
    private function treeShape(array $nodes, bool $numbered = true): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (!$node instanceof Node && !is_array($node)) {
                return '';
            }
            $fields = $node instanceof Node
                ? (new ReadonlyInput(kinds: true, nodeIds: false))->fields($node) : $node;
            unset($fields['type'], $fields['children'], $fields['pos'], $fields[self::BRACED_FORM]);
            if (!$numbered) {
                unset($fields['number']);
            }
            ksort($fields);
            $children = $this->read->childList($node);
            $out .= '(' . (Kinds::name($node)) . (string)json_encode($fields, JSON_PARTIAL_OUTPUT_ON_ERROR)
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
            $out .= '(' . $node->type . (string)json_encode($fields, JSON_PARTIAL_OUTPUT_ON_ERROR)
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
                $escaped = str_starts_with($kind, 'line') ? $kind[4] : ($kind === '--' ? '-' : $kind[0]);
                if (str_contains($out, '\\' . $escaped)) {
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
     * @param array<mixed> $nodes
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
            if (!$node instanceof Node && !is_array($node)) {
                continue;
            }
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
                $type === NodeType::Code && BraceBlock::of($node) === '' && ($following instanceof Node || is_array($following))
                && $this->read->is($following, NodeType::Code)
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
            $hyphens = $this->contentAfterNode($node, $text, $hyphens, $dots, $dotted, $traced, $c, $visible, $visibleNode);
        }
        $this->finishContentOnce($nodes, $parts, $out, $path, $c);

        return $out;
    }

    /**
     * @param array<mixed> $nodes
     * @param bool $traced
     *
     * @return array{bool, array<int, int>}
     */
    private function contentDotsAhead(array $nodes, bool $traced): array
    {
        // C2-I-114: a list whose nodes hold no dot of their own has no dot runs.
        $dotted = false;
        foreach ($traced ? [] : $nodes as $node) {
            if (($node instanceof Node || is_array($node)) && self::holds($node, '.', 'children')) {
                $dotted = true;

                break;
            }
        }

        return [$dotted, $dotted ? $this->dotsAhead($nodes) : []];
    }

    /**
     * @param array<mixed> $nodes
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
