<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use WeakMap;

/**
 * C2-W-088: a break of a pipe table cell that has no spelling (C2-W-067) stands in the written tree as what its source
 * reads as, and the blanks that start a line are left out, so the comparison with the parse finds every escape behind
 * them. Each is reported (C2-W-117). Mirrors carve-js `write-cell-read.ts` and `write-line-starts.ts`.
 *
 * @internal
 */
final class LostLines
{
    /**
     * @var list<array{string, \MarkupCarve\Carve\Ast\Node, string|null}> The path, node and field of each loss.
     */
    private array $lost = [];

    /**
     * @var array<string, list<int>> The indexes of the texts left out, in order, by the path of their list.
     */
    public array $removed = [];

    /**
     * The blanks that are still written in front of a node, although no parse reads them.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    public readonly WeakMap $blanks;

    /**
     * The breaks of the cell that have no spelling, by path, and how many of them have content behind them.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $breaks = [];

    private int $before = 0;

    /**
     * The paths of the nodes in place of breaks.
     *
     * @var array<string, true>
     */
    private array $made = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\RecordedRows $rows
     * @param \MarkupCarve\Carve\Writer\CellMarks $marks The split marks, whose paths the cells have.
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $text The context of the write, which knows the earlier passes.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly RecordedRows $rows,
        private readonly CellMarks $marks,
        private readonly ?TextWriteContext $text,
    ) {
        $this->blanks = new WeakMap();
    }

    /**
     * @return \MarkupCarve\Carve\Ast\Node|null Null where the cell stays as it is.
     */
    public function cell(Node $cell, string $path): ?Node
    {
        $block = $this->read->childList($cell)[0] ?? null;
        $nodes = $this->read->childList($block);
        if (!$block instanceof CellParagraph || (count($nodes) === 1 && $nodes[0] instanceof Text)) {
            return null;
        }
        // A cell of texts and soft breaks keeps its blanks, as one of text alone in a delimited table does.
        $starts = !$this->holdsOnlyText($nodes);
        $trimmed = $this->trimmed($nodes, $path . '/children/0/children', $starts, true);
        $written = $trimmed === null ? $cell : $this->read->withChildren($cell, [$this->read->withChildren($block, $trimmed)]);
        $nodes = $trimmed ?? $nodes;
        if ($this->read->holdsBreak($nodes) && !$this->holdsLineComment($nodes)) {
            $written = $this->withoutBreaks($written, $path, $nodes);
        }

        return $written === $cell ? null : $written;
    }

    /**
     * A paragraph, a heading or a term. A heading or term of blanks and breaks alone is lost as a whole, so it stays.
     *
     * @return \MarkupCarve\Carve\Ast\Node|null Null where the leaf stays as it is.
     */
    public function leaf(Node $leaf, string $path): ?Node
    {
        $nodes = $this->read->childList($leaf);
        if (!$leaf instanceof Paragraph && (!($leaf instanceof Heading || $leaf instanceof DefinitionTerm) || $this->isBlank($nodes))) {
            return null;
        }
        $starts = true;
        $trimmed = $this->trimmed($nodes, $path . '/children', $starts, false);

        return $trimmed === null ? null : $this->read->withChildren($leaf, $trimmed);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function isBlank(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof SoftBreak && (!$node instanceof Text || trim($node->value, " \t") !== '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The path before this pass of `$path` in the written tree; null where it is that of a node in place of a break, whose
     * loss is that of the break.
     */
    public function origin(string $path): ?string
    {
        return isset($this->made[$path]) || isset($this->made[substr($path, 0, (int)strrpos($path, '/'))]) ? null
            : $this->suppliedPath($path);
    }

    /**
     * `LineEndBlanks::suppliedPath()` for lists in order: a paragraph can lose as many texts as it has reports.
     */
    private function suppliedPath(string $path): string
    {
        if ($this->removed === [] || $path === '') {
            return $path;
        }
        $supplied = '';
        foreach (explode('/', substr($path, 1)) as $step) {
            $gone = $this->removed[$supplied] ?? [];
            $from = 0;
            $to = ctype_digit($step) ? count($gone) : 0;
            while ($from < $to) {
                $middle = intdiv($from + $to, 2);
                if ($gone[$middle] - $middle <= (int)$step) {
                    $from = $middle + 1;
                } else {
                    $to = $middle;
                }
            }
            $supplied .= '/' . ($from === 0 ? $step : (string)((int)$step + $from));
        }

        return $supplied;
    }

    /**
     * The losses at their places in the supplied tree, with those of the breaks past the limit of a row.
     *
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $limited
     *
     * @return list<array{string, \MarkupCarve\Carve\Ast\Node, string|null}>
     */
    public function losses(array $limited): array
    {
        $losses = [];
        foreach ($limited as $path => $break) {
            $losses[] = [$path, $break, null];
        }
        foreach ($this->lost as [$path, $node, $field]) {
            $origin = $this->marks->origin($path);
            // The soft break in place of a hard break past the limit is no loss of its own.
            if (!isset($limited[$origin])) {
                $losses[] = [$origin, $node, $field];
            }
        }

        return $losses;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function holdsOnlyText(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Text && !$node instanceof SoftBreak) {
                return false;
            }
        }

        return true;
    }

    /**
     * A line comment takes the rest of its row, which has reports of its own (C2-W-059).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function holdsLineComment(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Comment) {
                if ($this->read->form($node) !== 'braced') {
                    return true;
                }

                continue;
            }
            foreach ($node instanceof Text ? [] : ['children', 'fallback', 'pairs', 'base', 'annotation'] as $field) {
                if ($this->holdsLineComment($this->read->nodes($node, $field) ?? [])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The cell with what its source reads as in place of each break that has no spelling. A break that ends the content
     * stays: the comparison has nothing to find behind it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function withoutBreaks(Node $cell, string $path, array $nodes): Node
    {
        $this->breaks = [];
        $this->before = 0;
        $this->find($nodes, $path . '/children/0/children', false);
        $by = [];
        foreach (array_slice($this->breaks, 0, $this->before) as $at => $break) {
            $this->lost[] = [$this->suppliedPath($at), $break, null];
            // The backslash of a hard break and the space behind it read as a no-break space.
            $by[$at] = $break instanceof SoftBreak ? $this->read->text(' ') : new NonBreakingSpace();
            // A later pass leaves the space in place.
            $this->blanks[$by[$at]] = '';
        }

        $this->made += array_fill_keys(array_keys($by), true);

        return $by === [] ? $cell : (new ReplacedNodes($this->read))->in($cell, $path, $by);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $held Whether the nodes stand in a form that no row crosses.
     */
    private function find(array $nodes, string $path, bool $held): void
    {
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if ($node instanceof SoftBreak || $node instanceof HardBreak) {
                if ($held || $node instanceof SoftBreak) {
                    $this->breaks[$here] = $node;
                }
            } elseif ($node instanceof Text) {
                $this->before = trim($node->value, " \t") === '' ? $this->before : count($this->breaks);
            } elseif (!$this->findUnmarked($node, $here, $held)) {
                $this->findBelow($node, $here, $held);
                $this->before = count($this->breaks);
            }
        }
    }

    /**
     * Reads a form that is written as its content. False for any other node.
     */
    private function findUnmarked(Node $node, string $path, bool $held): bool
    {
        if (!$node instanceof SmallCaps && (!$node instanceof InlineExtension || $this->read->spellsExtension($node))) {
            return false;
        }
        $field = $node instanceof InlineExtension && $node->fallback !== null ? 'fallback' : 'children';
        $this->find($this->read->nodes($node, $field) ?? [], $path . '/' . $field, $held);

        return true;
    }

    private function findBelow(Node $node, string $path, bool $held): void
    {
        if ($node instanceof Ruby) {
            foreach ($node->pairs as $at => $pair) {
                $here = $path . '/pairs/' . $at;
                $this->find($this->read->nodes($pair, 'base') ?? [], $here . '/base', $held);
                $this->find($this->read->nodes($pair, 'annotation') ?? [], $here . '/annotation', true);
            }
        } elseif (!$node instanceof InlineExtension || !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)) {
            $this->find($this->read->childList($node), $path . '/children', true);
        }
    }

    /**
     * `$nodes` without the blanks that start a line; null where none does. Outside a cell only a text of blanks alone is
     * left out, and a text that keeps something takes the form of the reported openers (C2-W-088).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $starts Whether a line starts before the list, then whether one starts behind it.
     * @param bool $inCell
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function trimmed(array $nodes, string $path, bool &$starts, bool $inCell): ?array
    {
        $changed = [];
        $removed = [];
        $blanks = [];
        foreach ($nodes as $at => $node) {
            if ($node instanceof SmallCaps) {
                $content = $this->trimmed($this->read->childList($node), $path . '/' . $at . '/children', $starts, $inCell);
                if ($content !== null) {
                    $changed[$at] = $this->read->withChildren($node, $content);
                }
            } elseif (!$starts || !$node instanceof Text || $this->keepsBlanks($node)) {
                $starts = $node instanceof HardBreak || (!$inCell && $node instanceof SoftBreak);
            } else {
                $kept = ltrim($node->value, " \t");
                $starts = $kept === '';
                if ($kept === $node->value || (!$inCell && $kept !== '') || ($inCell && $this->isRecorded($path . '/' . $at))) {
                    continue;
                }
                $this->lost[] = [$path . '/' . $at, $node, 'value'];
                $blanks[$at] = substr($node->value, 0, strlen($node->value) - strlen($kept));
                if ($kept === '') {
                    $removed[] = $at;
                } else {
                    $changed[$at] = $this->read->withValue($node, $kept);
                }
            }
        }
        if ($removed !== []) {
            $this->removed[$path] = $removed;
        }

        return $changed === [] && $removed === [] ? null : $this->without(array_replace($nodes, $changed), $removed, $blanks);
    }

    private function keepsBlanks(Text $text): bool
    {
        return $this->text?->isPlaced($text) === true || $this->read->hasAny($text, LineEndBlanks::KEEPING_FIELDS);
    }

    private function isRecorded(string $path): bool
    {
        return $this->rows->startsIn($this->marks->origin($path));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param list<int> $removed The indexes of the texts left out.
     * @param array<int, string> $blanks The blanks to write in front of the next node that stays, by the index of their text.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function without(array $nodes, array $removed, array $blanks): array
    {
        $kept = [];
        $blank = '';
        $gone = array_fill_keys($removed, true);
        foreach ($nodes as $at => $node) {
            $blank .= $blanks[$at] ?? '';
            if (isset($gone[$at])) {
                continue;
            }
            if ($blank !== '') {
                // The blanks stand at a copy, since a tree can hold one node at two places.
                $node = clone $node;
                $this->blanks[$node] = $blank;
                $blank = '';
            }
            $kept[] = $node;
        }

        return $kept;
    }
}
