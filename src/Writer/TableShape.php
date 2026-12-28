<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * What the writer reads off the shape of a table: its row groups, header rows, body keys and whether it takes the
 * delimited form (C2-W-061 to C2-W-068, C2-W-136).
 *
 * @internal
 *
 * @phpstan-type TableRows array<\MarkupCarve\Carve\Ast\Node>
 */
final class TableShape
{
    /**
     * The row groups of a table.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    public const GROUPS = [NodeType::TableHead, NodeType::TableBody, NodeType::TableFoot];

    /**
     * @var array<string>
     */
    public const BODY_KEYS = ['body-rows', 'body-header-rows', 'body-header-cols'];

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * C2-W-066: the table is written in a delimited form. `$format` is its recorded `sourceFormat`, null where none
     * is recorded.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Layout\SourceFormat|null $format
     * @param bool $spans The table needs span marks, which have no delimited form.
     *
     * @return bool
     */
    public function writesDelimited(Node $node, ?SourceFormat $format, bool $spans): bool
    {
        $rows = array_sum($this->rowCounts($this->groups($node)));
        $wanted = ($format !== null && $format !== SourceFormat::Pipe) || ($format === null && $this->pipeCannotSpell($node));

        return $rows === 0 || ($wanted && !$spans && $this->allowsDelimited($node));
    }

    /**
     * Every row group in source order; a table may hold several bodies (C2-W-136).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: array<\MarkupCarve\Carve\Ast\Node>}>
     */
    public function groups(Node $node): array
    {
        $groups = [];
        foreach ($this->read->childList($node) as $group) {
            $type = $this->read->kind($group);
            if ($type === null || !in_array($type, self::GROUPS, true)) {
                continue;
            }
            $groups[] = [$type, $this->rowsOf($group)];
        }

        return $groups;
    }

