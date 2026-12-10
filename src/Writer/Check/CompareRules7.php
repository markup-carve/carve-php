<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait CompareRules7
{
    /**
     * Escapes the opener of each line of the paragraph `e`, written at `place`, at which the parse has a block.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param int $place
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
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
        $nested = static function (?Node $node) use ($c, &$line, $firstLine, $place, $starts): void {
            $c->compare()->escapeNestedOpener($node, $line, $firstLine, $place, $starts);
        };
        $nested($top[0] ?? null);
        $this->visitOpenerLines($top, $line, $firstLine, $starts, $e, $nested);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $node
     * @param int $line
     * @param int $firstLine
     * @param int $place
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $firstLine
     * @param int $line
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node|null): void $nested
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
            }
            if (!$node->isBreak()) {
                continue;
            }
            $line++;
            $opens = self::opensOn($starts, $line, $firstLine) && self::hasOpenerShape($nodes, $at + 1);
            if ($opens && !$this->isPending($nodes[$at + 1] ?? null)) {
                $this->escapeLineStart($nodes, $at + 1, $e);
            }
            $nested($nodes[$at + 1] ?? null);
        }
    }

    /**
     * Whether the parse starts a block on `line` of a paragraph whose first line is `first`.
     *
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     * @param int $first
     * @param int $line
     */
    private static function opensOn(array $starts, int $line, int $first): bool
    {
        if (isset($starts['columns'][$line])) {
            return true;
        }
        $container = $starts['containers'][$line] ?? null;

        return $container !== null && $container > $first;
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
        $starts = ['paragraphs' => [], 'columns' => [], 'containers' => []];
        self::readStarts($parsed, $offset, $starts);
        foreach ($this->c->w->starts as [$node, $place]) {
            if ($node->field('attrs') === null && $node->field('lang') === null) {
                $this->escapeOpenerLines($node, $place, $starts);
            }
        }
    }

    /**
     * Compares the blocks `es` with their parse `as` in order. Returns false where the blocks behind cannot be compared.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param bool $absorbed
     */
    private function compareInOrder(array $es, array $as, bool $absorbed): bool
    {
        $read = 0;
        $esCount = count($es);
        $asCount = count($as);
        for ($at = 0; $at < $esCount && $read < $asCount; $at++) {
            // A lost block that reads as the last block of the one above is reported once.
            $takes = $at === count($es) - 1
                ? $absorbed
                : count($es) - $at > count($as) - $read && $this->c->w->isLost($es[$at + 1]);
            if (!$this->compareBlock($es[$at], $as[$read++], $takes)) {
                return false;
            }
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
        $before = $this->c->changes();
        if (!$this->compareInOrder($es, $as, $absorbed)) {
            return;
        }
        if (count($es) === count($as) || $this->c->changes() > $before) {
            return;
        }
        // What a lost block was written as has its own count of blocks.
        foreach ($es as $e) {
            if ($this->c->w->isLost($e) || $this->holdsLostBreak($e)) {
                return;
            }
        }
        if ($absorbed && count($es) < count($as)) {
            return;
        }
        // A line of a line block that reads as its closer ends the block (C2-B-123).
        $missing = $es[count($as)] ?? null;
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
            $piped = $piped || ($node->value !== null && str_contains($node->value, "\n") && str_contains($node->value, '|'));
        }
        if (!$table || !$piped) {
            return false;
        }
        $pending = $paragraph->children();
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text) {
                $at = strrpos($node->value ?? '', '|');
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
        bool $rescueRound = false,
    ): Check {
        $check = new Check($w);
        $check->stageB = $stageB;
        $check->rescueRound = $rescueRound;
        $check->source = $source;
        if ($stageB && $parsed === null) {
            // The parse of the last comparison goes before the next one is read, so two long parses never stand together.
            $w->parsed = null;
        }
        $parsed ??= self::parseChunk($w, $source);
        $w->parsed = $parsed;
        if ($stageB && $w->roundState()->groupEqual($group, $parsed->children())) {
            $check->readsBack = true;

            return $check;
        }
        if ($check->compare()->escapeTableCloser($w, $group, $parsed)) {
            return $check;
        }
        $check->compare()->compareBlocks($group, $parsed->children(), $document);
        $check->compare()->escapeOpeners($parsed, $first ? 1 : 2);
        StageBLines::placeOpenedLineEscapes($check);
        if ($stageB) {
            // The procedure keeps the result of each comparison but not its parse, which the writer's state holds.
            $check->parsed = [];
            $check->around = [];
        }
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
}
