<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Ast\EditorTreeMap;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * Text and row ranges inside a block, including tables nested in containers (C2-T-067).
 *
 * @internal
 */
final class TableParts
{
    /**
     * @var array<int, array{int, int}> Continued rows without a contiguous node position, by object ID.
     */
    private array $continued = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node\TableRow|\MarkupCarve\Carve\Ast\Node\Text>
     */
    private array $parts = [];

    /**
     * @var array<int, string> Sibling comments inside each continued row's layout range.
     */
    private array $comments = [];

    /**
     * @var array<int, int> Offset of the first enclosed comment relative to its row.
     */
    private array $commentOffsets = [];

    private readonly NodeWalker $walker;

    public function __construct(private readonly Document $tree, private readonly string $bytes = '', ?Layout $layout = null)
    {
        $this->walker = new NodeWalker($tree);
        $map = null;
        foreach ($layout->nodes ?? [] as $entry) {
            if (!$entry->continuationLines || $entry->startOffset === null || $entry->endOffset === null) {
                continue;
            }
            $map ??= EditorTreeMap::of($tree);
            $row = $map->at($entry->path);
            if ($row instanceof TableRow) {
                $this->continued[spl_object_id($row)] = [$entry->startOffset, $entry->endOffset];
            }
        }
    }

    public function select(int $index, SourceIsland $level): bool
    {
        $this->parts = [];
        $this->comments = [];
        $this->commentOffsets = [];
        $block = $this->tree->children[$index] ?? null;
        if ($block instanceof Node) {
            $this->collect($block, $level, false);
        }

        return $this->parts !== [];
    }

    private function collect(Node $node, SourceIsland $level, bool $inRow): void
    {
        if (($level === SourceIsland::Row && $node instanceof TableRow) || ($inRow && $node instanceof Text)) {
            $this->parts[] = $node;

            return;
        }
        if ($level === SourceIsland::Row && $node instanceof Comment && $node->pos !== null) {
            $this->keepComment($node->pos->startOffset, $node->pos->endOffset);
        }
        foreach ($this->walker->children($node) as $child) {
            $this->collect($child, $level, $inRow || $node instanceof TableRow);
        }
    }

    private function keepComment(int $start, int $end): void
    {
        $index = count($this->parts) - 1;
        $row = $this->parts[$index] ?? null;
        $range = $row === null ? null : $this->continued[spl_object_id($row)] ?? null;
        if ($range === null || $start < $range[0] || $end > $range[1]) {
            return;
        }
        // Keep the original separator and quote prefix when the comment has its own line.
        while ($start > $range[0] && str_contains(" \t>", $this->bytes[$start - 1])) {
            $start--;
        }
        if ($start > $range[0] && $this->bytes[$start - 1] === "\n") {
            $start--;
            if ($start > $range[0] && $this->bytes[$start - 1] === "\r") {
                $start--;
            }
        }
        $this->commentOffsets[$index] ??= $start - $range[0];
        $this->comments[$index] = ($this->comments[$index] ?? '') . substr($this->bytes, $start, $end - $start);
    }

    /**
     * @return array{int, int}|null
     */
    private function range(TableRow|Text $node): ?array
    {
        if ($node->segments) {
            return null;
        }
        if ($node->pos !== null) {
            return [$node->pos->startOffset, $node->pos->endOffset];
        }

        return $this->continued[spl_object_id($node)] ?? null;
    }

    private function replacement(TableRow|Text $node): ?string
    {
        if ($node instanceof Text) {
            return $node->value;
        }
        $range = $this->range($node);

        return $range === null ? null : substr($this->bytes, $range[0], $range[1] - $range[0]);
    }

    private function withComments(int $at, string $replacement, self $target): string
    {
        $original = $this->comments[$at] ?? '';
        if (!isset($target->comments[$at])) {
            return $replacement . $original;
        }
        // The writer can enclose comments in a final row by adding a continuation after them.
        $offset = $target->commentOffsets[$at];
        $length = strlen($target->comments[$at]);
        if ($original === '' || substr($replacement, $offset, $length) !== $target->comments[$at]) {
            return $replacement;
        }

        return substr_replace($replacement, $original, $offset, $length);
    }

    /**
     * A span mark in another row can change the computed size of an untouched cell.
     */
    private function authoredRow(TableRow $row): TableRow
    {
        $cells = [];
        foreach ($row->children as $cell) {
            if ($cell instanceof TableCell && ($cell->rowspan !== null || $cell->colspan !== null)) {
                $cell = $cell->withRowspan(null)->withColspan(null);
            }
            $cells[] = $cell;
        }

        return $row->withChildren($cells);
    }

    private function same(TableRow|Text $before, TableRow|Text $after): bool
    {
        if ($before instanceof Text || $after instanceof Text) {
            return $before instanceof Text && $after instanceof Text && $before->value === $after->value;
        }
        $reader = new ReadonlyInput(positions: false, nodeIds: false);

        return TreeEquality::equal($reader->subtree($this->authoredRow($before)), $reader->subtree($this->authoredRow($after)));
    }

    /**
     * @return list<\MarkupCarve\Carve\SourcePatch\SourceEdit>|null
     */
    public function edits(self $target, Utf8Units $units): ?array
    {
        if (count($this->parts) !== count($target->parts)) {
            return null;
        }
        $edits = [];
        $end = 0;
        foreach ($this->parts as $at => $node) {
            $next = $target->parts[$at];
            if ($this->same($node, $next)) {
                continue;
            }
            $range = $this->range($node);
            $replacement = $target->replacement($next);
            if ($range === null || $range[0] < $end || $replacement === null) {
                return null;
            }
            if ($node instanceof TableRow) {
                $replacement = $this->withComments($at, $replacement, $target);
            }
            [$start, $end] = $range;
            $edit = $units->narrow(substr($this->bytes, $start, $end - $start), $replacement, $start);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }

        return $edits ?: null;
    }
}
