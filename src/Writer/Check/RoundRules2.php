<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterTables;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 * @internal
 */
trait RoundRules2
{
    /**
     * C2-W-093, C2-W-010: a braced emphasis or strong whose content closer took a backslash gives the same backslash
     * to each braced node of the group with the same content.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function extendClosers(WriterState $w, Check $check, array $group): void
    {
        if ($check->earlyClosers === []) {
            return;
        }
        $asked = [];
        $shapes = [];
        foreach ($check->earlyClosers as [$owner, $escape]) {
            $path = self::pathTo($owner, $escape->node);
            if ($path === null) {
                continue;
            }
            $asked[self::contentKey($w, $owner)] = [$owner, $path, $escape->at];
            $shapes[self::shapeOf($owner)] = true;
        }
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
            $braced = self::writtenBraced($w, $node) && isset($shapes[self::shapeOf($node)]);
            $found = $braced ? ($asked[self::contentKey($w, $node)] ?? null) : null;
            $text = $found === null || $found[0] === $node ? null : self::follow($node, $found[1]);
            if ($text !== null && Compare::escapeAt($check, $text, $found[2])) {
                Check::add($check->closers, $check->last());
            }
        }
    }

    private static function shapeOf(Node $node): string
    {
        return ($node->type) . ' ' . count($node->children());
    }

    private static function writtenBraced(WriterState $w, Node $node): bool
    {
        return ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong)
            && ($w->isBracedAnyway($node) || ($w->forms[spl_object_id($node)] ?? 0) > 0);
    }

    /**
     * The type and fields of `node` and of everything below it, without positions.
     */
    private static function contentKey(WriterState $w, Node $node): string
    {
        $id = spl_object_id($node);
        $known = $w->shared->contentKeys[$id] ?? null;
        if ($known !== null) {
            return $known;
        }
        $fields = $node->fieldMap();
        unset($fields['pos'], $fields['children']);
        $children = implode(',', array_map(static fn (Node $child): string => self::contentKey($w, $child), $node->children()));
        $key = json_encode($fields) . "[{$children}]";
        $w->shared->held[] = $node;
        $w->shared->contentKeys[$id] = $key;

        return $key;
    }

