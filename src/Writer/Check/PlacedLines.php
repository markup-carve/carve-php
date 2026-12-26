<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\Blocks;

/**
 * C2-W-088: a node over a blank line ends its block in the parse, so what stands around it is in other blocks. This finds
 * each part of the lines of the tree in the written source (carve-js write-check-placed.ts).
 *
 * @internal
 */
final class PlacedLines
{
    /**
     * @var string
     */
    public const BLANK_LINE = '/\n[ \t\r]*\n/';

    /**
     * What stands behind a line of the tree, by its place.
     *
     * @var array<string, string>
     */
    private const BEHIND = ['line' => '/[ \t]*\\\\?\n/A', 'cell' => '/[ \t]*[|\n]/A', 'title' => '/"/A'];

    /**
     * Searches without a result before no further line is looked for, so that the search stays linear (C2-W-010).
     *
     * @var int
     */
    private const MAX_MISSES = 8;

    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * Whether the source of `$node` holds a blank line, which ends the block there. A code span has none (C2-W-016).
     */
    public static function holdsBlankLine(Node $node): bool
    {
        if (
            $node->value !== null && $node->kind !== NodeType::Text && $node->kind !== NodeType::Code
            && preg_match(self::BLANK_LINE, $node->value) === 1
        ) {
            return true;
        }

        foreach (Compare::isInlineParent($node) ? $node->children() : [] as $child) {
            if (self::holdsBlankLine($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts of the lines of `$blocks` that `$source` holds from `$from` to `$to`, each with its first byte and the one
     * behind it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     * @param string $source
     * @param int $from
     * @param int $to
     *
     * @return list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, int, int}>
     */
    public function find(array $blocks, string $source, int $from, int $to): array
    {
        $region = substr($source, $from, $to - $from);
        $placed = [];
        $cursor = 0;
        $misses = 0;
        foreach ($this->treeLines($blocks) as [$nodes, $slot, $behindPart, $beforePart]) {
            $written = $this->w->spell->inlines($this->w, $nodes, $slot === 'cell' ? Spell::IN_CELL : 0);
            $spelled = self::withoutBlankEnds($slot === 'title' ? Blocks::titleQuotes($written) : $written, $behindPart, $beforePart);
            if ($spelled === '') {
                continue;
            }
            $found = self::findSpelled($region, $spelled, $cursor, $beforePart ? null : self::BEHIND[$slot]);
            if ($found !== null) {
                $placed[] = [$nodes, $from + $found[0], $from + $found[1]];
                $cursor = $found[1];
            } elseif (++$misses === self::MAX_MISSES) {
                break;
            }
        }

        return $placed;
    }

    /**
     * The lines of `$blocks` in the order of the source, each with its place, and whether another part of the line stands
     * before and behind it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $blocks
     *
     * @return list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, string, bool, bool}>
     */
    private function treeLines(array $blocks): array
    {
        $lines = [];
        $pending = [];
        foreach (array_reverse($blocks) as $block) {
            $pending[] = [$block, 'line'];
        }
        while (($next = array_pop($pending)) !== null) {
            [$node, $slot] = $next;
            // C2-N-081: the source does not hold the children of an include.
            if ($node->kind === NodeType::IncludeNode) {
                continue;
            }
            $title = $node->slot('title');
            if ($title !== null) {
                $lines[] = [$title, 'title', false, false];
            }
            if (Compare::isInlineParent($node)) {
                foreach (self::brokenLines($node->children()) as $line) {
                    array_push($lines, ...self::lineParts($line, $slot));
                }
            } else {
                $below = $node->kind === NodeType::TableCell ? 'cell' : $slot;
                foreach (array_reverse($node->children()) as $child) {
                    $pending[] = [$child, $below];
                }
            }
            $caption = ($node->slot('caption') ?? [])[0] ?? null;
            if ($caption !== null) {
                $pending[] = [$caption, 'line'];
            }
        }

        return $lines;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return non-empty-list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private static function brokenLines(array $nodes): array
    {
        $lines = [];
        $line = [];
        foreach ($nodes as $node) {
            if ($node->isBreak()) {
                $lines[] = $line;
                $line = [];
            } else {
                $line[] = $node;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    /**
     * A node over a blank line stands alone, since the parse has what follows it in another block. So the marks of a node
     * around it read as text, and its content is part of the line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $line
     * @param string $slot
     *
     * @return list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, string, bool, bool}>
     */
    private static function lineParts(array $line, string $slot): array
    {
        $parts = [];
        $part = [];
        // Null stands for the marks of a node around a blank line.
        $pending = array_reverse($line);
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node !== null && !self::holdsBlankLine($node)) {
                $part[] = $node;

                continue;
            }
            if ($part !== []) {
                $parts[] = $part;
                $part = [];
            }
            if ($node !== null && Compare::isInlineParent($node)) {
                array_push($pending, null, ...array_reverse($node->children()));
            } elseif ($node !== null) {
                $parts[] = [$node];
            }
        }
        if ($part !== []) {
            $parts[] = $part;
        }
        $last = count($parts) - 1;
        $lines = [];
        foreach ($parts as $at => $nodes) {
            $lines[] = [$nodes, $slot, $at > 0, $at < $last];
        }

        return $lines;
    }

    /**
     * `$line` without the blanks around it, which the source or its parse may not hold (C2-B-027), beside no other part.
     */
    private static function withoutBlankEnds(string $line, bool $behindPart, bool $beforePart): string
    {
        $line = $behindPart ? $line : ltrim($line, " \t");

        return $beforePart ? $line : rtrim($line, " \t");
    }

    /**
     * Where `$spelled` stands from `$cursor` on, in front of `$behind`. A line feed in one of its nodes puts the prefix of
     * the block before each further line.
     *
     * @return array{int, int}|null
     */
    private static function findSpelled(string $region, string $spelled, int $cursor, ?string $behind): ?array
    {
        $lines = [];
        $all = explode("\n", $spelled);
        foreach ($all as $at => $line) {
            $line = self::withoutBlankEnds($line, $at === 0, $at === count($all) - 1);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $start = null;
        $end = $cursor;
        foreach ($lines as $at => $line) {
            $found = self::findLine($region, $line, $end, $at === count($lines) - 1 ? $behind : self::BEHIND['line']);
            if ($found === null) {
                return null;
            }
            $start ??= $found;
            $end = $found + strlen($line);
        }

        return $start === null ? null : [$start, $end];
    }

    private static function findLine(string $source, string $line, int $cursor, ?string $behind): ?int
    {
        for ($at = strpos($source, $line, $cursor); $at !== false; $at = strpos($source, $line, $at + 1)) {
            if ($behind === null || preg_match($behind, $source, offset: $at + strlen($line)) === 1) {
                return $at;
            }
        }

        return null;
    }
}
