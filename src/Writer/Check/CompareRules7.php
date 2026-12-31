<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * @phpstan-import-type OpenerStarts from \MarkupCarve\Carve\Writer\Check\Compare
 *
 * @internal
 */
trait CompareRules7
{
    /**
     * Escapes the opener of each line of the paragraph `e`, written at `place`, at which the parse has a block.
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param int $place
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     */
    private function escapeOpenerLines(Node $e, int $place, array $starts): void
    {
        $c = $this->c;
        $top = $e->children();
        if (!isset($starts['paragraphs'][$place]) && self::hasOpenerShape($top, 0) && !$this->isPending($top[0] ?? null)) {
            $this->escapeLineStart($top, 0, $e);
        }
        $line = intdiv($place, WriterState::PLACE_COLUMNS);
        $firstLine = $line;
        $nested = static function (?Node $node, int $line) use ($c, $firstLine, $place, $starts): void {
            $c->compare()->escapeNestedOpener($node, $line, $firstLine, $place, $starts);
        };
        $nested($top[0] ?? null, $line);
        $this->visitOpenerLines($top, $line, $firstLine, $starts, $e, $nested);
    }

    /**
     * @phpstan-param OpenerStarts $starts
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $node
     * @param int $line
     * @param int $firstLine
     * @param int $place
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     */
    private function escapeNestedOpener(
        ?Node $node,
        int $line,
        int $firstLine,
        int $place,
        array $starts,
    ): void {
        if ($node?->kind !== NodeType::Text) {
            return;
        }
        $value = $node->value ?? '';
        $written = $this->c->w->lines[$line] ?? '';
        // The text stands behind the prefix of its line, which can hold the same characters, as the markers of `- - -`.
        $offset = $line === $firstLine ? $place % WriterState::PLACE_COLUMNS : 0;
        $from = $value === '' || $offset > strlen($written) ? false : strpos($written, $value, $offset);
        $start = $from !== false ? $from : ($value === '' ? false : strpos($written, $value));
        if ($start === false) {
            return;
        }
        foreach (array_keys($starts['columns'][$line] ?? []) as $column) {
            $at = $column - $start < 0 ? -1 : self::nestedOpener($value, $column - $start);
            if ($at >= 0 && $at < strlen($value) && $this->escapeAt($node, $at)) {
                $this->c->ownEscapes[spl_object_id($node)][$at] = true;
            }
        }
    }

    /**
     * The walk of `escapeOpenerLines` over the inlines `nodes`: each line break moves to the next line.
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $firstLine
     * @param int $line
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node|null, int): void $nested
     */
    private function visitOpenerLines(
        array $nodes,
        int &$line,
        int $firstLine,
        array $starts,
        Node $e,
        Closure $nested,
    ): void {
        foreach ($nodes as $at => $node) {
            if ($node->hasChildren()) {
                $this->visitOpenerLines($node->children(), $line, $firstLine, $starts, $e, $nested);

                continue;
            }
            $line += $this->writtenLineFeeds($node, $nodes[$at - 1] ?? null);
            if (!$node->isBreak()) {
                continue;
            }
            $opens = (
                $this->opensOn($starts, $line, $firstLine) || self::laterDivFence($starts, $line, $nodes[$at + 1] ?? null)
                || $this->interruptsAsLine($starts, $line, $nodes, $at + 1)
            ) && self::hasOpenerShape($nodes, $at + 1);
            if ($opens && !$this->isPending($nodes[$at + 1] ?? null)) {
                $this->escapeLineStart($nodes, $at + 1, $e);
            }
            $nested($nodes[$at + 1] ?? null, $line);
        }
    }

    /**
     * The line feeds in the written form of a node without children, as a code span over several lines has.
     */
    private function writtenLineFeeds(Node $node, ?Node $before): int
    {
        if ($node->isBreak()) {
            return 1;
        }
        if ($node->kind === NodeType::Text && !str_contains($node->value ?? '', "\n")) {
            return 0;
        }
        $w = $this->c->w;
        $feeds = substr_count($w->spell->inline($w, $node, $this->c->flags), "\n");
        // The cell writer drops the line feed a text starts with behind a break.
        $dropped = ($this->c->flags & Spell::IN_CELL) !== 0 && $node->kind === NodeType::Text
            && str_starts_with($node->value ?? '', "\n") && $before?->isBreak() === true;

        return $dropped ? max(0, $feeds - 1) : $feeds;
    }