    /**
     * @return list<int>|null
     */
    private static function pathTo(Node $from, Node $text): ?array
    {
        if ($from === $text) {
            return [];
        }
        foreach ($from->children() as $at => $child) {
            $rest = self::pathTo($child, $text);
            if ($rest !== null) {
                return [$at, ...$rest];
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $from
     * @param list<int> $path
     */
    private static function follow(Node $from, array $path): ?Node
    {
        $node = $from;
        foreach ($path as $at) {
            $node = $node?->children()[$at] ?? null;
        }

        return $node?->kind === NodeType::Text ? $node : null;
    }

    /**
     * C2-W-092, C2-W-152: a line whose opener this round escapes takes no second backslash on that opener.
     */
    private static function dropLineDuplicates(Check $check): void
    {
        if ($check->lineEscapes === []) {
            return;
        }
        $trials = [];
        foreach ($check->trials as $trial) {
            $trials[spl_object_id($trial)] = true;
        }
        for ($place = count($check->escapes) - 1; $place >= 0; $place--) {
            $escape = $check->escapes[$place];
            $line = $check->lineEscapes[spl_object_id($escape->node)] ?? null;
            $opener = $line !== null && in_array($escape->at, Compare::openerOffsets($escape->node->value ?? ''), true);
            if (!$opener || isset($line[$escape->at])) {
                continue;
            }
            if (isset($trials[spl_object_id($escape)]) || isset($check->ownEscapes[spl_object_id($escape->node)][$escape->at])) {
                array_splice($check->escapes, $place, 1);
            }
        }
    }

    /**
     * The group written with the escapes `escapes` and parsed (carve-js `groupTree`).
     *
     * @phpstan-impure
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $escapes
     */
    private static function groupTree(WriterState $w, array $group, bool $first, array $escapes): Node
    {
        self::useEscapes($w, $escapes, $group);
        $w->lines = [];
        $w->starts = [];
        $w->writeGroup($group);

        return Compare::parseChunk($w, self::source($w, $first));
    }

    /**
     * C2-W-125: once every other form lost a node, a trial that gives the tree with every placed escape is taken.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $placed
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     */
    private static function givesTree(WriterState $w, array $group, bool $first, array $placed, Node $node, int $at): bool
    {
        $all = $placed;
        self::insert($all, new Escape($node, $at));
        $parsed = self::groupTree($w, $group, $first, $all)->children();
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $index => $block) {
            if (Compare::writerEqual($w, $group[$index], $block)) {
                continue;
            }
            $read = Compare::withLostContentRead($w, $group[$index]);
            if ($read === null || TreeEquality::fingerprint($read) !== $block->print()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a trial escape changes the tree with earlier escapes in place, or gives it in a form of `wholeTrials`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param bool $first
     */
    private static function isAsked(WriterState $w, array $group, bool $first, Node $node, int $at): bool
    {
        $saved = self::save($w);
        $order = [];
        self::textOrder($group, $order);
        $rank = $order[spl_object_id($node)] ?? -1;
        $left = [];
        foreach ($w->escapes as $id => $offsets) {
            $own = $order[$id] ?? -1;
            if ($own < $rank) {
                $left[$id] = $offsets;
            } elseif ($id === spl_object_id($node)) {
                $left[$id] = array_values(array_filter($offsets, static fn (int $offset): bool => $offset < $at));
            }
        }
        $escaped = $left;
        $escaped[spl_object_id($node)] = [...($left[spl_object_id($node)] ?? []), $at];
        $w->escaped[spl_object_id($node)] = $node;
        $without = self::groupTree($w, $group, $first, $left);
        $asked = !Compare::treesEqual(self::groupTree($w, $group, $first, $escaped), $without);
        if (!$asked) {
            PassMemo::noteRead($w, PassMemo::READ_WHOLE_TRIALS);
            $asked = $w->wholeTrials && self::givesTree($w, $group, $first, $saved['escapes'], $node, $at);
            if (!$w->wholeTrials) {
                $kept = $saved['escapes'];
                PassMemo::noteWholeTest($w, static fn (): bool => self::givesTree($w, $group, $first, $kept, $node, $at));
            }
        }
        self::restore($w, $saved);

        return $asked;
    }

    /**
     * Text nodes in source order, so a trial sees the escapes already placed to its left.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param array<int, int> $order
     */
    private static function textOrder(array $nodes, array &$order): void
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                $order[spl_object_id($node)] = count($order);
            }
            foreach ($node->slotLists() as $slot) {
                self::textOrder($slot, $order);
            }
        }
    }

    /**
     * The trial log a retest of the round reads, or null where the round asks for a change, loses nothing, or finds
     * the log empty or closed (none, retested or past its cap). The pass notes which of them it read (`PassMemo`).
     *
     * @return non-empty-list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private static function retestLog(WriterState $w, Check $check): ?array
    {
        $log = $w->trialLog;
        if ($check->changes() > 0 || $check->losses === []) {
            return null;
        }
        if ($log === null || $w->trialsRetested || count($log) > self::MAX_RETESTED_TRIALS) {
            PassMemo::noteLogClosed($w);

            return null;
        }
        PassMemo::noteRead($w, PassMemo::READ_TRIAL_LOG);

        return $log === [] ? null : $log;
    }

    /**
     * C2-W-125: where the pass loses a node, the trials of its log are tested again together with the other escapes
     * the pass asked for, fewest first, and the first set that gives the tree is taken.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param bool $first
     */
    private static function retestTrials(WriterState $w, array $group, bool $first, Check $check): void
    {
        $log = self::retestLog($w, $check);
        if ($log === null) {
            return;
        }
        $w->trialsRetested = true;
        $saved = self::save($w);
        $base = $w->escapes;
        $log = array_values(array_filter(
            $log,
            static fn (Escape $entry): bool => !in_array($entry->at, $base[spl_object_id($entry->node)] ?? [], true),
        ));
        if ($log === []) {
            return;
        }
        $found = -1;
        foreach (self::subsetOrder($w, count($log)) as $subset) {
            if ($w->shared->chars > $w->shared->limit || $w->shared->rewritten > $w->shared->limit) {
                break;
            }
            $escapes = $base;
            foreach ($log as $bit => $entry) {
                if (($subset & (1 << $bit)) !== 0) {
                    self::insert($escapes, $entry);
                }
            }
            $parsed = self::groupTree($w, $group, $first, $escapes);
            if ($w->shared->chars > $w->shared->limit || $w->shared->rewritten > $w->shared->limit) {
                break;
            }
            if (self::groupEqual($w, $group, $parsed->children())) {
                $found = $subset;

                break;
            }
        }
        self::restore($w, $saved);
        if ($found < 0) {
            return;
        }
        foreach ($log as $bit => $escape) {
            if (($found & (1 << $bit)) !== 0) {
                $check->escapes[] = $escape;
            }
        }
    }

    /**
     * @return list<int>
     */
    private static function subsetOrder(WriterState $w, int $length): array
    {
        if (!isset($w->subsetOrders[$length])) {
            $order = range(0, (1 << $length) - 1);
            usort($order, static fn (int $a, int $b): int => (self::bitCount($a) <=> self::bitCount($b)) ?: $a <=> $b);
            $w->subsetOrders[$length] = $order;
        }

        return $w->subsetOrders[$length];
    }

    private static function bitCount(int $value): int
    {
        $count = 0;
        for ($rest = $value; $rest !== 0; $rest &= $rest - 1) {
            $count++;
        }

        return $count;
    }

    /**
     * C2-W-088: backtick trials that the test kept stopped a code span of the parse, which reports the backtick kind.
     */
    private static function keepCodeTrial(Check $check): void
    {
        if ($check->trials === []) {
            return;
        }
        foreach ($check->trials as $trial) {
            if (!Check::has($check->codeTrials, $trial) || !in_array($trial, $check->escapes, true)) {
                return;
            }
        }
        $check->trials = [];
    }

    /**
     * C2-W-088 (CC-1568): every opener of each reported kind; a backslash of a C2-W-125 closer repair gives no kind.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function escapeReportedKinds(WriterState $w, Check $check, array $group): void
    {
        // The comparison can reach a missing tree node before it reaches a construct in that node's text: where the
        // parse opened a construct on the trial's text brace, it is a reported opener, not a C2-W-125 trial.
        $located = $check->source === null || $check->trials === [] ? null : Kinds::locateTexts($check, $group, $check->source);
        if ($located !== null) {
            $opened = self::parsedStarts($check->w->parsed);
            $check->trials = array_values(array_filter(
                $check->trials,
                static fn (Escape $trial): bool => !self::trialOpensBracedConstruct($check, $trial, $located, $opened),
            ));
        }
        // The switch changes the pass only where the asked escapes it keeps from giving a kind would add one.
        if (Kinds::escapeKindsBeside($check, $group, $check->closers + $check->readOn, $w->closerKinds, $located)) {
            PassMemo::noteRead($w, PassMemo::READ_CLOSER_KINDS);
        }
        Kinds::escapePartnerClosers($check, $group);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param \MarkupCarve\Carve\Writer\Check\Escape $trial
     * @param array<int, array{int, list<int>}> $located
     * @param array<string, array<int, true>> $opened
     */
    private static function trialOpensBracedConstruct(Check $check, Escape $trial, array $located, array $opened): bool
    {
        $value = $trial->node->value ?? '';
        $type = WriterTables::BRACED_NODES[$value[$trial->at + 1] ?? ''] ?? null;
        $source = $check->source;
        if (($value[$trial->at] ?? '') !== '{' || $type === null || $source === null || $check->w->parsed === null) {
            return false;
        }
        $place = $located[spl_object_id($trial->node)] ?? null;
        if ($place === null) {
            return false;
        }
        [$start, $escapes] = $place;
        $before = 0;
        while (isset($escapes[$before]) && $escapes[$before] < $trial->at) {
            $before++;
        }
        $sourceAt = $start + $trial->at + $before;

        return ($source[$sourceAt] ?? '') === '{' && isset($opened[$type][$sourceAt]);
    }

    /**
     * The start offsets of the nodes of the parse, by type.
     *
     * @return array<string, array<int, true>>
     */
    private static function parsedStarts(?Node $parsed): array
    {
        $starts = [];
        $pending = $parsed?->children() ?? [];
        while (($node = array_pop($pending)) !== null) {
            if ($node->start !== null) {
                $starts[$node->type][$node->start] = true;
            }
            array_push($pending, ...$node->children());
        }

        return $starts;
    }

    /**
     * Takes over what a comparison asked for. False where it asked for no change.
     */
    public static function applyChanges(WriterState $w, Check $check): bool
    {
        // C2-W-091: where a node first takes its other form, the pass starts again in that spelling.
        foreach ($check->forms as $node) {
            if (!isset($w->forms[spl_object_id($node)])) {
                $w->escapes = [];
                $w->escaped = [];
                $w->attempts = [];
                foreach ($check->forms as $form) {
                    self::setForm($w, $form);
                }

                return true;
            }
        }
        foreach ($check->retracted as $escape) {
            self::removeEscape($w, $escape);
        }
        self::addEscapes($w, $check->escapes);
        foreach ($check->forms as $node) {
            self::setForm($w, $node);
        }
        if ($check->changes() > 0) {
            return true;
        }
        foreach ($check->losses as [$node]) {
            self::refuseLeafLines($w, $node, 0);
        }
        foreach ($check->losses as [$node, $field]) {
            $w->lose($node, $field);
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $added
     */
    public static function addEscapes(WriterState $w, array $added): void
    {
        foreach ($added as $escape) {
            $id = spl_object_id($escape->node);
            $w->escapes[$id][] = $escape->at;
            $w->escaped[$id] = $escape->node;
        }
        foreach ($added as $escape) {
            $id = spl_object_id($escape->node);
            sort($w->escapes[$id]);
        }
    }

    private static function removeEscape(WriterState $w, Escape $escape): void
    {
        $id = spl_object_id($escape->node);
        $place = array_search($escape->at, $w->escapes[$id] ?? [], true);
        if ($place !== false) {
            array_splice($w->escapes[$id], $place, 1);
        }
    }

    /**
     * A form a comparison asked for: the node keeps it whatever stands before it.
     */
    private static function setForm(WriterState $w, Node $node): void
    {
        $id = spl_object_id($node);
        unset($w->glued[$id]);
        $w->forms[$id] = ($w->forms[$id] ?? 0) + 1;
        $w->shared->held[] = $node;
    }

    /**
     * C2-W-016: a lost inline node holds a leaf whose later line would open a block; that leaf is refused.
     */
    private static function refuseLeafLines(WriterState $w, Node $node, int $depth): void
    {
        if ($depth > self::MAX_LEAF_DEPTH || $node->kind === NodeType::Paragraph || $node->kind === NodeType::ListItem) {
            return;
        }
        if (in_array($node->type, self::LINE_LEAVES, true)) {
            if (self::hasOpenerLine($node->value ?? '')) {
                $w->lose($node, 'value');
            }

            return;
        }
        foreach ($node->children() as $child) {
            self::refuseLeafLines($w, $child, $depth + 1);
        }
    }

    /**
     * Whether a line of `value` after the first starts as a block opener can: with a mark, or a number before `.` or `)`.
     */
    private static function hasOpenerLine(string $value): bool
    {
        $length = strlen($value);
        for ($at = strpos($value, "\n"); $at !== false; $at = strpos($value, "\n", $at + 1)) {
            $start = $at + 1 + strspn($value, " \t", $at + 1);
            if ($start >= $length || $value[$start] === "\n") {
                continue;
            }
            if (!ctype_alnum($value[$start])) {
                return true;
            }
            $end = $start + strspn($value, '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz', $start);
            if (($value[$end] ?? '') === '.' || ($value[$end] ?? '') === ')') {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-002: whether the written group reads back as its blocks.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function readsBack(WriterState $w, array $group, bool $first): bool
    {
        return self::groupEqual($w, $group, Compare::parseChunk($w, self::source($w, $first))->children());
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     */
    private static function groupEqual(WriterState $w, array $group, array $parsed): bool
    {
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $at => $node) {
            if (!Compare::writerEqual($w, $group[$at], $node)) {
                return false;
            }
        }

        return true;
    }
}
