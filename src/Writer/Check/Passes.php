<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Json\TreeEquality;

/**
 * The passes of the repair of a group (C2-W-089, C2-W-005, C2-W-088, C2-W-125), a port of carve-js write.ts
 * `repairGroup` to `finishRounds`: the rounds run by kind first, then with the closer kinds, by the reported openers
 * only, with the whole-tree trials, and last by openers again, each through the pass memo (`PassMemo`). The pair
 * rounds of C2-W-146 run around them. Not ported yet: the star and note cases of `prunableOpener`.
 *
 * @internal
 */
final class Passes
{
    /**
     * @var array{string, int, array<int, true>}|null The source, line start and note offsets `behindNoteOpener` last
     *     scanned.
     */
    private static ?array $noteSpans = null;

    /**
     * @var int The rounds of one pass at most (carve-js `history.rounds > 8192`).
     */
    private const MAX_ROUNDS = 8192;

    /**
     * @var int The repair keys a pass remembers to see a repeated round (carve-js `history.recent`).
     */
    private const RECENT_KEYS = 16;

    // C2-W-146: the pair rounds of a group at most (carve-js `MAX_PAIR_ROUNDS`).
    /**
     * @var int
     */
    private const MAX_PAIR_ROUNDS = 64;

    /**
     * C2-W-146, C2-W-089 (carve-js `writeOrdinaryGroup` and `repairPairEscapes`): the pair escapes of the group are
     * placed before the first write, and new ones go through the repair again until no pair is left. A pair round that
     * loses a node is taken back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public static function writeGroup(WriterState $w, Node $document, array $group, bool $first): void
    {
        $w->group = $group;
        $early = [];
        foreach (Notes::earlyTextNoteClosers($w, $group) as $escape) {
            if (!in_array($escape->at, $w->escapesOf($escape->node), true)) {
                $early[] = $escape;
            }
        }
        Round::addEscapes($w, $early);
        // carve-js `pairReach`: plain paragraphs take their pair escapes before the write (EARLY_PAIRS), any other
        // group once its other escapes are settled (LATE_PAIRS).
        if (self::onlyPlain($group)) {
            Round::addEscapes($w, $w->pairEscapes($group));
        }
        if (!self::authoredCappedParagraph($w, $document, $group, $first)) {
            self::repairGroup($w, $document, $group, $first);
        }
        for ($round = 0; $round < self::MAX_PAIR_ROUNDS; $round++) {
            $asked = $w->pairEscapes($group);
            if ($asked === []) {
                return;
            }
            $before = self::save($w);
            Round::addEscapes($w, $asked);
            self::repairGroup($w, $document, $group, $first);
            if (count($w->lossLog) > $before->losses) {
                self::restore($w, $before);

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
            if ($node->type !== 'paragraph' || $node->field('metadata') !== null) {
                return false;
            }
            foreach ($node->children() as $child) {
                if ($child->type !== 'text' || preg_match('/^[\p{L}\p{N} .,;:!?\-_~=*]*$/u', $child->value ?? '') !== 1) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The authored spelling can settle a missing pair before the ordered rounds.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function authoredCappedParagraph(WriterState $w, Node $document, array $group, bool $first): bool
    {
        if (
            !in_array($w->planWhy, ['line start [', 'depth cap'], true) || !$first || $w->groupFirst !== 0
            || count($group) !== 1 || count($document->children()) !== 1 || $group[0]->type !== 'paragraph'
            || $w->linkKeys !== [] || $w->abbreviations !== [] || ($w->options['extensions'] ?? []) !== []
        ) {
            return false;
        }
        $source = $w->authored;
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
        if ($wanted === null) {
            return false;
        }
        $saved = self::save($w);
        $w->writeGroup($group);
        $got = Counter::pairs($w->lines);
        if ($got !== null && count($got) < $wanted) {
            $parsed = Compare::parseChunk($w, $source);
            $paragraph = $parsed->children()[0] ?? null;
            if (
                !$w->exhausted() && $paragraph !== null && Counter::treePairs($paragraph) !== null
                && self::matchesGroup($parsed->children(), $group)
            ) {
                $w->lines = explode("\n", substr($source, 0, -1));

                return true;
            }
        }
        self::restore($w, $saved);

        return false;
    }

    /**
     * C2-W-089: the group is parsed again and written again until it reads back as its blocks. `first` says that the
     * group starts the document, where line 1 can open frontmatter (C2-B-161).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public static function repairGroup(WriterState $w, Node $document, array $group, bool $first): void
    {
        $reported = count($w->lossLog);
        $memo = new PassMemo();
        self::dropLinkFallback($w);
        // A bracket left open in a bracketed node's content would consume that node's closer. These independent
        // escapes are placed before the readback instead of found one nest per parse.
        $forest = [];
        foreach (Forest::simpleSpanForest($group) as $escape) {
            if (!in_array($escape->at, $w->escapes[spl_object_id($escape->node)] ?? [], true)) {
                $forest[] = $escape;
            }
        }
        Round::addEscapes($w, $forest);
        $caret = [];
        foreach (self::caretLineEscapes($group) as $text) {
            if (!in_array(0, $w->escapes[spl_object_id($text)] ?? [], true)) {
                $caret[] = new Escape($text, 0);
            }
        }
        Round::addEscapes($w, $caret);
        $notes = [];
        foreach (Notes::earlyLoneNoteBrackets($w, $group) as $escape) {
            if (!in_array($escape->at, $w->escapesOf($escape->node), true)) {
                $notes[] = $escape;
            }
        }
        Round::addEscapes($w, $notes);
        $w->kindRounds = true;
        $saved = self::save($w);
        self::repairOnce($w, $document, $group, $first, $memo);
        $kindEscapes = $w->escapes;
        if (self::passSettled($w, $group, $first, $reported)) {
            return;
        }
        self::restore($w, $saved);
        $before = self::save($w);
        // C2-W-005: where that loses a node, the closer repairs give their kind too, the smallest departure that keeps it.
        $w->closerKinds = true;
        self::repairOnce($w, $document, $group, $first, $memo);
        $w->closerKinds = false;
        if (self::passSettled($w, $group, $first, $reported)) {
            return;
        }
        // C2-W-088: where the rounds by kind lose a node, the rounds of the reported openers only give the form.
        self::restore($w, $before);
        $unrepaired = self::save($w);
        $w->kindRounds = false;
        self::repairOnce($w, $document, $group, $first, $memo);
        $w->kindRounds = true;
        if (self::passSettled($w, $group, $first, $reported)) {
            return;
        }
        // C2-W-125: where every form loses a node, a trial that gives the tree only with a backslash behind it is kept.
        $last = $unrepaired;
        $w->trialLog = [];
        foreach ([true, false] as $kinds) {
            self::restore($w, $last);
            $last = self::save($w);
            $w->wholeTrials = true;
            $w->trialsRetested = false;
            $w->kindRounds = $kinds;
            self::repairOnce($w, $document, $group, $first, $memo);
            $w->wholeTrials = false;
            $w->kindRounds = true;
            $keeps = self::lostUnspelled($w, $reported) || self::keepsEscapes($w->escapes, $kindEscapes);
            if ($keeps && self::passSettled($w, $group, $first, $reported)) {
                $w->trialLog = null;

                return;
            }
        }
        $w->trialLog = null;
        self::restore($w, $last);
        $w->kindRounds = false;
        self::repairOnce($w, $document, $group, $first, $memo);
        $w->kindRounds = true;
    }

    /**
     * C2-A-175: whether the pass lost a ruby or small caps. Such a group is judged as carve-js judges it, without the
     * `keepsEscapes` guard.
     */
    private static function lostUnspelled(WriterState $w, int $reported): bool
    {
        foreach (array_slice($w->lossLog, $reported) as [$node]) {
            if (Compare::hasNoSpelling($w, $node)) {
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
        $stack = $group;
        while (($node = array_pop($stack)) !== null) {
            // A term's first line starts behind its marker; its later lines read like paragraph text (C2-B-069).
            if ($node->type === 'paragraph') {
                self::scanCaretLines($node->children(), true, $found);
            } elseif ($node->type === 'definition_term') {
                self::scanCaretLines($node->children(), false, $found);
            } elseif ($node->type === 'line') {
                self::testCaretLine($node->children(), 0, $found);
            }
            foreach ($node->slotLists() as $children) {
                array_push($stack, ...$children);
            }
        }

        return array_values($found);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param bool $lineStart
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $found
     */
    private static function scanCaretLines(array $nodes, bool $lineStart, array &$found): void
    {
        $start = $lineStart;
        foreach ($nodes as $at => $node) {
            if ($node->type === 'soft_break' || $node->type === 'hard_break') {
                $start = true;

                continue;
            }
            if ($node->type === 'text') {
                if ($start) {
                    self::testCaretLine($nodes, $at, $found);
                }
                if (($node->value ?? '') !== '') {
                    $start = false;
                }

                continue;
            }
            // Any other node writes a mark or a body first; a break inside it starts a line of the same paragraph.
            if ($node->hasSlot('children')) {
                self::scanCaretLines($node->children(), false, $found);
            }
            $start = false;
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $found
     */
    private static function testCaretLine(array $nodes, int $at, array &$found): void
    {
        $node = $nodes[$at] ?? null;
        if ($node === null || $node->type !== 'text') {
            return;
        }
        $value = $node->value ?? '';
        $line = preg_match('/^\^ [ \t]*[^ \t]/', $value) === 1;
        // The rule reads a line without its line comment, so a comment alone behind the caret is no content.
        $next = $nodes[$at + 1] ?? null;
        $behind = $next !== null && !$next->isBreak() && !($next->type === 'comment' && $next->field('form') === 'line');
        if ($line || (preg_match('/^\^ [ \t]*$/', $value) === 1 && $behind)) {
            $found[spl_object_id($node)] = $node;
        }
    }

    /**
     * The rounds of one pass (carve-js `repairRounds` and `nextRound`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\PassMemo $memo
     */
    private static function repairOnce(WriterState $w, Node $document, array $group, bool $first, PassMemo $memo): void
    {
        $memo->memoPass($w, 'rounds', static fn (): bool => self::repairRounds($w, $document, $group, $first));
    }

    /**
     * The rounds of one pass; whether they reached a limit of C2-W-133 (carve-js `repairRounds`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function repairRounds(WriterState $w, Node $document, array $group, bool $first): bool
    {
        $w->shared->cappedRuns = [];
        $w->shared->contentKeys = [];
        $w->linkFallback = false;
        $w->sawLink = false;
        $reported = count($w->lossLog);
        $seen = [];
        $recent = [];
        $nodes = self::groupNodes($group);
        $chain = new Chain();
        for ($round = 0;; $round++) {
            $before = $chain->watch($w);
            if ($round > 0) {
                Kinds::releaseLargeGroup($w);
                $w->parsed = null;
                $w->lastCheck = null;
            }
            self::resetLines($w);
            $w->writeGroup($group);
            foreach ($w->lines as $line) {
                $w->shared->rewritten += strlen($line) + 1;
            }
            if ($w->lines === []) {
                return $w->exhausted();
            }
            $key = self::repairKey($w, $nodes);
            $limited = $round >= self::MAX_ROUNDS || $w->exhausted();
            if ($limited || isset($seen[$key])) {
                // carve-js `refuseRepair`: the rounds repeat or run out, so the group's first block has no spelling.
                $w->refuse($group[0]);

                if (!$chain->advance($w, $group, $recent, $seen, $round, $before, ChainStep::start($w), false)) {
                    continue;
                }

                return $limited;
            }
            $seen[$key] = true;
            $recent[] = $key;
            if (count($recent) > self::RECENT_KEYS) {
                unset($seen[array_shift($recent)]);
            }
            $lead = $first && !$w->blankFirst;
            $step = ChainStep::start($w);
            foreach ($w->lines as $line) {
                $step->written += strlen($line) + 1;
            }
            $step->source = $step->written + ($lead ? 0 : 1);
            $settled = Round::settle($w, $document, $group, $lead, $round === 0, $step);
            if (!$chain->advance($w, $group, $recent, $seen, $round, $before, $step, $settled)) {
                continue;
            }
            // A limit that the round ran out is caught at the start of the next round, which loses the group.
            if ($settled || $w->shared->chars > $w->shared->limit) {
                continue;
            }
            self::finishRounds($w, $group, $first && !$w->blankFirst, $reported);

            return $w->exhausted();
        }
    }

    /**
     * The group reads back or asks for no more change: the escapes the rounds placed are cut to those it needs.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $reported
     */
    private static function finishRounds(WriterState $w, array $group, bool $first, int $reported): void
    {
        self::trimCappedRuns($w, $group, $first);
        if (count($w->lossLog) === $reported) {
            self::reportUnread($w, $group);
        }
        self::pruneGroupEscapes($w, $group, $first);
    }

    /**
     * C2-I-118: the rounds would place the escapes behind a capped opener one per round and stop at the first round
     * that reads back. Those placed at once are kept up to the shortest run, in their order, with which the group
     * reads back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function trimCappedRuns(WriterState $w, array $group, bool $first): void
    {
        $placed = self::placedCappedRuns($w);
        $w->shared->cappedRuns = [];
        if ($placed === [] || $w->parsed === null || !self::matchesGroup($w->parsed->children(), $group)) {
            return;
        }
        $written = static function (int $keep) use ($w, $group, $first, $placed): Node {
            self::dropEscapes($w, array_slice($placed, $keep));
            self::resetLines($w);
            $w->writeGroup($group);

            return Compare::parseChunk($w, Round::source($w, $first));
        };
        $parsed = $w->parsed;
        $readsBack = static function (int $keep) use ($w, $group, $placed, $written, &$parsed): bool {
            $trial = $written($keep);
            Round::addEscapes($w, array_map(static fn (array $run): Escape => new Escape($run[0], $run[1]), array_slice($placed, $keep)));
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
    private static function placedCappedRuns(WriterState $w): array
    {
        $placed = [];
        foreach ($w->shared->cappedRuns as [$node, $at]) {
            if (in_array($at, $w->escapesOf($node), true)) {
                $placed[] = [$node, $at];
            }
        }

        return $placed;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, int}> $dropped
     */
    private static function dropEscapes(WriterState $w, array $dropped): void
    {
        foreach ($dropped as [$node, $at]) {
            $id = spl_object_id($node);
            $w->escapes[$id] = array_values(array_filter($w->escapes[$id] ?? [], static fn (int $offset): bool => $offset !== $at));
        }
    }

    /**
     * The rounds ended with no loss reported, yet a block reads back different: the first such block is lost.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function reportUnread(WriterState $w, array $group): void
    {
        $parsed = $w->parsed?->children() ?? [];
        $count = count($group);
        for ($at = 0, $n = max($count, count($parsed)); $at < $n; $at++) {
            $block = $parsed[$at] ?? null;
            if ($block !== null && $at < $count && Compare::writerEqual($w, $group[$at], $block)) {
                continue;
            }
            $w->lose($group[min($at, $count - 1)], null);

            return;
        }
    }

    /**
     * C2-W-003: each prunable backslash of the written group that the group reads back without is taken out of the
     * lines, left to right (carve-js `pruneGroupEscapes`, without the batch rounds of `pruneBatch`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function pruneGroupEscapes(WriterState $w, array $group, bool $first): void
    {
        $source = Round::source($w, $first);
        for ($at = strpos($source, '\\'); $at !== false; $at = strpos($source, '\\', $at + 1)) {
            if ($w->exhausted()) {
                break;
            }
            $before = $at > 0 ? ($source[$at - 1] ?? '') : '';
            // C2-W-125, case two: a backslash directly behind a quote mark is the escape of the neighbor that decides its direction.
            $quoted = $before === '"' || $before === "'";
            if ($quoted || self::reportedBraceEscape($w, $source, $at) || !self::prunableOpener($w, $source, $at)) {
                continue;
            }
            $candidate = substr($source, 0, $at) . substr($source, $at + 1);
            $parsed = Compare::parseChunk($w, $candidate);
            if (self::matchesGroup($parsed->children(), $group)) {
                $source = $candidate;
                $w->parsed = $parsed;
                $at--;
            }
        }
        // C2-W-099: a repair for a different construct can leave a hyphen run with more escapes than its canonical
        // every-second-hyphen form. Three hyphens retain the thematic-break-safe spelling. Keep the compact form only
        // when the entire group still reads back unchanged.
        $canonical = preg_replace_callback(
            '/(?<!\\\\)(?:\\\\?-){4,}/',
            static function (array $match): string {
                $length = substr_count($match[0], '-');

                return str_repeat('-\\-', intdiv($length, 2)) . ($length % 2 === 1 ? '-' : '');
            },
            $source,
        );
        if ($canonical !== null && $canonical !== $source && !$w->exhausted()) {
            $parsed = Compare::parseChunk($w, $canonical);
            if (self::matchesGroup($parsed->children(), $group)) {
                $source = $canonical;
                $w->parsed = $parsed;
            }
        }
        $lines = substr($source, $first ? 0 : 1, -1);
        $w->lines = explode("\n", $lines);
    }

    /**
     * A backslash placed by a reported brace kind stays even when removing it would still read back.
     */
    private static function reportedBraceEscape(WriterState $w, string $source, int $at): bool
    {
        if (($source[$at + 1] ?? '') !== '{') {
            return false;
        }
        $kinds = $w->shared->reportedBraceKinds;

        return isset($kinds['{']) || isset($kinds['{' . ($source[$at + 2] ?? '')]);
    }

    /**
     * The backslashes the prune may take out (carve-js `prunableOpener`). Not ported yet, so kept: a `\*` behind a
     * break, a `\^` in link text, a `\[^]` and a `{#` brace beside an escaped hyphen.
     */
    private static function prunableOpener(WriterState $w, string $source, int $at): bool
    {
        $next = $source[$at + 1] ?? '';
        // C2-W-125, case five: behind a text `^[` whose caret pairs are ordinary brackets, link text can start with a
        // bare caret.
        if ($next === '^') {
            return ($at > 0 ? ($source[$at - 1] ?? '') : '') === '[' && !self::isNoteBracket($source, $at - 1)
                && self::behindNoteOpener($source, $at);
        }
        if ($next === '[') {
            return self::prunableBracket($source, $at);
        }
        if ($next !== '{') {
            return false;
        }
        $mark = $source[$at + 2] ?? '';
        if ($mark === '/' || $mark === '*') {
            return !self::opensBarePair($w, $at);
        }
        if ($mark !== '#') {
            return false;
        }
        $close = strpos($source, '}', $at + 3);
        $dash = strpos($source, '\\-', $at + 3);

        return $close !== false && ($dash === false || $dash > $close);
    }

    private static function prunableBracket(string $source, int $at): bool
    {
        if (substr($source, $at + 2, 4) !== '----') {
            return false;
        }
        if (($at > 0 ? ($source[$at - 1] ?? '') : '') !== '^') {
            return true;
        }
        $close = strpos($source, ']', $at + 2);
        $lineEnd = strpos($source, "\n", $at + 2);

        return $close === false || ($lineEnd !== false && $close > $lineEnd);
    }

    /**
     * Whether the bracket at `at` follows a caret, with or without a backslash between them.
     */
    private static function isNoteBracket(string $source, int $at): bool
    {
        $before = substr($source, max(0, $at - 2), min(2, $at));

        return str_ends_with($before, '^') || $before === '^\\';
    }

    /**
     * Whether the offset `at` stands inside the brackets of a `^[` on its line, its backslashes read as text. The
     * offsets of the last line asked are kept, as the prune asks for each backslash of it.
     */
    private static function behindNoteOpener(string $source, int $at): bool
    {
        $found = $at === 0 ? false : strrpos($source, "\n", $at - strlen($source));
        $lineStart = $found === false ? 0 : $found + 1;
        if (self::$noteSpans === null || self::$noteSpans[0] !== $source || self::$noteSpans[1] !== $lineStart) {
            self::$noteSpans = [$source, $lineStart, self::noteSpans($source, $lineStart)];
        }

        return isset(self::$noteSpans[2][$at]);
    }

    /**
     * @return array<int, true>
     */
    private static function noteSpans(string $source, int $lineStart): array
    {
        $inside = [];
        $open = [];
        $notes = 0;
        for ($at = $lineStart, $n = strlen($source); $at < $n && $source[$at] !== "\n"; $at++) {
            if ($notes > 0) {
                $inside[$at] = true;
            }
            if ($source[$at] === '[') {
                $note = self::isNoteBracket($source, $at);
                $open[] = $note;
                $notes += $note ? 1 : 0;
            } elseif ($source[$at] === ']' && ($at > 0 ? ($source[$at - 1] ?? '') : '') !== '\\' && array_pop($open) === true) {
                $notes--;
            }
        }

        return $inside;
    }

    /**
     * Whether the parse opens a bare emphasis or strong at the mark behind the `\{` at `at`. Without the backslash `{`
     * and the mark read as one braced opener, so that pair cannot form and the backslash stays (C2-I-057).
     */
    private static function opensBarePair(WriterState $w, int $at): bool
    {
        $pending = $w->parsed?->children() ?? [];
        while (($node = array_pop($pending)) !== null) {
            if (($node->type === 'emphasis' || $node->type === 'strong') && $node->start === $at + 2) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function matchesGroup(array $parsed, array $group): bool
    {
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $at => $node) {
            if (!Compare::treesEqual($node, $group[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-A-175: a ruby or small caps has no spelling, so its loss alone is no sign of a pass that failed, where the group
     * reads back as its tree with each such node read as its content.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $reported
     */
    private static function onlyUnspelledLost(WriterState $w, array $group, bool $first, int $reported): bool
    {
        foreach (array_slice($w->lossLog, $reported) as [$node]) {
            if (!Compare::hasNoSpelling($w, $node)) {
                return false;
            }
        }
        $parsed = Compare::parseChunk($w, Round::source($w, $first && !$w->blankFirst))->children();
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $index => $block) {
            $read = Compare::withLostContentRead($w, $group[$index]) ?? $group[$index]->toArray();
            if (!TreeEquality::same($read, $block->toArray())) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-075 (carve#6813): a pass settles the group where it reports no loss.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $reported
     * @param bool $first
     */
    private static function passSettled(WriterState $w, array $group, bool $first, int $reported): bool
    {
        if ($w->exhausted()) {
            return false;
        }
        if (count($w->lossLog) === $reported) {
            return true;
        }
        if (self::onlyUnspelledLost($w, $group, $first, $reported)) {
            return true;
        }
        if ($w->verbatimGroupWriter === null || !self::onlyKeysLost($w, $reported)) {
            return false;
        }
        $trial = clone $w;
        $trial->groupWriter = $w->verbatimGroupWriter;
        $trial->lines = [];
        $trial->starts = [];
        $trial->writeGroup($group);
        $parsed = Compare::parseChunk($trial, Round::source($trial, $first && !$w->blankFirst));
        if ($trial->exhausted() || !self::matchesGroup($parsed->children(), $group)) {
            return false;
        }
        $w->lines = $trial->lines;
        $w->starts = $trial->starts;
        $w->groupCandidate = $trial->groupCandidate;
        $w->groupBare = $trial->groupBare;
        $w->rollBackLosses($reported);

        return true;
    }

    private static function onlyKeysLost(WriterState $w, int $reported): bool
    {
        foreach (array_slice($w->lossLog, $reported) as [, $field]) {
            if ($field !== 'key') {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-133: the repair state of the group, including the attempts that can change its next round. A node without
     * escapes, form, attempt or loss adds nothing (carve-js `repairKey`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The nodes of the group (carve-js `groupNodes`).
     */
    private static function repairKey(WriterState $w, array $nodes): string
    {
        $states = '';
        foreach ($nodes as $node) {
            $id = spl_object_id($node);
            $escapes = $node->type === 'text' ? ($w->escapes[$id] ?? null) : null;
            $form = $w->forms[$id] ?? null;
            $attempt = $w->attempts[$id] ?? null;
            $lost = isset($w->lost[$id]);
            if ($escapes === null && $form === null && $attempt === null && !$lost) {
                continue;
            }
            $tried = '';
            foreach ($attempt->escapes ?? [] as $escape) {
                $tried .= spl_object_id($escape->node) . ".{$escape->at},";
            }
            $states .= $id . ':' . ($escapes === null ? '-' : implode(',', $escapes)) . ':' . ($form ?? '-') . ':'
                . ($attempt->step ?? '-') . ":{$tried}:" . ($lost ? 1 : 0) . ';';
        }

        return json_encode([$w->lines, $w->blankFirst, count($w->lossLog)]) . $states;
    }

    /**
     * The nodes of `group`, each once (carve-js `groupNodes`).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function groupNodes(array $group): array
    {
        $nodes = [];
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            $nodes[] = $node;
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }

        return $nodes;
    }

    private static function dropLinkFallback(WriterState $w): void
    {
        foreach ($w->linkPlaced as $id => $placed) {
            if (isset($w->escapes[$id])) {
                $w->escapes[$id] = array_values(array_filter($w->escapes[$id], static fn (int $at): bool => !isset($placed[$at])));
            }
        }
        $w->linkPlaced = [];
    }

    private static function resetLines(WriterState $w): void
    {
        foreach (array_keys($w->glued) as $id) {
            if (($w->forms[$id] ?? 0) === 1) {
                unset($w->forms[$id]);
            }
        }
        $w->glued = [];
        $w->lines = [];
        $w->starts = [];
    }

    private static function save(WriterState $w): GroupSnapshot
    {
        return new GroupSnapshot(
            $w->lines,
            $w->escapes,
            $w->escaped,
            $w->forms,
            $w->glued,
            $w->bracedAnyway,
            self::copyAttempts($w->attempts),
            $w->blankFirst,
            count($w->lossLog),
            $w->parsed,
        );
    }

    private static function restore(WriterState $w, GroupSnapshot $saved): void
    {
        $w->lines = $saved->lines;
        $w->escapes = $saved->escapes;
        $w->escaped = $saved->escaped;
        $w->forms = $saved->forms;
        $w->glued = $saved->glued;
        $w->bracedAnyway = $saved->bracedAnyway;
        $w->attempts = self::copyAttempts($saved->attempts);
        $w->blankFirst = $saved->blankFirst;
        $w->rollBackLosses($saved->losses);
        $w->parsed = $saved->parsed;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Attempt> $attempts
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Attempt>
     */
    private static function copyAttempts(array $attempts): array
    {
        $copy = [];
        foreach ($attempts as $id => $attempt) {
            $copy[$id] = new Attempt($attempt->step, $attempt->escapes, $attempt->node);
        }

        return $copy;
    }
}