    /**
     * Whether the parse starts a block on `line` of a paragraph whose first line is `first`. A paragraph there opens
     * nothing where its container holds the first line too, unless it stands below the first div, whose later colon
     * fences take their escape in this round. A line led by a bracket there is no potential opener (C2-W-088).
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     * @param int $first
     * @param int $line
     */
    private function opensOn(array $starts, int $line, int $first): bool
    {
        if (isset($starts['columns'][$line])) {
            return true;
        }
        $start = $starts['containers'][$line] ?? null;
        if ($start === null) {
            return false;
        }
        $belowDiv = $starts['firstDiv'] > $first && $line > $starts['firstDiv'];
        if ($start[0] <= $first && !$belowDiv) {
            return false;
        }

        return (($this->c->w->lines[$line] ?? '')[$start[1]] ?? '') !== Atom::OPEN;
    }

    /**
     * C2-W-092: a line of a line block has no opener of its own; it is one only where it would interrupt the paragraph
     * the tree holds.
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     * @param int $line
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private function interruptsAsLine(array $starts, int $line, array $nodes, int $from): bool
    {
        return isset($starts['lineBlockLines'][$line]) && self::hasOpenerShape($nodes, $from)
            && $this->interruptsParagraph($nodes, $from);
    }

    /**
     * A colon fence line at or below the first div of the parse is escaped in the same round as the div's opener
     * (carve#7936).
     *
     * @phpstan-param OpenerStarts $starts
     *
     * @param array<string, array<int, array<int, int|true>|true>|int> $starts
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $node
     * @param int $line
     */
    private static function laterDivFence(array $starts, int $line, ?Node $node): bool
    {
        return $line >= $starts['firstDiv'] && $node?->kind === NodeType::Text && str_starts_with($node->value ?? '', Shape::DIV_FENCE);
    }

    /**
     * After a block read back as another block, the blocks behind it are not compared one by one. This finds the
     * other lines of the group that opened a block, by the lines at which the parse `parsed` has one (C2-W-092).
     */
    public function escapeOpeners(Node $parsed, int $offset): void
    {
        if (!$this->c->misaligned) {
            return;
        }
        $starts = ['paragraphs' => [], 'columns' => [], 'containers' => [], 'firstDiv' => PHP_INT_MAX, 'lineBlockLines' => []];
        // A noninitial group has a one-byte blank line before it in the readback.
        $at = $offset - 1;
        $starts['lineOffsets'] = [];
        foreach ($this->c->w->lines as $index => $line) {
            $starts['lineOffsets'][$index] = $at;
            $at += strlen($line) + 1;
        }
        self::readStarts($parsed, $offset, $starts);
        foreach ($this->c->w->starts as [$node, $place]) {
            $this->escapeOpenerLines($node, $place, $starts);
        }
    }

    /**
     * Where no line above a displaced paragraph took an escape, the paragraph takes it, so that the round changes something.
     */
    private function escapeDisplaced(): void
    {
        if ($this->c->changes() > 0) {
            return;
        }
        foreach ($this->c->displaced as $paragraph) {
            $this->escapeLineStart($paragraph->children(), 0, $paragraph);
        }
    }

