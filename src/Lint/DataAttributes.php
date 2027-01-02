<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;
use stdClass;

/**
 * The attribute records of the lint model (C2-W-148): each part of an attribute block that a node took, with the facts
 * of its owner (`attribute_fields`, `attribute_owner_fields`). Ported from carve-js `lint/data-attributes.ts`.
 *
 * @internal
 */
final class DataAttributes
{
    /**
     * @var array<string, true>
     */
    private const MARKER_OWNERS = ['list_item' => true, 'table_cell' => true];

    /**
     * @var array<string, true>
     */
    private const SPAN_KEYS = ['abbr' => true, 'time' => true, 'kbd' => true];

    /**
     * @var list<\stdClass> The parts read for the current owner.
     */
    private array $parts = [];

    private function __construct(private string $source)
    {
    }

    /**
     * The records of the nodes that carry `attrs` and of every table, in source order within each owner.
     *
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return list<\stdClass>
     */
    public static function records(Context $c): array
    {
        $reader = new self($c->source);
        $semantic = null;
        $out = [];
        foreach ($c->attributed as [$node, $path, $parent, $pos]) {
            $start = $pos->startOffset;
            $end = $pos->endOffset;
            $reader->parts = [];
            $opener = $start;
            $parentType = $c->nodeTypes[$parent] ?? 'document';
            $type = $node->type()->value;
            if (isset(DataModel::INLINE_PARENTS[$parentType]) || preg_match('~/title/\d+$~', $path) === 1) {
                $reader->inlineParts($node, $start, $end);
            } elseif (isset(self::MARKER_OWNERS[$type])) {
                $reader->markerParts($start, $end, $type === 'table_cell');
            } else {
                $opener = $reader->lineParts($pos, $start, $path, $c);
            }
            if ($reader->parts === []) {
                continue;
            }
            $semantic ??= $c->semanticKeys();
            $owner = self::owner($node, $path, $c, $start, $end, $opener);
            self::finish($reader->parts, $owner, $node, $semantic, $path);
            array_push($out, ...$reader->parts);
        }

        return $out;
    }

    /**
     * C2-I-036: the run of glued blocks that ends at the end of an inline node; it starts behind the node's content.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $end
     * @param int $start
     */
    private function inlineParts(Node $node, int $start, int $end): void
    {
        if ($end <= $start || ($this->source[$end - 1] ?? '') !== '}') {
            return;
        }
        $children = Support::kids($node);
        $last = $children === [] ? null : $children[count($children) - 1];
        $lastEnd = $last === null ? 0 : Support::bounds($last)[1] ?? 0;
        $from = max($start + 1, $lastEnd);
        for ($at = strpos($this->source, '{', $from); $at !== false && $at < $end; $at = strpos($this->source, '{', $at + 1)) {
            if ($this->run($at, $end, false) === $end) {
                return;
            }
            $this->parts = [];
        }
    }

    /**
     * C2-B-101, C2-B-171: the run of glued blocks that abuts the marker of an item or a cell.
     */
    private function markerParts(int $start, int $end, bool $cell): void
    {
        $at = $start;
        if ($cell) {
            $at += ($this->source[$at] ?? '') === '|' ? 1 : 0;
            $at += ($this->source[$at] ?? '') === '=' ? 1 : 0;
        } else {
            while ($at < $end && $this->source[$at] !== '{' && ord($this->source[$at]) > 32) {
                $at++;
            }
        }
        if (($this->source[$at] ?? '') === '{') {
            $this->run($at, $end, $cell);
        }
    }

    /**
     * C2-B-090, C2-B-091, C2-B-102: the attribute lines at the start of a block, read behind the prefixes of its
     * quotes. Returns where the block's own text starts.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Position $pos
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param string $path
     * @param int $start
     */
    private function lineParts(Position $pos, int $start, string $path, Context $c): int
    {
        $from = $start;
        $marks = null;
        for ($number = $pos->startLine; $number <= $pos->endLine; $number++) {
            $line = $c->lines[$number - 1] ?? null;
            if ($line === null) {
                break;
            }
            if ($number > $pos->startLine) {
                $marks ??= self::quoteDepth($path, $c);
                $from = self::quotedStart($line, $marks);
            }
            if (substr($this->source, $from, 2) === '%%' && ($this->source[$from + 2] ?? '') !== '%') {
                continue;
            }
            if (($this->source[$from] ?? '') !== '{') {
                $this->openerParts($from, $line->end);

                return $from;
            }
            $end = $line->end;
            while ($end > $from && ($this->source[$end - 1] === ' ' || $this->source[$end - 1] === "\t")) {
                $end--;
            }
            $kept = count($this->parts);
            if ($this->run($from, $end, false) !== $end) {
                array_splice($this->parts, $kept);

                return $from;
            }
        }

        return $start;
    }

