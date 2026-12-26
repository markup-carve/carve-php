<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * The fields that the reports of a write name in the rows of its tables. The rows keep their content without them.
 *
 * @internal
 */
final class LostPlaces
{
    /**
     * The fields that no other field of their node depends on and that hold no content or span of the row.
     *
     * @var array<string>
     */
    private const LOOSE = ['attrs', 'lang', 'dir', 'align', 'scope', 'alt', 'title', 'metadata'];

    /**
     * The lost fields in the content of a cell, by the path of the cell.
     *
     * @var array<string, array<string, array<string, true>>>
     */
    private array $contents = [];

    /**
     * The lost fields of a row or a cell itself, by its path.
     *
     * @var array<string, array<string, true>>
     */
    private array $own = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, \MarkupCarve\Carve\Ast\Node\Table> $tables The tables by path.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    public function __construct(private readonly NodeRead $read, private readonly array $tables, array $entries)
    {
        foreach ($entries as $entry) {
            if ($entry->code->value === 'field-unspellable') {
                $this->place($entry);
            }
        }
    }

    /**
     * The lost fields in the content of the cell at `$path` of the supplied tree, null for none.
     */
    public function in(string $path): ?LostFields
    {
        return isset($this->contents[$path]) ? new LostFields($this->read, $this->contents[$path]) : null;
    }

    /**
     * The row at `$path` of the supplied tree as its source can hold its own fields and those of its cells.
     */
    public function bare(TableRow $row, string $path): TableRow
    {
        if ($this->own === []) {
            return $row;
        }
        $cells = $this->read->childList($row);
        foreach ($cells as $at => $cell) {
            $cells[$at] = $this->spelled($cell, $this->own[$path . '/children/' . $at] ?? []);
        }
        $row = $cells === $this->read->childList($row) ? $row : $this->read->withChildren($row, $cells);

        return $this->spelled($row, $this->own[$path] ?? []);
    }

    /**
     * `$node` without its lost fields, but with the attributes that its source still reads as.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param array<string, true> $lost
     *
     * @return T
     */
    private function spelled(Node $node, array $lost): Node
    {
        $attrs = isset($lost['attrs']) ? $node->attrs ?? null : null;
        if (!$attrs instanceof Attributes) {
            return $this->read->emptied($node, $lost);
        }
        unset($lost['attrs']);

        return $this->read->with($this->read->emptied($node, $lost), ['attrs' => $this->attributes($attrs)]);
    }

    /**
     * `$attrs` as an attribute block on one line reads, null for none.
     */
    private function attributes(Attributes $attrs): ?Attributes
    {
        $classes = preg_split('/[ \t\n]+/', implode(' ', $attrs->classes ?? []), -1, PREG_SPLIT_NO_EMPTY) ?: null;
        $id = $attrs->id === null ? null : str_replace("\n", ' ', $attrs->id);
        $pairs = [];
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            if (BraceBlock::isKey($key)) {
                $pairs[] = [$key, str_replace("\n", ' ', $value)];
            }
        }

        return $id === null && $classes === null && $pairs === [] ? null : new Attributes($id, $classes, $pairs ?: null);
    }

    private function place(Diagnostic $entry): void
    {
        $path = (string)$entry->path;
        $at = $path;
        while ($at !== '' && !isset($this->tables[$at])) {
            $at = substr($at, 0, (int)strrpos($at, '/'));
        }
        if ($at === '') {
            return;
        }
        [$owner, $place, $field, $cell] = $this->owner($this->tables[$at], $at, substr($path, strlen($at) + 1));
        if (!in_array($field, self::LOOSE, true)) {
            return;
        }
        if ($cell !== null && $owner !== $cell[0]) {
            $this->contents[$cell[1]][$owner->type()->value][$field] = true;
        } elseif ($cell !== null || $owner instanceof TableRow) {
            $this->own[$place][$field] = true;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param string $path The path of the table.
     * @param string $steps The path in it.
     *
     * @return array{\MarkupCarve\Carve\Ast\Node, string, string, array{\MarkupCarve\Carve\Ast\Node, string}|null} The last
     *   node on the way with its path, the field of it that the way goes on to, and the outermost cell with its path.
     */
    private function owner(Table $table, string $path, string $steps): array
    {
        $value = $table;
        $owner = $table;
        $place = $path;
        $field = '';
        $cell = null;
        foreach (explode('/', $steps) as $step) {
            $field = $value instanceof Node ? $step : $field;
            $path .= '/' . $step;
            $value = $value === null ? null : $this->read->step($value, $step);
            if ($value instanceof Node) {
                [$owner, $place, $field] = [$value, $path, ''];
                $cell ??= $value instanceof TableCell ? [$value, $path] : null;
            }
        }

        return [$owner, $place, $field, $cell];
    }
}
