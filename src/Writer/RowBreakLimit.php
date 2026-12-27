<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-L-035: the source of a table row must not grow with its breaks times its columns, so past a number of empty cells
 * the breaks that would start continuation rows are written as spaces. Mirrors carve-js `write-cell-limit.ts`.
 *
 * @internal
 */
final class RowBreakLimit
{
    /**
     * The empty cells that the generated continuation rows of one row may hold.
     *
     * @var int
     */
    private const EMPTY_CELLS = 10_000;

    /**
     * The walk stands in the row itself.
     *
     * @var int
     */
    private const ROW = 0;

    /**
     * It stands in a mark that a break splits.
     *
     * @var int
     */
    private const MARK = 1;

    /**
     * It stands in a form written as its content, whose marks no break splits.
     *
     * @var int
     */
    private const FALLBACK = 2;

    /**
     * The breaks written as spaces, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public array $lost = [];

    /**
     * The breaks of the cell that start a row no record holds, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $found = [];

    /**
     * The path of the last break, until content behind it shows that it starts a row.
     */
    private ?string $open = null;

    private ?Node $break = null;

    /**
     * Whether a cell of the last table holds blocks. They are written flat first, and the pass over that tree counts the
     * breaks and splits the marks.
     */
    public bool $holdsBlocks = false;

    /**
     * Whether no row of the last table holds blocks, a break or a blank behind a cell mark, so its cells stay as they are.
     */
    public bool $isPlain = true;

    private readonly ReplacedNodes $replaced;

    public function __construct(private readonly NodeRead $read, private readonly RecordedRows $rows)
    {
        $this->replaced = new ReplacedNodes($read);
    }

    /**
     * The table with a soft break, which a cell writes as a space, for each of these breaks; null where no row is past
     * the limit.
     */
    public function table(Node $table, string $path): ?Node
    {
        $spans = null;
        $changed = [];
        $lost = [];
        $this->holdsBlocks = false;
        $this->isPlain = true;
        foreach ($this->read->childList($table) as $g => $group) {
            foreach ($group instanceof Comment ? [] : $this->read->childList($group) as $r => $row) {
                $at = $path . '/children/' . $g . '/children/' . $r;
                $cells = $row instanceof TableRow ? $this->cells($row, $at) : [];
                if ($cells === []) {
                    continue;
                }
                $spans ??= SpanMarks::of($this->read, $table, $path)->rows ?? [];
                $counts = array_map(count(...), $cells);
                $width = count($spans[$at] ?? $this->read->childList($row));
                if (max($counts) * $width - array_sum($counts) > self::EMPTY_CELLS) {
                    $breaks = array_merge(...$cells);
                    $lost += $breaks;
                    $changed[$g][$r] = $this->replaced->in($row, $at, array_map(fn (): Node => $this->read->softBreak(), $breaks));
                }
            }
        }
        if ($changed === [] || $this->holdsBlocks) {
            return null;
        }
        $this->lost += $lost;
        $groups = $this->read->childList($table);
        foreach ($changed as $g => $rows) {
            $groups[$g] = $this->read->withChildren($groups[$g], array_replace($this->read->childList($groups[$g]), $rows));
        }

        return $this->read->withChildren($table, $groups);
    }

    /**
     * @return list<array<string, \MarkupCarve\Carve\Ast\Node>> The breaks of each cell that has some.
     */
    private function cells(Node $row, string $path): array
    {
        $cells = [];
        foreach ($this->read->childList($row) as $at => $cell) {
            if ($this->read->isTextCell($cell)) {
                continue;
            }
            $blocks = $this->read->childList($cell);
            $this->holdsBlocks = $this->holdsBlocks || count($blocks) > 1 || ($blocks !== [] && !$blocks[0] instanceof CellParagraph);
            $nodes = $this->holdsBlocks ? [] : $this->read->childList($blocks[0] ?? null);
            if ($this->isPlain) {
                $this->isPlain = !$this->holdsBlocks && !$this->mayStartBlank($nodes[0] ?? null);
            }
            if (!$this->mayHoldBreak($nodes)) {
                continue;
            }
            $this->isPlain = false;
            $this->found = [];
            $this->open = null;
            $this->read($nodes, $path . '/children/' . $at . '/children/0/children', self::ROW);
            if ($this->found !== []) {
                $cells[] = $this->found;
            }
        }

        return $cells;
    }

    private function mayStartBlank(?Node $node): bool
    {
        return $node instanceof SmallCaps || ($node instanceof Text && ltrim($node->value[0] ?? '', " \t") === '');
    }

    /**
     * Also notes a soft break, which starts no row.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function mayHoldBreak(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                continue;
            }
            if ($node instanceof SoftBreak) {
                $this->isPlain = false;
            }
            if (
                $node instanceof HardBreak || $node instanceof Ruby || $node instanceof InlineExtension
                || $this->mayHoldBreak($this->read->childList($node))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param int $host
     */
    private function read(array $nodes, string $path, int $host): void
    {
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if ($this->open !== null && $this->rows->startsAt($here)) {
                $this->open = null;
            }
            if ($node instanceof HardBreak) {
                $this->close();
                $this->open = $here;
                $this->break = $node;
            } elseif (!$this->enter($node, $here, $host) && $this->holdsContent($node)) {
                $this->close();
            }
        }
    }

    /**
     * Reads the content of a form that a break can stand in. False for any other node.
     */
    private function enter(Node $node, string $path, int $host): bool
    {
        if ($this->read->isOmittedPair($node)) {
            return true;
        }
        if ($host !== self::FALLBACK && in_array($this->read->kind($node), CellMarks::SPLIT, true)) {
            $this->read($this->read->childList($node), $path . '/children', self::MARK);

            return true;
        }
        if ($host === self::MARK) {
            return false;
        }
        if ($node instanceof Ruby) {
            foreach ($node->pairs as $at => $pair) {
                $this->read($this->read->nodes($pair, 'base') ?? [], $path . '/pairs/' . $at . '/base', $host);
                // The parentheses around the annotation are content.
                $this->close();
            }

            return true;
        }
        if (!$node instanceof SmallCaps && (!$node instanceof InlineExtension || $this->read->spellsExtension($node))) {
            return false;
        }
        $field = $node instanceof InlineExtension && $node->fallback !== null ? 'fallback' : 'children';
        $this->read($this->read->nodes($node, $field) ?? [], $path . '/' . $field, self::FALLBACK);

        return true;
    }

    private function close(): void
    {
        if ($this->open !== null && $this->break !== null) {
            $this->found[$this->open] = $this->break;
        }
        $this->open = null;
    }

    /**
     * An empty text, a text of only spaces and tabs, and a soft break are no content behind a break.
     */
    private function holdsContent(Node $node): bool
    {
        if ($node instanceof SoftBreak) {
            return false;
        }

        return !$node instanceof Text || $node->attrs !== null || trim($node->value, " \t") !== '';
    }
}