    private static function quoteDepth(string $path, Context $c): int
    {
        $depth = 0;
        while ($path !== '') {
            $at = strrpos($path, '/children/');
            $path = $at === false ? '' : substr($path, 0, $at);
            if (($c->nodeTypes[$path] ?? '') === 'block_quote') {
                $depth++;
            }
        }

        return $depth;
    }

    /**
     * The start of a line behind its indent and up to `$marks` quote marks, each with the blanks behind it.
     */
    private static function quotedStart(Line $line, int $marks): int
    {
        $text = $line->text;
        $length = strlen($text);
        $at = strspn($text, " \t");
        while ($marks-- > 0 && ($text[$at] ?? '') === '>' && (($text[$at + 1] ?? '') === ' ' || $at + 1 === $length)) {
            $at = min($at + 2, $length);
            $at += strspn($text, " \t", $at);
        }

        return $line->start + $at;
    }

    /**
     * The run of glued valid blocks at `$from`, its parts taken; in a cell prefix the first block may open with
     * alignment marks (C2-B-182). Returns where the run ends.
     */
    private function run(int $from, int $end, bool $cell): int
    {
        $at = $from;
        while (($this->source[$at] ?? '') === '{') {
            $stop = $this->blockEnd($at, $end);
            if ($stop < 0) {
                return $at;
            }
            $marks = $cell && $at === $from ? $this->cellMarks($at) : 0;
            $kept = count($this->parts);
            $behind = $at + 1 + $marks;
            $marksOnly = $marks > 0 && $behind + strspn($this->source, ' ', $behind, max(0, $stop - $behind)) === $stop - 1;
            if (!$marksOnly && $this->block($at + $marks, $stop) !== $stop) {
                array_splice($this->parts, $kept);

                return $at;
            }
            $at = $stop;
        }

        return $at;
    }

    /**
     * The end of the brace block at `$at`: behind its first `}` outside a quoted value, or -1.
     */
    private function blockEnd(int $at, int $end): int
    {
        $first = $this->source[$at + 1] ?? '';
        if ($at + 1 >= $end || $first === '%' || $first === '{' || $first === '}') {
            return -1;
        }
        $quote = null;
        for ($i = $at + 1; $i < $end; $i++) {
            $char = $this->source[$i];
            if ($char === "\n") {
                return -1;
            }
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif (($char === '"' || $char === "'") && $this->source[$i - 1] === '=') {
                $quote = $char;
            } elseif ($char === '}') {
                return $i + 1;
            }
        }

        return -1;
    }

    /**
     * C2-B-182: the alignment marks at the start of the first block of a cell prefix.
     */
    private function cellMarks(int $at): int
    {
        $vertical = in_array($this->source[$at + 2] ?? '', ['^', '~', 'v'], true) ? 1 : 0;

        return match ($this->source[$at + 1] ?? '') {
            '<', '>', '~' => 1 + $vertical,
            '?' => $vertical === 1 ? 2 : 0,
            default => 0,
        };
    }

    /**
     * One block whose `{` (or last alignment mark) stands at `$at`, ending before `$end`, as `AttributeParser::read`
     * reads it, with the offsets of its parts. Returns the offset behind its `}`, or -1.
     */
    private function block(int $at, int $end): int
    {
        $s = $this->source;
        $i = $at + 1;
        $parts = 0;
        while (true) {
            $i += strspn($s, ' ', $i, max(0, $end - $i));
            if ($i >= $end) {
                return -1;
            }
            if ($s[$i] === '}') {
                break;
            }
            if ($parts > 0 && $s[$i - 1] !== ' ') {
                return -1;
            }
            $i = $this->part($i, $end);
            if ($i < 0) {
                return -1;
            }
            $parts++;
        }

        return $parts === 0 ? -1 : $i + 1;
    }

    private function part(int $i, int $end): int
    {
        $s = $this->source;
        $c = $s[$i];
        if ($c === '#' || $c === '.') {
            $n = strspn($s, Tables::ATTR_NAME_CHARS, $i + 1, $end - $i - 1);
            if ($n === 0) {
                return -1;
            }
            $this->add($c === '#' ? 'id' : 'class', '', substr($s, $i + 1, $n), $i, $i + 1 + $n, $i + 1 + $n);

            return $i + 1 + $n;
        }
        if ($c === ':') {
            return $this->language($i, $end);
        }
        if (strspn($c, Tables::ATTR_KEY_FIRST) === 0) {
            return -1;
        }
        $keyEnd = $i + 1 + strspn($s, Tables::ATTR_KEY_REST, $i + 1, $end - $i - 1);
        $key = substr($s, $i, $keyEnd - $i);
        if ($keyEnd < $end && $s[$keyEnd] === '=') {
            return $this->value($key, $i, $keyEnd, $end);
        }
        // C2-I-031: a bare key does not start with `_`.
        if ($c === '_') {
            return -1;
        }
        $this->add('key', $key, '', $i, $keyEnd, $keyEnd);

        return $keyEnd;
    }