    /**
     * Compares the blocks `es` with their parse `as` in order. Returns false where the blocks behind cannot be compared.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param bool $absorbed
     * @param int $skipped
     */
    private function compareInOrder(array $es, array $as, bool $absorbed, int &$skipped): bool
    {
        $read = 0;
        $esCount = count($es);
        $asCount = count($as);
        for ($at = 0; $at < $esCount && $read < $asCount; $at++) {
            // C2-W-016. A CR-only paragraph reads as a blank line. The next sibling owns the next read block.
            if ($esCount - $at > $asCount - $read && $this->blankAfterLineEnding($es[$at])) {
                $this->missingBlock($es[$at]);
                $skipped++;

                continue;
            }
            // A lost block that reads as the last block of the one above is reported once.
            $takes = $at === count($es) - 1
                ? $absorbed
                : count($es) - $at > count($as) - $read && $this->c->w->isLost($es[$at + 1]);
            if (!$this->compareBlock($es[$at], $as[$read++], $takes)) {
                if ($as[$read - 1]->kind !== NodeType::Paragraph) {
                    $this->repairOpenedLine($es[$at]->children(), $es[$at], $as[$read - 1]);
                }

                // C2-W-117. A block can change kind without moving the following blocks.
                // Verify the rows of later tables even if the changed opener stops this block pass.
                $this->compareAlignedTables($es, $as, $at + 1, $read);

                return $this->resumeLeafLine($es[$at], $as, $read - 1);
            }
            $this->resumeEndedLeaf($es[$at], $as, $read - 1);
            // Such lost blocks take no block of the parse, so the blocks behind them meet their own parse (C2-B-137).
            $esCount = count($es);
            $asCount = count($as);
            while ($takes && $esCount - $at - 1 > $asCount - $read && $this->c->w->isLost($es[$at + 1])) {
                $at++;
            }
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param int $at
     * @param int $read
     */
    private function compareAlignedTables(array $expected, array $parsed, int $at, int $read): void
    {
        $end = count($expected);
        $available = count($parsed);
        for (; $at < $end && $read < $available; $at++) {
            if ($end - $at > $available - $read && $this->blankAfterLineEnding($expected[$at])) {
                continue;
            }
            $other = $parsed[$read++];
            $block = $expected[$at];
            if ($block->kind !== $other->kind) {
                continue;
            }
            if ($block->kind === NodeType::Table) {
                $this->compareBlock($block, $other);
            } elseif ($block->hasChildren() && $other->hasChildren()) {
                $this->compareAlignedTables($block->children(), $other->children(), 0, 0);
            }
        }
    }

    private function blankAfterLineEnding(Node $block): bool
    {
        if ($block->kind !== NodeType::Paragraph || count($block->children()) !== 1) {
            return false;
        }
        $text = $block->children()[0];

        return $text->kind === NodeType::Text && $text->value === "\r"
            && $text->field('attrs') === null && $text->field('lang') === null
            && $block->field('attrs') === null && $block->field('lang') === null;
    }

    /**
     * Whether the inlines of `e` hold a lost soft break: its blank line split the block, which is reported there.
     */
    public function holdsLostBreak(Node $e): bool
    {
        if (!self::isInlineParent($e)) {
            return false;
        }
        foreach ($e->children() as $node) {
            if (($node->kind === NodeType::SoftBreak && $this->c->w->isLost($node)) || $this->holdsLostBreak($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares the blocks `es` of `owner`, as they were written, with their parse `as`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param bool $absorbed
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    public function compareBlocks(array $es, array $as, Node $owner, bool $absorbed = false): void
    {
        $readForms = new ReadForms();
        foreach ($readForms->unread($this->c->w, $es) as $block) {
            $this->c->losses[] = [$block, null];
        }
        $es = $readForms->read($this->c->w, $es);
        $forms = count($this->c->forms);
        $losses = count($this->c->losses);
        $this->compareRead($es, $as, $owner, $absorbed);
        if (count($this->c->losses) === $losses) {
            return;
        }
        foreach ($es as $e) {
            if (self::isInlineParent($e) && $e->holdsBlankLine()) {
                $this->c->settlesByText = true;
                (new PlacedComparison($this->c))->compare($es, $as, $forms);

                return;
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param bool $absorbed
     */
    private function compareRead(array $es, array $as, Node $owner, bool $absorbed): void
    {
        $before = $this->c->changes();
        $skipped = 0;
        if (!$this->compareInOrder($es, $as, $absorbed, $skipped)) {
            return;
        }
        $matched = count($as) + $skipped;
        if (count($es) === $matched || $this->c->changes() > $before) {
            return;
        }
        // What a lost block was written as has its own count of blocks.
        foreach ($es as $e) {
            if ($this->c->w->isLost($e) || $this->holdsLostBreak($e)) {
                return;
            }
        }
        if ($absorbed && count($es) < $matched) {
            return;
        }
        // A line of a line block that reads as its closer ends the block (C2-B-123).
        $missing = $es[$matched] ?? null;
        // The blocks below differ in number, so a line of one of them may have opened a block (C2-W-092).
        $this->c->misaligned = true;
        if ($owner->kind === NodeType::LineBlock && $missing !== null) {
            $this->escapeLineStart($missing->children(), 0, $missing);
        } elseif ($missing !== null) {
            $this->missingBlock($missing);
        } else {
            $this->c->losses[] = [$owner, null];
        }
    }

    /**
     * A table can start on a later line of a paragraph, so block-by-block comparison cannot always reach the text pipe
     * that closes its row: the last bare `|` of the paragraph takes the backslash (carve-js write.ts).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Node $parsed
     */
    private function escapeTableCloser(WriterState $w, array $group, Node $parsed): bool
    {
        $paragraph = count($group) === 1 && $group[0]->kind === NodeType::Paragraph ? $group[0] : null;
        if ($paragraph === null) {
            return false;
        }
        $table = false;
        foreach ($parsed->children() as $node) {
            $table = $table || $node->kind === NodeType::Table;
        }
        $piped = false;
        foreach ($paragraph->children() as $node) {
            $piped = $piped || ($node->value !== null && str_contains($node->value, "\n") && str_contains($node->value, Shape::PIPE));
        }
        if (!$table || !$piped) {
            return false;
        }
        $pending = $paragraph->children();
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text) {
                $at = strrpos($node->value ?? '', Shape::PIPE);
                if ($at !== false && !in_array($at, $w->escapesOf($node), true)) {
                    $this->c->escapes[] = new Escape($node, $at);

                    return true;
                }
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * One round's comparison of the written group `group` of `document` with the parse of its source (carve-js write.ts).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param bool $stageB
     * @param string $source
     *
     * @throws \LogicException
     */
    public static function compareGroup(
        WriterState $w,
        Node $document,
        array $group,
        string $source,
        bool $first,
        bool $stageB = false,
        ?Node $parsed = null,
    ): Check {
        $check = new Check($w);
        $check->stageB = $stageB;
        $check->source = $source;
        if ($parsed === null) {
            // The previous parse is not needed past this point, and a long group holds two full trees otherwise.
            $w->parsed = null;
            $parsed = self::parseChunk($w, $source);
        }
        $w->parsed = $parsed;
        if ($stageB && $w->roundState()->groupEqual($group, $parsed->children())) {
            $check->readsBack = true;

            return $check;
        }
        if ($check->compare()->escapeTableCloser($w, $group, $parsed)) {
            return $check;
        }
        $check->firstLine = $first ? 1 : 2;
        $check->compare()->compareBlocks($group, $parsed->children(), $document);
        $check->compare()->escapeOpeners($parsed, $check->firstLine);
        $check->compare()->escapeDisplaced();
        (new StageBLines())->placeOpenedLineEscapes($check);
        (new ReadForms())->dropStandIns($check);
        if (
            getenv('CARVE_COUNTER_CHECK') === '1' && $first && count($group) === 1
            && $group[0]->kind === NodeType::Paragraph && count($parsed->children()) === 1
            && $parsed->children()[0]->kind === NodeType::Paragraph && $w->linkKeys === []
            && ($w->options['extensions'] ?? []) === []
        ) {
            $eventPairs = Counter::pairs($w->lines);
            $treePairs = Counter::treePairs($parsed->children()[0]);
            if ($eventPairs !== null && $treePairs !== null && $eventPairs !== $treePairs) {
                throw new LogicException('C2-W-088 counter/tree repair pair mismatch');
            }
        }

        return $check;
    }

    /**
     * Whether the spelling of the link `e` holds a line ending for sure, because its own text holds a line break. Writing
     * each link of a nest to find that out takes time that grows with the depth.
     */
    private function spellsLineBreak(Node $e): bool
    {
        if ($e->kind !== NodeType::Link || ($this->c->flags & Spell::IN_CELL) !== 0 || isset($this->c->w->raws[spl_object_id($e)])) {
            return false;
        }
        foreach ($e->children() as $child) {
            if ($child->kind === NodeType::SoftBreak) {
                return true;
            }
        }

        return false;
    }
}
