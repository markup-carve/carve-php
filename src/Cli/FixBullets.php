<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;

/**
 * The `+` marks that open a list item once they are written as `-`. All marks of a pass are judged together: a mark can
 * turn a later line into code.
 *
 * @internal
 */
final class FixBullets
{
    /**
     * @var int
     */
    private const MAX_ROUNDS = 10;

    /**
     * What can stand between two marks of one line: another mark, a quote sign or a task box.
     *
     * @var string
     */
    private const MARK = '/^(?:[-+*>:.]|\[.\]|\(?[^\s()]+[.)])$/';

    /**
     * The `+` marks at an offset and directly behind it on its line, in source order.
     *
     * @return non-empty-list<int>
     */
    public function chain(string $source, int $offset): array
    {
        $marks = [$offset];
        $at = $offset;
        while (preg_match('/\G(\[ \]|\S+)[ \t]+(?=\S)/', $source, $parts, 0, $at) === 1 && preg_match(self::MARK, $parts[1]) === 1) {
            if ($parts[1] === '+' && $at > $offset) {
                $marks[] = $at;
            }
            $at += strlen($parts[0]);
        }

        return $marks;
    }

    /**
     * The marks that open an item where all of them are written.
     *
     * @param string $source
     * @param list<int> $marks In source order.
     *
     * @return list<int>
     */
    public function opening(string $source, array $marks): array
    {
        for ($round = 0; $marks !== [] && $round < self::MAX_ROUNDS; $round++) {
            $changed = $source;
            foreach ($marks as $mark) {
                $changed[$mark] = '-';
            }
            $items = $this->items($changed);
            $open = array_values(array_filter($marks, static fn (int $mark): bool => isset($items[$mark])));
            if (count($open) === count($marks)) {
                break;
            }
            $marks = $open;
        }

        return $marks;
    }

    /**
     * The sites of the marks that open no item in the source.
     *
     * @param string $source
     * @param array<int, string> $marks The site key of each mark, by offset.
     *
     * @return array<int, string>
     */
    public function closed(string $source, array $marks): array
    {
        return $marks === [] ? [] : array_diff_key($marks, $this->items($source));
    }

    /**
     * @return array<int, true> By the offset of the marker.
     */
    private function items(string $source): array
    {
        $items = [];
        foreach ((new NodeWalker(Carve::parse($source)))->all() as $node) {
            if ($node instanceof ListItem && $node->pos !== null && $node->pos->file === null) {
                $items[$node->pos->startOffset] = true;
            }
        }

        return $items;
    }
}
