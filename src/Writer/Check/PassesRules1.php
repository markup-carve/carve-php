<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\Text;

/**
 * @internal
 */
trait PassesRules1
{
    /**
     * C2-W-146, C2-W-089 (carve-js `writeOrdinaryGroup` and `repairPairEscapes`): the pair escapes of the group are
     * placed before the first write, and new ones go through the repair again until no pair is left. A pair round that
     * loses a node is taken back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function writeGroup(Node $document, array $group, bool $first): void
    {
        $this->w->group = $group;
        if ($this->w->stageB) {
            $this->repairGroupStageB($document, $group, $first);

            return;
        }
        $early = [];
        foreach (Notes::earlyTextNoteClosers($this->w, $group) as $escape) {
            if (!in_array($escape->at, $this->w->escapesOf($escape->node), true)) {
                $early[] = $escape;
            }
        }
        $this->w->roundState()->addEscapes($early);
        // carve-js `pairReach`: plain paragraphs take their pair escapes before the write (EARLY_PAIRS), any other
        // group once its other escapes are settled (LATE_PAIRS).
        if (self::onlyPlain($group)) {
            $this->w->roundState()->addEscapes($this->w->pairEscapes($group));
        }
        if (!$this->authoredCappedParagraph($document, $group, $first)) {
            $this->repairGroup($document, $group, $first);
        }
        for ($round = 0; $round < self::MAX_PAIR_ROUNDS; $round++) {
            $asked = $this->w->pairEscapes($group);
            if ($asked === []) {
                return;
            }
            $before = $this->save();
            $this->w->roundState()->addEscapes($asked);
            $this->repairGroup($document, $group, $first);
            if (count($this->w->lossLog) > $before->losses) {
                $this->restore($before);

                return;
            }
        }
    }

    /**
     * Whether every block of `group` is a paragraph of text nodes that hold only letters, digits, ` .,;:!?-` and the
     * pair marks `_~=*` (carve-js `readText` with ONLY_PLAIN).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function onlyPlain(array $group): bool
    {
        foreach ($group as $node) {
            if ($node->kind !== NodeType::Paragraph || $node->field('metadata') !== null) {
                return false;
            }
            foreach ($node->children() as $child) {
                if ($child->kind !== NodeType::Text || preg_match('/^[\p{L}\p{N} .,;:!?\-_~=*]*$/u', $child->value ?? '') !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The authored spelling can settle a missing pair before the ordered rounds.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function authoredCappedParagraph(Node $document, array $group, bool $first): bool
    {
        if (
            !$first || $this->w->groupFirst !== 0
            || count($group) !== 1 || count($document->children()) !== 1 || $group[0]->kind !== NodeType::Paragraph
            || $this->w->linkKeys !== [] || $this->w->abbreviations !== [] || ($this->w->options['extensions'] ?? []) !== []
        ) {
            return false;
        }
        $source = $this->w->authored;
        if (
            $source === null || preg_match('/^[ \n\x{FEFF}]/u', $source) === 1 || !str_ends_with($source, "\n")
            || str_ends_with($source, "\n\n") || strpbrk($source, "\\\r\t") !== false
            || preg_match('/ +\n/', $source) === 1
        ) {
            return false;
        }
        if (!Counter::modeledTree($group[0]) || !Counter::shortcutReferenceForms($group[0])) {
            return false;
        }
        $wanted = Counter::treePairCount($group[0]);
        // The plan reason is a whole plan write, so it is read last.
        if ($wanted === null || !in_array($this->w->planWhy?->reason(), ['line start [', 'depth cap'], true)) {
            return false;
        }
        $saved = $this->save();
        $this->w->writeGroup($group);
        $got = Counter::pairs($this->w->lines);
        if ($got !== null && count($got) < $wanted) {
            $parsed = Compare::parseChunk($this->w, $source);
            $paragraph = $parsed->children()[0] ?? null;
            if (
                !$this->w->exhausted() && $paragraph !== null && Counter::treePairs($paragraph) !== null
                && self::matchesGroup($parsed->children(), $group)
            ) {
                $this->w->lines = explode("\n", substr($source, 0, -1));

                return true;
            }
        }
        $this->restore($saved);

        return false;
    }

    /**
     * C2-W-089: the group is parsed again and written again until it reads back as its blocks. `first` says that the
     * group starts the document, where line 1 can open frontmatter (C2-B-161).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function repairGroup(Node $document, array $group, bool $first): void
    {
        $reported = count($this->w->lossLog);
        $memo = new PassMemo();
        $this->dropLinkFallback();
        // A bracket left open in a bracketed node's content would consume that node's closer. These independent
        // escapes are placed before the readback instead of found one nest per parse.
        $forest = [];
        foreach (Forest::simpleSpanForest($group) as $escape) {
            if (!in_array($escape->at, $this->w->escapes[spl_object_id($escape->node)] ?? [], true)) {
                $forest[] = $escape;
            }
        }
        $this->w->roundState()->addEscapes($forest);
        $caret = [];
        foreach (self::caretLineEscapes($group) as $text) {
            if (!in_array(0, $this->w->escapes[spl_object_id($text)] ?? [], true)) {
                $caret[] = new Escape($text, 0);
            }
        }
        $this->w->roundState()->addEscapes($caret);
        $notes = [];
        foreach (Notes::earlyLoneNoteBrackets($this->w, $group) as $escape) {
            if (!in_array($escape->at, $this->w->escapesOf($escape->node), true)) {
                $notes[] = $escape;
            }
        }
        $this->w->roundState()->addEscapes($notes);
        $this->w->kindRounds = true;
        $saved = $this->save();
        $this->repairOnce($document, $group, $first, $memo);
        $kindEscapes = $this->w->escapes;
        if ($this->passSettled($group, $first, $reported)) {
            return;
        }
        $this->restore($saved);
        $before = $this->save();
        // C2-W-005: where that loses a node, the closer repairs give their kind too, the smallest departure that keeps it.
        $this->w->closerKinds = true;
        $this->repairOnce($document, $group, $first, $memo);
        $this->w->closerKinds = false;
        if ($this->passSettled($group, $first, $reported)) {
            return;
        }
        // C2-W-088: where the rounds by kind lose a node, the rounds of the reported openers only give the form.
        $this->restore($before);
        $unrepaired = $this->save();
        $this->w->kindRounds = false;
        $this->repairOnce($document, $group, $first, $memo);
        $this->w->kindRounds = true;
        if ($this->passSettled($group, $first, $reported)) {
            return;
        }
        // C2-W-125: where every form loses a node, a trial that gives the tree only with a backslash behind it is kept.
        $last = $unrepaired;
        $this->w->trialLog = [];
        foreach ([true, false] as $kinds) {
            $this->restore($last);
            $last = $this->save();
            $this->w->wholeTrials = true;
            $this->w->trialsRetested = false;
            $this->w->kindRounds = $kinds;
            $this->repairOnce($document, $group, $first, $memo);
            $this->w->wholeTrials = false;
            $this->w->kindRounds = true;
            $keeps = $this->lostUnspelled($reported) || self::keepsEscapes($this->w->escapes, $kindEscapes);
            if ($keeps && $this->passSettled($group, $first, $reported)) {
                $this->w->trialLog = null;

                return;
            }
        }
        $this->w->trialLog = null;
        $this->restore($last);
        $this->w->kindRounds = false;
        $this->repairOnce($document, $group, $first, $memo);
        $this->w->kindRounds = true;
    }

    /**
     * C2-A-175: whether the pass lost a ruby or small caps. Such a group is judged as carve-js judges it, without the
     * `keepsEscapes` guard.
     */
    private function lostUnspelled(int $reported): bool
    {
        foreach (array_slice($this->w->lossLog, $reported) as [$node]) {
            if (Compare::hasNoSpelling($this->w, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A whole-tree trial can add an escape but does not retract one placed by a prior kind round (C2-W-091).
     *
     * @param array<int, list<int>> $candidate
     * @param array<int, list<int>> $placed
     */
    private static function keepsEscapes(array $candidate, array $placed): bool
    {
        foreach ($placed as $id => $offsets) {
            foreach ($offsets as $at) {
                if (!in_array($at, $candidate[$id] ?? [], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * C2-W-146, C2-W-092: a caret and a space that start a line of paragraph or line block text stay text that
     * `unattached-caption` reports, so the caret takes a backslash (carve-js write-carets.ts).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function caretLineEscapes(array $group): array
    {
        $found = [];
        $stack = [];
        foreach ($group as $node) {
            $stack[] = [$node, false];
        }
        while (($entry = array_pop($stack)) !== null) {
            [$node, $inCaption] = $entry;
            // A term's first line starts behind its marker; its later lines read like paragraph text (C2-B-069).
            // A caption line starts behind its `^` marker.
            if ($node->kind === NodeType::Paragraph) {
                self::scanCaretLines($node->children(), !$inCaption, $found, $inCaption);
            } elseif ($node->kind === NodeType::DefinitionTerm || $node->kind === NodeType::Heading) {
                self::scanCaretLines($node->children(), false, $found);
            } elseif ($node->kind === NodeType::Line) {
                self::testCaretLine($node->children(), 0, $found);
            }
            $below = $inCaption || $node->kind === NodeType::Caption;
            foreach ($node->slotLists() as $children) {
                foreach ($children as $child) {
                    $stack[] = [$child, $below];
                }
            }
        }

        return array_values($found);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param bool $lineStart
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $found
     * @param bool $inCaption
     */
    private static function scanCaretLines(array $nodes, bool $lineStart, array &$found, bool $inCaption = false): void
    {
        $start = $lineStart;
        foreach ($nodes as $at => $node) {
            if ($node->kind === NodeType::SoftBreak || $node->kind === NodeType::HardBreak) {
                $start = true;

                continue;
            }
            if ($node->kind === NodeType::Text) {
                if ($start) {
                    self::testCaretLine($nodes, $at, $found, $inCaption);
                }
                if (($node->value ?? '') !== '') {
                    $start = false;
                }

                continue;
            }
            // Any other node writes a mark or a body first; a break inside it starts a line of the same paragraph.
            if ($node->hasSlot('children')) {
                self::scanCaretLines($node->children(), false, $found, $inCaption);
            }
            $start = false;
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $found
     * @param bool $inCaption
     */
    private static function testCaretLine(array $nodes, int $at, array &$found, bool $inCaption = false): void
    {
        $node = $nodes[$at] ?? null;
        if ($node === null || $node->kind !== NodeType::Text) {
            return;
        }
        $value = $node->value ?? '';
        $next = $nodes[$at + 1] ?? null;
        if (Text::isBreakOnlyCaptionCaret($value, $inCaption, $next?->kind === NodeType::HardBreak)) {
            return;
        }
        $line = preg_match('/^\^ [ \t]*[^ \t]/', $value) === 1;
        // The rule reads a line without its line comment, so a comment alone behind the caret is no content.
        $behind = $next !== null && $next->kind !== NodeType::SoftBreak
            && !($next->kind === NodeType::Comment && $next->field('form') === 'line');
        if ($line || (preg_match('/^\^ [ \t]*$/', $value) === 1 && $behind)) {
            $found[spl_object_id($node)] = $node;
        }
    }

    /**
     * The rounds of one pass (carve-js `repairRounds` and `nextRound`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\PassMemo $memo
     */
    private function repairOnce(Node $document, array $group, bool $first, PassMemo $memo): void
    {
        $w = $this->w;
        $memo->memoPass($w, 'rounds', static fn (): bool => $w->passes()->repairRounds($document, $group, $first));
    }

    /**
     * The rounds of one pass; whether they reached a limit of C2-W-133 (carve-js `repairRounds`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function repairRounds(Node $document, array $group, bool $first): bool
    {
        $this->w->shared->cappedRuns = [];
        $this->w->shared->contentKeys = [];
        $this->w->linkFallback = false;
        $this->w->sawLink = false;
        $reported = count($this->w->lossLog);
        $seen = [];
        $recent = [];
        $nodes = self::groupNodes($group);
        $chain = new Chain();
        $bulk = null;
        for ($round = 0;; $round++) {
            $before = $chain->watch($this->w);
            if ($round > 0) {
                Kinds::releaseLargeGroup($this->w);
                $this->w->parsed = null;
                $this->w->lastCheck = null;
            }
            $this->resetLines();
            $this->w->writeGroup($group);
            foreach ($this->w->lines as $line) {
                $this->w->shared->rewritten += strlen($line) + 1;
            }
            if ($this->w->lines === []) {
                return $this->w->exhausted();
            }
            $key = $this->repairKey($nodes);
            $limited = $round >= self::MAX_ROUNDS || $this->w->exhausted();
            if ($limited || isset($seen[$key])) {
                // carve-js `refuseRepair`: the rounds repeat or run out, so the group's first block has no spelling.
                $this->w->refuse($group[0]);

                if (!$chain->advance($this->w, $group, $recent, $seen, $round, $before, ChainStep::start($this->w), false)) {
                    continue;
                }

                return $limited;
            }
            $seen[$key] = true;
            $recent[] = $key;
            if (count($recent) > self::RECENT_KEYS) {
                unset($seen[array_shift($recent)]);
            }
            $lead = $first && !$this->w->blankFirst;
            $step = ChainStep::start($this->w);
            foreach ($this->w->lines as $line) {
                $step->written += strlen($line) + 1;
            }
            $step->source = $step->written + ($lead ? 0 : 1);
            $bare = $round === 0 && $this->w->kindRounds && !$this->w->closerKinds && !$this->w->wholeTrials ? $this->save() : null;
            $settled = $this->w->roundState()->settle($document, $group, $lead, $round === 0, $step);
            $settled = $settled && !($bulk !== null && $this->reportedOpenersOnly($group, $lead, $bulk));
            $beforeKinds = $this->w->lastCheck?->beforeKinds;
            $bulk = $bare !== null && $beforeKinds !== null ? new BulkKindCandidate($bare, $beforeKinds) : null;
            if (!$chain->advance($this->w, $group, $recent, $seen, $round, $before, $step, $settled)) {
                continue;
            }
            // A limit that the round ran out is caught at the start of the next round, which loses the group.
            if ($settled || $this->w->shared->chars > $this->w->shared->limit) {
                continue;
            }
            $this->finishRounds($group, $first && !$this->w->blankFirst, $reported);

            return $this->w->exhausted();
        }
    }

    /**
     * C2-W-088 (carve-js#6360): where the candidate with every potential opener of the reported kinds does not read
     * back, one candidate from the bare text takes only the escapes the bare parse and that failed verify parse asked
     * for. It is kept where it reads back; otherwise the rounds go on from the failed candidate.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\BulkKindCandidate $bulk
     */
    public function reportedOpenersOnly(array $group, bool $lead, BulkKindCandidate $bulk): bool
    {
        $verify = $this->w->lastCheck;
        if ($verify === null || !$verify->allTicks($verify->constructs)) {
            return false;
        }
        $failed = $this->save();
        $this->restore($bulk->bare);
        $added = [];
        foreach ([...$bulk->reported, ...($verify->beforeKinds ?? $verify->escapes)] as $escape) {
            $id = spl_object_id($escape->node);
            if (!in_array($escape->at, $this->w->escapes[$id] ?? [], true) && !isset($added[$id][$escape->at])) {
                $added[$id][$escape->at] = $escape;
            }
        }
        $this->w->roundState()->addEscapes(array_merge(...array_map(array_values(...), array_values($added))));
        $this->resetLines();
        $this->w->writeGroup($group);
        $parsed = Compare::parseChunk($this->w, $this->w->roundState()->source($lead));
        if (self::matchesGroup($parsed->children(), $group)) {
            $this->w->parsed = $parsed;

            return true;
        }
        $this->restore($failed);

        return false;
    }

    /**
     * The group reads back or asks for no more change: the escapes the rounds placed are cut to those it needs.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $reported
     */
    private function finishRounds(array $group, bool $first, int $reported): void
    {
        $this->trimCappedRuns($group, $first);
        if (count($this->w->lossLog) === $reported) {
            $this->reportUnread($group);
        }
        $this->pruneGroupEscapes($group, $first);
    }

    /**
     * C2-I-118: the rounds would place the escapes behind a capped opener one per round and stop at the first round
     * that reads back. Those placed at once are kept up to the shortest run, in their order, with which the group
     * reads back.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function trimCappedRuns(array $group, bool $first): void
    {
        $w = $this->w;
        $placed = $this->placedCappedRuns();
        $w->shared->cappedRuns = [];
        if ($placed === [] || $w->parsed === null || !self::matchesGroup($w->parsed->children(), $group)) {
            return;
        }
        $written = static function (int $keep) use ($w, $group, $first, $placed): Node {
            $w->passes()->dropEscapes(array_slice($placed, $keep));
            $w->passes()->resetLines();
            $w->writeGroup($group);

            return Compare::parseChunk($w, $w->roundState()->source($first));
        };
        $parsed = $w->parsed;
        $readsBack = static function (int $keep) use ($w, $group, $placed, $written, &$parsed): bool {
            $trial = $written($keep);
            $escapes = array_map(static fn (array $run): Escape => new Escape($run[0], $run[1]), array_slice($placed, $keep));
            $w->roundState()->addEscapes($escapes);
            if (!self::matchesGroup($trial->children(), $group)) {
                return false;
            }
            $parsed = $trial;

            return true;
        };
        // The rounds stop a few escapes short of the end of the construct at most, so the search starts there and widens.
        $low = 0;
        $high = count($placed);
        for ($step = 1; $low < $high && !$w->exhausted(); $step *= 2) {
            $keep = max($low, $high - $step);
            if (!$readsBack($keep)) {
                $low = $keep + 1;

                break;
            }
            $high = $keep;
        }
        while ($low < $high && !$w->exhausted()) {
            $middle = ($low + $high) >> 1;
            if ($readsBack($middle)) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }
        $written($high);
        $w->parsed = $parsed;
    }

    /**
     * The escapes of `cappedRuns` the group still holds: a change of form clears the escapes of the group.
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, int}>
     */
    private function placedCappedRuns(): array
    {
        $placed = [];
        foreach ($this->w->shared->cappedRuns as [$node, $at]) {
            if (in_array($at, $this->w->escapesOf($node), true)) {
                $placed[] = [$node, $at];
            }
        }

        return $placed;
    }

    /**
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> $dropped
     */
    private function dropEscapes(array $dropped): void
    {
        $w = $this->w;
        foreach ($dropped as [$node, $at]) {
            $id = spl_object_id($node);
            $w->escapes[$id] = array_values(array_filter($w->escapes[$id] ?? [], static fn (int $offset): bool => $offset !== $at));
        }
    }

    /**
     * The rounds ended with no loss reported, yet a block reads back different: the first such block is lost.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function reportUnread(array $group): void
    {
        $parsed = $this->w->parsed?->children() ?? [];
        $count = count($group);
        for ($at = 0, $n = max($count, count($parsed)); $at < $n; $at++) {
            $block = $parsed[$at] ?? null;
            if ($block !== null && $at < $count && Compare::writerEqual($this->w, $group[$at], $block)) {
                continue;
            }
            $expected = $group[min($at, $count - 1)];
            $this->w->lose($block === null || !$this->w->stageB ? $expected : $this->unreadNode($expected, $block), null);

            return;
        }
    }

    /**
     * The first differing child or title node of an unread block, where the loss is reported (carve-js `unreadNode`).
     */
    private function unreadNode(Node $expected, Node $actual): Node
    {
        $node = $expected;
        $read = $actual;
        while ($read !== null && $node->type === $read->type) {
            $next = $this->firstDiffering($node, $read);
            if ($next === null) {
                break;
            }
            [$node, $read] = $next;
        }

        return $node;
    }

    /**
     * @return array{\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node|null}|null
     */
    private function firstDiffering(Node $node, Node $read): ?array
    {
        $slots = $read->slotLists();
        foreach ($node->slotLists() as $name => $children) {
            $readChildren = $slots[$name] ?? [];
            foreach ($children as $at => $child) {
                $candidate = $readChildren[$at] ?? null;
                if ($candidate === null || !Compare::writerEqual($this->w, $child, $candidate)) {
                    return [$child, $candidate];
                }
            }
        }

        return null;
    }
}
