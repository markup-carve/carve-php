<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Generated\WriterTables;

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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function extendClosers(WriterState $w, array $group): void
    {
        if ($this->c->earlyClosers === []) {
            return;
        }
        $asked = [];
        $shapes = [];
        foreach ($this->c->earlyClosers as [$owner, $escape]) {
            $path = self::pathTo($owner, $escape->node);
            if ($path === null) {
                continue;
            }
            $asked[$w->roundState()->contentKey($owner)] = [$owner, $path, $escape->at];
            $shapes[self::shapeOf($owner)] = true;
        }
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
            $braced = $w->roundState()->writtenBraced($node) && isset($shapes[self::shapeOf($node)]);
            $found = $braced ? ($asked[$w->roundState()->contentKey($node)] ?? null) : null;
            $text = $found === null || $found[0] === $node ? null : self::follow($node, $found[1]);
            if ($text !== null && $this->c->compare()->escapeAt($text, $found[2])) {
                Check::add($this->c->closers, $this->c->last());
            }
        }
    }

    private static function shapeOf(Node $node): string
    {
        return ($node->type) . ' ' . count($node->children());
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
    public function dropLineDuplicates(): void
    {
        if ($this->c->lineEscapes === []) {
            return;
        }
        $trials = [];
        foreach ($this->c->trials as $trial) {
            $trials[spl_object_id($trial)] = true;
        }
        for ($place = count($this->c->escapes) - 1; $place >= 0; $place--) {
            $escape = $this->c->escapes[$place];
            $line = $this->c->lineEscapes[spl_object_id($escape->node)] ?? null;
            $opener = $line !== null && in_array($escape->at, Compare::openerOffsets($escape->node->value ?? ''), true);
            if (!$opener || isset($line[$escape->at])) {
                continue;
            }
            if (isset($trials[spl_object_id($escape)]) || isset($this->c->ownEscapes[spl_object_id($escape->node)][$escape->at])) {
                array_splice($this->c->escapes, $place, 1);
            }
        }
    }

    /**
     * Text nodes in source order, so a trial sees the escapes already placed to its left.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param array<int, int> $order
     */
    public static function textOrder(array $nodes, array &$order): void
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
    private function retestLog(WriterState $w): ?array
    {
        $log = $w->trialLog;
        if ($this->c->changes() > 0 || $this->c->losses === []) {
            return null;
        }
        if ($log === null || $w->trialsRetested || count($log) > self::MAX_RETESTED_TRIALS) {
            $w->passMemoState()->noteLogClosed();

            return null;
        }
        $w->passMemoState()->noteRead(PassMemo::READ_TRIAL_LOG);

        return $log === [] ? null : $log;
    }

    /**
     * C2-W-125: where the pass loses a node, the trials of its log are tested again together with the other escapes
     * the pass asked for, fewest first, and the first set that gives the tree is taken.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function retestTrials(WriterState $w, array $group, bool $first): void
    {
        $log = $this->retestLog($w);
        if ($log === null) {
            return;
        }
        $w->trialsRetested = true;
        $saved = $w->roundState()->save();
        $base = $w->escapes;
        $log = array_values(array_filter(
            $log,
            static fn (Escape $entry): bool => !in_array($entry->at, $base[spl_object_id($entry->node)] ?? [], true),
        ));
        if ($log === []) {
            return;
        }
        $found = -1;
        foreach ($w->roundState()->subsetOrder(count($log)) as $subset) {
            if ($w->exhausted()) {
                break;
            }
            $escapes = $base;
            foreach ($log as $bit => $entry) {
                if (($subset & (1 << $bit)) !== 0) {
                    self::insert($escapes, $entry);
                }
            }
            $parsed = $w->groupTree($group, $first, $escapes);
            if ($w->exhausted()) {
                break;
            }
            if ($w->roundState()->groupEqual($group, $parsed->children())) {
                $found = $subset;

                break;
            }
        }
        $w->roundState()->restore($saved);
        if ($found < 0) {
            return;
        }
        foreach ($log as $bit => $escape) {
            if (($found & (1 << $bit)) !== 0) {
                $this->c->escapes[] = $escape;
            }
        }
    }

    public static function bitCount(int $value): int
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
    public function keepCodeTrial(): void
    {
        if ($this->c->trials === []) {
            return;
        }
        foreach ($this->c->trials as $trial) {
            if (!Check::has($this->c->codeTrials, $trial) || !in_array($trial, $this->c->escapes, true)) {
                return;
            }
        }
        $this->c->trials = [];
    }

    /**
     * C2-W-088 (CC-1568): every opener of each reported kind; a backslash of a C2-W-125 closer repair gives no kind.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function escapeReportedKinds(WriterState $w, array $group): void
    {
        $check = $this->c;
        // The comparison can reach a missing tree node before it reaches a construct in that node's text: where the
        // parse opened a construct on the trial's text brace, it is a reported opener, not a C2-W-125 trial.
        $located = $check->source === null || $check->trials === [] ? null : $this->c->kinds()->locateTexts($group, $check->source);
        if ($located !== null) {
            $opened = self::parsedStarts($check->w->parsed);
            $check->trials = array_values(array_filter(
                $check->trials,
                static fn (Escape $trial): bool => !$check->round()->trialOpensBracedConstruct($trial, $located, $opened),
            ));
        }
        // The switch changes the pass only where the asked escapes it keeps from giving a kind would add one.
        if ($this->c->kinds()->escapeKindsBeside($group, $check->closers + $check->readOn, $w->closerKinds, $located)) {
            $w->passMemoState()->noteRead(PassMemo::READ_CLOSER_KINDS);
        }
        $this->c->kinds()->escapePartnerClosers($group);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Escape $trial
     * @param array<int, array{int, list<int>}> $located
     * @param array<string, array<int, true>> $opened
     */
    private function trialOpensBracedConstruct(Escape $trial, array $located, array $opened): bool
    {
        $value = $trial->node->value ?? '';
        $type = WriterTables::BRACED_NODES[$value[$trial->at + 1] ?? ''] ?? null;
        $source = $this->c->source;
        if (($value[$trial->at] ?? '') !== Marks::LBRACE || $type === null || $source === null || $this->c->w->parsed === null) {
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

        return ($source[$sourceAt] ?? '') === Marks::LBRACE && isset($opened[$type][$sourceAt]);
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
    public function applyChanges(WriterState $w): bool
    {
        // C2-W-091: where a node first takes its other form, the pass starts again in that spelling.
        foreach ($this->c->forms as $node) {
            if (!isset($w->forms[spl_object_id($node)])) {
                $w->escapes = [];
                $w->escaped = [];
                $w->attempts = [];
                foreach ($this->c->forms as $form) {
                    $w->roundState()->setForm($form);
                }

                return true;
            }
        }
        foreach ($this->c->retracted as $escape) {
            $w->roundState()->removeEscape($escape);
        }
        $w->roundState()->addEscapes($this->c->escapes);
        foreach ($this->c->forms as $node) {
            $w->roundState()->setForm($node);
        }
        if ($this->c->changes() > 0) {
            return true;
        }
        foreach ($this->c->losses as [$node]) {
            $w->roundState()->refuseLeafLines($node, 0);
        }
        foreach ($this->c->losses as [$node, $field]) {
            $w->lose($node, $field);
        }

        return false;
    }

    /**
     * Whether a line of `value` after the first starts as a block opener can: with a mark, or a number before `.` or `)`.
     */
    public static function hasOpenerLine(string $value): bool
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
            $end = $start + strspn($value, Position::ORDERED_PREFIX, $start);
            if (isset(Shape::ORDERED[$value[$end] ?? ''])) {
                return true;
            }
        }

        return false;
    }
}