    /**
     * C2-I-030: a language tag is empty or runs of letters and digits joined by single hyphens.
     */
    private function language(int $i, int $end): int
    {
        $s = $this->source;
        $j = $i + 1;
        while (true) {
            $n = strspn($s, Tables::ATTR_LANGUAGE_TAG_CHARS, $j, $end - $j);
            if ($n === 0) {
                if ($j !== $i + 1) {
                    return -1;
                }

                break;
            }
            $j += $n;
            if ($j >= $end || $s[$j] !== '-') {
                break;
            }
            $j++;
        }
        $this->add('lang', '', substr($s, $i + 1, $j - $i - 1), $i, $j, $j);

        return $j;
    }

    /**
     * C2-I-032, C2-I-033: the value of a key behind its `=`, quoted or not.
     */
    private function value(string $key, int $i, int $keyEnd, int $end): int
    {
        $s = $this->source;
        $from = $keyEnd + 1;
        if ($from >= $end) {
            return -1;
        }
        $value = '';
        if ($s[$from] === '"' || $s[$from] === "'") {
            $after = AttributeParser::quoted($s, $from, $end, $value);
        } else {
            $n = strcspn($s, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED, $from, $end - $from);
            $after = $n === 0 ? -1 : $from + $n;
            $value = substr($s, $from, $n);
        }
        if ($after < 0) {
            return -1;
        }
        $this->add('key', $key, $value, $i, $keyEnd, $after);

        return $after;
    }