    /**
     * The rows of a row group.
     *
     * @param \MarkupCarve\Carve\Ast\Node $group
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    public function rowsOf(Node $group): array
    {
        $rows = [];
        foreach ($this->read->childList($group) as $row) {
            if ($row instanceof TableRow) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * A zero-cell row reads back as one empty cell from its `||` spelling.
     */
    public function hasEmptyRow(Node $table): bool
    {
        foreach ($this->groups($table) as [, $rows]) {
            foreach ($rows as $row) {
                if ($this->read->childList($row) === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The rows of each kind of group, by the value of the group kind.
     *
     * @param array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: array<\MarkupCarve\Carve\Ast\Node>}> $groups
     *
     * @return array<string, int>
     */
    public function rowCounts(array $groups): array
    {
        $counts = [];
        foreach (self::GROUPS as $kind) {
            $counts[$kind->value] = 0;
        }
        foreach ($groups as [$type, $rows]) {
            $counts[$type->value] = ($counts[$type->value] ?? 0) + count($rows);
        }

        return $counts;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $rows
     * @param bool $marksAreHeaders A row of span marks alone counts as a header row.
     */
    public function leadingHeaderRows(array $rows, bool $marksAreHeaders = false): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if (!$row instanceof TableRow) {
                continue;
            }
            if (!$this->headerRow($row, $marksAreHeaders)) {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * C2-W-136: a row of header cells and marks; a span mark has no header mark of its own, so it neither makes nor
     * breaks a header row.
     *
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param bool $marksAreHeaders A row of span marks alone counts as a header row.
     */
    public function headerRow(Node $row, bool $marksAreHeaders): bool
    {
        $header = false;
        foreach ($this->read->childList($row) as $cell) {
            if (!$cell instanceof TableCell) {
                continue;
            }
            if ($this->read->header($cell)) {
                $header = true;
            } elseif ($this->read->span($cell) === null) {
                return false;
            }
        }

        return $marksAreHeaders || $header;
    }

    /**
     * C2-W-136: record the data rows and leading header rows of each body.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return array<\MarkupCarve\Carve\Writer\TableBodyRows>
     */
    public function bodyFacts(Node $node): array
    {
        $facts = [];
        foreach ($this->read->childList($node) as $body) {
            if (!$body instanceof TableBody) {
                continue;
            }
            $rows = $this->rowsOf($body);
            $headers = $this->leadingHeaderRows($rows);
            $facts[] = new TableBodyRows(count($rows) - $headers, $headers, $this->read->rowHeadColumns($body));
        }

        return $facts;
    }

    /**
     * The value of a table key that `attrs` keeps (C2-B-227), or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $key
     *
     * @return string|null
     */
    public function keptKey(Node $node, string $key): ?string
    {
        foreach ($this->read->keyValues($node) as [$name, $value]) {
            if ($name === $key) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public function keepsBodyKey(Node $node): bool
    {
        foreach (self::BODY_KEYS as $key) {
            if ($this->keptKey($node, $key) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-136: beside a kept body key, more than one body, an empty body or a `rowHeadColumns` has no spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public function bodyKeysUnspellable(Node $node): bool
    {
        if (!$this->keepsBodyKey($node)) {
            return false;
        }
        $bodies = $this->bodyFacts($node);
        if (count($bodies) > 1) {
            return true;
        }

        return $bodies !== [] && ($bodies[0]->dataRows + $bodies[0]->headerRows === 0 || $bodies[0]->rowHeadColumns !== null);
    }

    /**
     * C2-B-178, C2-B-187: the head that the written rows give without `header-rows`, where `$bodyHeaders` drops the
     * header marks of each body's leading header rows and `$foot` is the foot an empty `body-rows` ends the head above.
     *
     * @param array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: array<\MarkupCarve\Carve\Ast\Node>}> $groups
     * @param bool $bodyHeaders
     * @param int $foot
     *
     * @return int
     */
    public function markedHead(array $groups, bool $bodyHeaders, int $foot): int
    {
        $head = 0;
        $total = 0;
        $open = true;
        foreach ($groups as [$type, $rows]) {
            $stripped = $bodyHeaders && $type === NodeType::TableBody ? $this->leadingHeaderRows($rows) : 0;
            foreach ($rows as $index => $row) {
                $total++;
                // A mark in the head is written with a header mark (C2-W-063), so a row of marks reads as a header row.
                if ($open && $index >= $stripped && $this->leadingHeaderRows([$row], $type === NodeType::TableHead) === 1) {
                    $head++;
                } else {
                    $open = false;
                }
            }
        }
        if ($foot > 0 && $foot <= $total) {
            $head = min($head, $total - $foot);
        }

        return $head;
    }

    /**
     * @param array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: array<\MarkupCarve\Carve\Ast\Node>}> $groups
     *
     * @return bool
     */
    public function headEndsAboveFoot(array $groups): bool
    {
        $headIsMarked = true;
        foreach ($groups as [$type, $rows]) {
            if ($type === NodeType::TableHead && $this->leadingHeaderRows($rows, true) !== count($rows)) {
                $headIsMarked = false;
            }
            if ($type === NodeType::TableFoot) {
                return $headIsMarked && $rows !== [] && $this->leadingHeaderRows([$rows[0]]) === 1;
            }
        }

        return false;
    }

    /**
     * C2-B-187, C2-B-230: the written keys hold an empty `body-rows` that takes effect, so it ends the head above the
     * foot. Made keys stand where `attrs` keeps no body key (C2-W-136).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $kept The body keys of `attrs` are written.
     * @param array<array{0: string, 1: string}> $made
     *
     * @return bool
     */
    public function writesNoBody(Node $node, bool $kept, array $made): bool
    {
        $written = [];
        foreach (self::BODY_KEYS as $key) {
            $written[$key] = $kept ? $this->keptKey($node, $key) : null;
        }
        foreach ($made as [$key, $value]) {
            if (array_key_exists($key, $written)) {
                $written[$key] = $value;
            }
        }

        return $written['body-rows'] !== null && trim($written['body-rows'], " \t") === ''
            && ($written['body-header-rows'] === null || trim($written['body-header-rows'], " \t") === '')
            && $written['body-header-cols'] === null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $cell
     *
     * @return string|null
     */
    public function plainCell(Node $cell): ?string
    {
        if (
            $this->read->span($cell) !== null || $this->read->has($cell, 'attrs') || $this->read->align($cell) !== null
            || $this->read->valign($cell) !== null
        ) {
            return null;
        }
        $blocks = $this->read->childList($cell);
        if ($blocks === []) {
            return '';
        }
        if (count($blocks) !== 1 || !($blocks[0] ?? null) instanceof CellParagraph) {
            return null;
        }
        $inlines = $this->read->childList($blocks[0]);
        if ($inlines === []) {
            return '';
        }
        $text = $inlines[0] ?? null;
        if (count($inlines) !== 1 || !$text instanceof ReadonlyText || $this->read->has($text, 'attrs')) {
            return null;
        }

        return $this->read->value($text);
    }

    /**
     * C2-W-005: a cell text with a line break or with whitespace at an end needs the delimited form.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public function pipeCannotSpell(Node $node): bool
    {
        foreach ($this->groups($node) as [, $rows]) {
            foreach ($rows as $row) {
                foreach ($this->read->childList($row) as $cell) {
                    $text = $this->plainCell($cell);
                    if ($text !== null && $text !== '' && (str_contains($text, "\n") || trim($text, " \t") !== $text)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * C2-W-066: a delimited table needs cells of plain text, its head as its first rows and no spans, and it holds no
     * comment (C2-A-082).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public function allowsDelimited(Node $node): bool
    {
        if ($this->holdsComment($node)) {
            return false;
        }
        foreach ($this->read->childList($node) as $group) {
            if ($this->read->has($group, 'attrs')) {
                return false;
            }
        }
        foreach ($this->groups($node) as [$type, $rows]) {
            // C2-B-230: `body-header-rows` spells the leading header rows of a body.
            $bodyHeaders = $type === NodeType::TableBody ? $this->leadingHeaderRows($rows) : 0;
            foreach ($rows as $r => $row) {
                if ($this->read->has($row, 'attrs')) {
                    return false;
                }
                $wanted = $type === NodeType::TableHead || $r < $bodyHeaders;
                foreach ($this->read->childList($row) as $cell) {
                    $header = $this->read->header($cell);
                    if ($this->plainCell($cell) === null || $header !== $wanted) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Whether a comment stands among the groups of a table or among the rows of one.
     */
    private function holdsComment(Node $table): bool
    {
        foreach ($this->read->childList($table) as $group) {
            if ($group instanceof Comment) {
                return true;
            }
            foreach ($this->read->childList($group) as $row) {
                if ($row instanceof Comment) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Without a mark or a count there is no span to compare and no tree copy is
     * needed. Plain wide tables otherwise duplicate every cell in JSON form.
     *
     * @param \MarkupCarve\Carve\Ast\Node $table
     */
    public function hasSpanFields(Node $table): bool
    {
        foreach ($this->read->childList($table) as $group) {
            foreach ($this->read->childList($group) as $row) {
                foreach ($this->read->childList($row) as $cell) {
                    if (
                        $this->read->span($cell) !== null || ($this->read->colspan($cell) ?? 1) > 1
                        || ($this->read->rowspan($cell) ?? 1) > 1
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * A body, or a head of header rows above one body that does not lead with a header row, reads back unchanged.
     *
     * @param array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: int, 3: TableRows, 4: string, 5: int|null}> $groups
     */
    public function plainGroups(array $groups): bool
    {
        foreach ($groups as $group) {
            if ($group[5] !== null) {
                return false;
            }
        }
        $body = $groups[count($groups) - 1];
        if ($body[0] !== NodeType::TableBody || $body[1] === 0 || count($groups) > 2 || $this->leadingHeaderRows([$body[3][0]]) > 0) {
            return false;
        }
        if (count($groups) === 1) {
            return true;
        }
        $head = $groups[0];
        if ($head[0] !== NodeType::TableHead || $head[1] === 0) {
            return false;
        }
        foreach ($head[3] as $row) {
            if ($this->leadingHeaderRows([$row]) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The columns a parse of the written rows counts: the cells of the widest row, with the marks `$spans` adds.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\SpanMarks|null $spans
     */
    public function writtenWidth(Node $node, string $path, ?SpanMarks $spans): int
    {
        $width = 0;
        foreach ($this->read->childList($node) as $g => $group) {
            if ($group instanceof Comment) {
                continue;
            }
            foreach ($this->read->childList($group) as $r => $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $cells = $spans?->rows[$path . '/children/' . $g . '/children/' . $r]
                    ?? $this->read->childList($row);
                $width = max($width, count($cells));
            }
        }

        return $width;
    }
}
