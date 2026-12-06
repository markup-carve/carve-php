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
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param int $place
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     */
    private static function escapeOpenerLines(Check $c, Node $e, int $place, array $starts): void
    {
        $top = $e->children();
        if (!isset($starts['paragraphs'][$place]) && self::hasOpenerShape($top, 0) && !self::isPending($c, $top[0] ?? null)) {
            self::escapeLineStart($c, $top, 0, $e);
        }
        $line = intdiv($place, WriterState::PLACE_COLUMNS);
        $firstLine = $line;
        $nested = static function (?Node $node) use ($c, &$line, $firstLine, $place, $starts): void {
            self::escapeNestedOpener($c, $node, $line, $firstLine, $place, $starts);
        };
        $nested($top[0] ?? null);
        self::visitOpenerLines($c, $top, $line, $firstLine, $starts, $e, $nested);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $node
     * @param int $line
     * @param int $firstLine
     * @param int $place
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     */
    private static function escapeNestedOpener(
        Check $c,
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
        $written = $c->w->lines[$line] ?? '';
        // The text stands behind the prefix of its line, which can hold the same characters, as the markers of `- - -`.
        $offset = $line === $firstLine ? $place % WriterState::PLACE_COLUMNS : 0;
        $from = $value === '' || $offset > strlen($written) ? false : strpos($written, $value, $offset);
        $start = $from !== false ? $from : ($value === '' ? false : strpos($written, $value));
        if ($start === false) {
            return;
        }
        foreach (array_keys($starts['columns'][$line] ?? []) as $column) {
            $at = $column - $start < 0 ? -1 : self::nestedOpener($value, $column - $start);
            if ($at >= 0 && $at < strlen($value) && self::escapeAt($c, $node, $at)) {
                $c->ownEscapes[spl_object_id($node)][$at] = true;
            }
        }
    }

    /**
     * The walk of `escapeOpenerLines` over the inlines `nodes`: each line break moves to the next line.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $firstLine
     * @param int $line
     * @param array{paragraphs: array<int, true>, columns: array<int, array<int, true>>, containers: array<int, int>} $starts
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node|null): void $nested
     */
    private static function visitOpenerLines(
        Check $c,
        array $nodes,
        int &$line,
        int $firstLine,
        array $starts,
        Node $e,
        Closure $nested,
    ): void {
        foreach ($nodes as $at => $node) {
            if ($node->hasChildren()) {
                self::visitOpenerLines($c, $node->children(), $line, $firstLine, $starts, $e, $nested);
            }
            if (!$node->isBreak()) {
                continue;
            }
            $line++;
            $opens = self::opensOn($starts, $line, $firstLine) && self::hasOpenerShape($nodes, $at + 1);
            if ($opens && !self::isPending($c, $nodes[$at + 1] ?? null)) {
                self::escapeLineStart($c, $nodes, $at + 1, $e);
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
    public static function escapeOpeners(Check $c, Node $parsed, int $offset): void
    {
        if (!$c->misaligned) {
            return;
        }
        $starts = ['paragraphs' => [], 'columns' => [], 'containers' => []];
        self::readStarts($parsed, $offset, $starts);
        foreach ($c->w->starts as [$node, $place]) {
            if ($node->field('attrs') === null && $node->field('lang') === null) {
                self::escapeOpenerLines($c, $node, $place, $starts);
            }
        }
    }

    /**
     * Compares the blocks `es` with their parse `as` in order. Returns false where the blocks behind cannot be compared.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param bool $absorbed
     */
    private static function compareInOrder(Check $c, array $es, array $as, bool $absorbed): bool
    {
        $read = 0;
        $esCount = count($es);
        $asCount = count($as);
        for ($at = 0; $at < $esCount && $read < $asCount; $at++) {
            // A lost block that reads as the last block of the one above is reported once.
            $takes = $at === count($es) - 1
                ? $absorbed
                : count($es) - $at > count($as) - $read && $c->w->isLost($es[$at + 1]);
            if (!self::compareBlock($c, $es[$at], $as[$read++], $takes)) {
                return false;
            }
            // Such lost blocks take no block of the parse, so the blocks behind them meet their own parse (C2-B-137).
            $esCount = count($es);
            $asCount = count($as);
            while ($takes && $esCount - $at - 1 > $asCount - $read && $c->w->isLost($es[$at + 1])) {
                $at++;
            }
        }

        return true;
    }

    /**
     * Whether the inlines of `e` hold a lost soft break: its blank line split the block, which is reported there.
     */
    public static function holdsLostBreak(Check $c, Node $e): bool
    {
        if (!self::isInlineParent($e)) {
            return false;
        }
        foreach ($e->children() as $node) {
            if (($node->kind === NodeType::SoftBreak && $c->w->isLost($node)) || self::holdsLostBreak($c, $node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares the blocks `es` of `owner`, as they were written, with their parse `as`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param bool $absorbed
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    public static function compareBlocks(Check $c, array $es, array $as, Node $owner, bool $absorbed = false): void
    {
        $before = $c->changes();
        if (!self::compareInOrder($c, $es, $as, $absorbed)) {
            return;
        }
        if (count($es) === count($as) || $c->changes() > $before) {
            return;
        }
        // What a lost block was written as has its own count of blocks.
        foreach ($es as $e) {
            if ($c->w->isLost($e) || self::holdsLostBreak($c, $e)) {
                return;
            }
        }
        if ($absorbed && count($es) < count($as)) {
            return;
        }
        // A line of a line block that reads as its closer ends the block (C2-B-123).
        $missing = $es[count($as)] ?? null;
        // The blocks below differ in number, so a line of one of them may have opened a block (C2-W-092).
        $c->misaligned = true;
        if ($owner->kind === NodeType::LineBlock && $missing !== null) {
            self::escapeLineStart($c, $missing->children(), 0, $missing);
        } elseif ($missing !== null) {
            self::missingBlock($c, $missing);
        } else {
            $c->losses[] = [$owner, null];
        }
    }

    /**
     * A table can start on a later line of a paragraph, so block-by-block comparison cannot always reach the text pipe
     * that closes its row: the last bare `|` of the paragraph takes the backslash (carve-js write.ts).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Node $parsed
     */
    private static function escapeTableCloser(WriterState $w, Check $check, array $group, Node $parsed): bool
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
                    $check->escapes[] = new Escape($node, $at);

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
    public static function compareGroup(WriterState $w, Node $document, array $group, string $source, bool $first): Check
    {
        $check = new Check($w);
        $check->source = $source;
        $parsed = self::parseChunk($w, $source);
        $w->parsed = $parsed;
        if (self::escapeTableCloser($w, $check, $group, $parsed)) {
            return $check;
        }
        self::compareBlocks($check, $group, $parsed->children(), $document);
        self::escapeOpeners($check, $parsed, $first ? 1 : 2);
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