    private function add(string $kind, string $key, string $value, int $start, int $keyEnd, int $end): void
    {
        $this->parts[] = (object)[
            'kind' => $kind,
            'key' => $key,
            'value' => $value,
            'start' => $start,
            'key_end' => $keyEnd,
            'end' => $end,
            'text' => substr($this->source, $start, $end - $start),
            'index' => count($this->parts),
            'last_key' => $kind === 'key',
            'kept' => false,
            'semantic' => false,
            'semantic_value' => false,
            'entries' => 0,
            'entry_total' => 0,
            'owner' => null,
            'path' => '',
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $opener
     * @param int $end
     * @param int $start
     * @param \MarkupCarve\Carve\Lint\Context $c
     * @param string $path
     */
    private static function owner(Node $node, string $path, Context $c, int $start, int $end, int $opener): stdClass
    {
        $type = $node->type()->value;
        $table = $node instanceof Table ? $node : null;
        [$align, $valign] = $table !== null ? self::overlaps($table) : ['', ''];

        return (object)[
            'type' => $node instanceof Comment && $node->form === CommentForm::Block ? 'comment_block' : $type,
            'start' => $start,
            'end' => $end,
            'opener_start' => $opener,
            'node' => $node,
            'format' => $table !== null ? ($c->layout->sourceFormat($path) ?? '') : '',
            'columns' => $table !== null ? count($table->columns) : 0,
            'head_rows' => $table !== null ? self::groupRows($table, TableHead::class) : 0,
            'body_rows' => $table !== null ? self::groupRows($table, TableBody::class) : 0,
            'foot_rows' => $table !== null ? self::groupRows($table, TableFoot::class) : 0,
            'align_overlap' => $align,
            'valign_overlap' => $valign,
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Table $table
     * @param class-string $group
     */
    private static function groupRows(Table $table, string $group): int
    {
        $rows = 0;
        foreach ($table->children as $child) {
            if ($child instanceof $group) {
                foreach (Support::kids($child) as $row) {
                    $rows += $row instanceof TableRow ? 1 : 0;
                }
            }
        }

        return $rows;
    }

    /**
     * Compare the last mark of a header cell in the head on each axis at the grid column where the cell starts.
     *
     * @return array{0: string, 1: string}
     */
    private static function overlaps(Table $table): array
    {
        $horizontal = [];
        $vertical = [];
        // A parsed span mark occupies its own slot. Never expand sparse body rows into a rectangular grid.
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead) {
                continue;
            }
            foreach ($group->children as $row) {
                foreach (Support::kids($row) as $at => $cell) {
                    if (!$cell instanceof TableCell || !$cell->header) {
                        continue;
                    }
                    $horizontal[$at] = $cell->align ?? $horizontal[$at] ?? null;
                    $vertical[$at] = $cell->valign ?? $vertical[$at] ?? null;
                }
            }
        }
        $align = [];
        $valign = [];
        foreach ($table->columns as $at => $column) {
            if ($column->align !== null && isset($horizontal[$at]) && $horizontal[$at] !== $column->align) {
                $align[] = $at + 1;
            } elseif ($column->valign !== null && isset($vertical[$at]) && $vertical[$at] !== $column->valign) {
                $valign[] = $at + 1;
            }
        }

        return [implode(' ', $align), implode(' ', $valign)];
    }

    /**
     * The fields a part takes from its owner and from the later parts of that owner.
     *
     * @param list<\stdClass> $parts
     * @param \stdClass $owner
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<array{0: string, 1: string|null}> $semantic
     * @param string $path
     */
    private static function finish(array $parts, stdClass $owner, Node $node, array $semantic, string $path): void
    {
        $kept = [];
        foreach (Support::keyValues($node) as [$key]) {
            $kept[$key] = true;
        }
        $span = $owner->type === NodeType::Span->value;
        $quote = $span && self::quoteOutermost($semantic, $kept);
        $count = count($parts);
        foreach ($parts as $at => $part) {
            $part->owner = $owner;
            $part->path = $path;
            if ($part->kind !== 'key') {
                continue;
            }
            $part->kept = isset($kept[$part->key]);
            foreach ($semantic as [$name, $element]) {
                if ($name === $part->key) {
                    $part->semantic = true;
                    $part->semantic_value = $element !== null || ($quote && $part->key === 'cite');

                    break;
                }
            }
            $part->entries = substr_count($part->value, ',') + 1;
            $part->entry_total = self::entryTotal($part->value);
            for ($later = $at + 1; $later < $count; $later++) {
                if ($parts[$later]->kind === 'key' && self::sameName($part->key, $parts[$later]->key, $span)) {
                    $part->last_key = false;

                    break;
                }
            }
        }
    }

    /**
     * A citation value belongs to q only when q is the outermost present semantic layer.
     *
     * @param array<array{0: string, 1: string|null}> $semantic
     * @param array<string, true> $kept
     */
    private static function quoteOutermost(array $semantic, array $kept): bool
    {
        $outer = null;
        foreach ($semantic as [$key]) {
            if (isset($kept[$key])) {
                $outer = $key;
            }
        }

        return $outer === 'q';
    }

    /**
     * C2-I-039, C2-A-035: whether two keys of one owner have the name the tree merges by.
     */
    private static function sameName(string $a, string $b, bool $span): bool
    {
        if ($a === $b) {
            return true;
        }
        $lower = strtolower($a);
        if (strlen($a) !== strlen($b) || $lower !== strtolower($b)) {
            return false;
        }

        return !$span || ($a === $lower && isset(self::SPAN_KEYS[$lower])) === ($b === $lower && isset(self::SPAN_KEYS[$lower]));
    }

    /**
     * C2-B-212: the sum of the comma-separated entries, spaces and tabs around an entry ignored, rounded up to a whole
     * number (the rows compare it only with whole numbers); 0 when an entry is no decimal number.
     */
    public static function entryTotal(string $value): int
    {
        $whole = 0;
        $fractions = [];
        foreach (explode(',', $value) as $entry) {
            if (preg_match('/^[ \t]*([0-9]+)(?:\.([0-9]+))?[ \t]*$/', $entry, $m) !== 1) {
                return 0;
            }
            $whole = self::sum($whole, $m[1]);
            $fractions[] = $m[2] ?? '';
        }
        // The fractions are added digit by digit, so the carry into the whole part is exact at any length.
        $scale = max(array_map('strlen', $fractions));
        $carry = 0;
        $fraction = false;
        for ($place = $scale - 1; $place >= 0; $place--) {
            $column = $carry;
            foreach ($fractions as $digits) {
                $column += isset($digits[$place]) ? (int)$digits[$place] : 0;
            }
            $fraction = $fraction || $column % 10 !== 0;
            $carry = intdiv($column, 10);
        }

        return self::sum(self::sum($whole, (string)$carry), $fraction ? '1' : '0');
    }

    private static function sum(int $sum, string $digits): int
    {
        $digits = ltrim($digits, '0');
        if (strlen($digits) > 18) {
            return PHP_INT_MAX;
        }
        $value = (int)$digits;

        return $sum > PHP_INT_MAX - $value ? PHP_INT_MAX : $sum + $value;
    }

    /**
     * @param int $from
     * @param int $end
     *
     * @return void
     */
    private function openerParts(int $from, int $end): void
    {
        $info = match ($this->source[$from] ?? '') {
            ':' => LineShapes::div($this->source, $from, $end),
            '`' => LineShapes::codeFence($this->source, $from, $end),
            default => null,
        };
        if ($info !== null && $info->attributesStart >= 0) {
            $this->run($info->attributesStart, $end, false);
        }
    }
}
