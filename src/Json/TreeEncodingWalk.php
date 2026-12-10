<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use stdClass;
use function count;
use function is_array;
use function is_string;
use function ord;
use function strlen;

/**
 * Work split from the engine class without changing its call contract.
 *
 * @internal
 */
trait TreeEncodingWalk
{
/**
 * @param \MarkupCarve\Carve\Node $node
 * @param bool $positions
 *
 * @return array<string, mixed>
 */
    private function node(Node $node, bool $positions): array
    {
        $this->checkViewOrigin($node);
        if ($positions && $this->compactEmptyCells && $this->emptyTableCell($node)) {
            if ($this->release) {
                $node->children = [];
            }

            return self::EMPTY_TABLE_CELL_FOR_LINT;
        }
        // Resolve nested nodes in document order while keeping the wire's field order.
        $title = isset($node->f['title']) ? $this->value($node->f['title'], $positions) : null;
        $children = $this->encodedChildren($node, $positions);
        $out = ['type' => $this->kinds ? $node->kind ?? NodeType::from($node->type) : $node->type];
        foreach ($node->f as $key => $value) {
            // Most fields are strings, which go to the wire as they are.
            if (is_string($value) && !isset(self::WALKED_STRINGS[$key])) {
                $out[$key] = $value;

                continue;
            }
            if ($this->omitted($node, $key, $value)) {
                continue;
            }
            $out[$key] = $key === 'title' ? $title : $this->value($value, $positions);
        }
        if ($children !== null) {
            $out['children'] = $children;
        }
        $this->addPosition($node, $out, $positions);

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, mixed> $out
     * @param bool $positions
     */
    private function addPosition(Node $node, array &$out, bool $positions): void
    {
        if ($positions && $node->start >= 0 && $node->type !== 'document' && $this->packs($node)) {
            $out['pos'] = $node->start << 32 | $node->end;
        } elseif ($positions && $node->start >= 0 && $node->type !== 'document') {
            $file = $this->renderView && is_string($node->layout['lineFile'] ?? null)
                ? $node->layout['lineFile'] : ($node->file ?? '');
            if ($file !== $this->currentFile && isset($this->sources[$file])) {
                $this->setSource($file);
            }
            $out['pos'] = $this->pos($node->start, $node->end);
            if ($file !== '') {
                $out['pos']['file'] = $file;
            }
        } elseif (!$positions) {
            $this->treePos($node, $out);
        }
    }

    private function checkViewOrigin(Node $node): void
    {
        if (!$this->renderView && isset($node->f['origin'])) {
            throw new CarveTreeError(
                self::originPath($this->root, $node),
                TreeErrorReason::UnknownField,
                'render-view origin is not an interchange field',
            );
        }
    }

    private static function originPath(?Node $root, Node $target): string
    {
        if ($root === null) {
            return '/origin';
        }
        $pending = [[$root, '']];
        while ($pending !== []) {
            [$node, $path] = array_pop($pending);
            if ($node === $target) {
                return $path . '/origin';
            }
            self::collectPaths($node->children, $path . '/children', $pending);
            foreach ($node->f as $key => $value) {
                self::collectPaths($value, $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key), $pending);
            }
        }

        return '/origin';
    }

    /**
     * Adds the paths of any nested node values to the exceptional origin search.
     *
     * @param mixed $value
     * @param string $path
     * @param list<array{\MarkupCarve\Carve\Node, string}> $pending
     */
    private static function collectPaths(mixed $value, string $path, array &$pending): void
    {
        if ($value instanceof Node) {
            $pending[] = [$value, $path];
        } elseif (is_array($value)) {
            foreach ($value as $key => $item) {
                self::collectPaths($item, $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key), $pending);
            }
        }
    }

    /**
     * @param array<string, mixed> $origin
     *
     * @return array<string, mixed>
     */
    private function renderOrigin(array $origin): array
    {
        $use = $origin['use'] ?? null;
        $position = null;
        if ($use instanceof Node) {
            $position = TreeDecoder::position($use);
            if ($position === null && $use->start >= 0) {
                $file = $use->file ?? '';
                if ($file !== $this->currentFile && isset($this->sources[$file])) {
                    $this->setSource($file);
                }
                $position = $this->pos($use->start, $use->end);
                if ($file !== '') {
                    $position['file'] = $file;
                }
            }
        }
        $out = ['kind' => 'snippet', 'name' => $origin['name'], 'use' => $position];
        if (isset($origin['parent']) && is_array($origin['parent']) && is_string($origin['parent']['name'] ?? null)) {
            $out['parent'] = $this->renderOrigin($origin['parent']);
        }

        return $out;
    }

    /**
     * Whether a field stays off the wire: an omitted expansion, a null, empty attributes or an empty `OMIT_EMPTY` value.
     */
    private function omitted(Node $node, string $key, mixed $value): bool
    {
        if (
            $this->omitsExpansion($node, $key)
            || $value === null
            || $value instanceof Attrs && $value->id === null && $value->classes === [] && $value->pairs === []
        ) {
            return true;
        }

        return isset(self::OMIT_EMPTY[$key]) && ($value === [] || $value instanceof stdClass && get_object_vars($value) === []);
    }

    private function packs(Node $node): bool
    {
        return $this->packedPos && ($node->file ?? '') === '';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, mixed> $out
     */
    private function treePos(Node $node, array &$out): void
    {
        $pos = TreeDecoder::position($node);
        if ($pos === null) {
            return;
        }
        if ($this->omitPackedPos && $node->treePos !== '') {
            $posJson = '';
            self::canonicalJson($pos, $posJson);
            $this->omittedPosBytes += strlen(',"pos":' . $posJson);

            return;
        }
        $out['pos'] = $pos;
    }

    /**
     * @return array<array<string, mixed>>|null
     */
    private function encodedChildren(Node $node, bool $positions): ?array
    {
        if ($node->children === null) {
            return null;
        }
        $children = [];
        if ($this->release) {
            $kids = array_reverse($node->children);
            $node->children = [];
            while (($child = array_pop($kids)) !== null) {
                $children[] = $this->node($child, $positions);
            }
        } else {
            foreach ($node->children as $child) {
                $children[] = $this->node($child, $positions);
            }
        }

        return $children;
    }

    private function omitsExpansion(Node $node, string $key): bool
    {
        if ($key !== 'expansion' || $node->type !== 'abbreviation') {
            return false;
        }
        $id = spl_object_id($node);
        $index = $this->abbreviationExpansionIndexes[$id] ?? 0;
        $this->abbreviationExpansionIndexes[$id] = $index + 1;

        return $this->omittedAbbreviationExpansions[$id][$index] ?? false;
    }

    private function emptyTableCell(Node $node): bool
    {
        if ($node->type !== 'table_cell' || $node->start !== $node->end || $node->f !== ['header' => false]) {
            return false;
        }
        $children = $node->children;

        return count($children ?? []) === 1 && $children[0]->type === 'cell_paragraph'
            && $children[0]->children === [] && $children[0]->f === [];
    }

    private function setSource(string $file): void
    {
        $this->currentFile = $file;
        $this->s = $this->sources[$file];
        $this->bom = str_starts_with($this->s, "\u{FEFF}") ? 3 : 0;
        $cached = $this->lineStartsByFile[$file] ?? null;
        if ($cached !== null && $cached[0] === $this->s) {
            $this->lineStarts = $cached[1];
        } else {
            $this->lineStarts = [0];
            $pos = 0;
            while (($nl = strpos($this->s, "\n", $pos)) !== false) {
                $this->lineStarts[] = $nl + 1;
                $pos = $nl + 1;
            }
            $this->lineStartsByFile[$file] = [$this->s, $this->lineStarts];
        }
        $this->cacheLine = -1;
        $this->checkpoints = [];
        $this->lastPos = null;
    }

    /**
     * @param mixed $value
     * @param bool $positions
     *
     * @return mixed
     */
    private function value(mixed $value, bool $positions): mixed
    {
        if ($value instanceof Node) {
            return $this->node($value, $positions);
        }
        if ($value instanceof Attrs) {
            $a = [];
            if ($value->id !== null) {
                $a['id'] = $value->id;
            }
            if ($value->classes !== []) {
                $a['classes'] = $value->classes;
            }
            if ($value->pairs !== []) {
                $a['keyValues'] = $value->pairs;
            }

            return $a;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->value($v, $positions);
            }

            return $out;
        }

        return $value;
    }

    /**
     * @param int $start
     * @param int $end
     *
     * @return array<string, int>
     */
    private function pos(int $start, int $end): array
    {
        if ($this->lastPos !== null && $this->lastPos[0] === $start && $this->lastPos[1] === $end) {
            return $this->lastPos[2];
        }
        [$sl, $sc] = $this->lineColumn($start);
        [$el, $ec] = $this->lineColumn($end);
        $pos = [
            'startLine' => $sl,
            'endLine' => $el,
            'startColumn' => $sc,
            'endColumn' => $ec,
            'startOffset' => $start,
            'endOffset' => $end,
        ];
        $this->lastPos = [$start, $end, $pos];

        return $pos;
    }

    /**
     * @param int $offset
     *
     * @return array{0: int, 1: int}
     */
    private function lineColumn(int $offset): array
    {
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $lineStart = $this->lineStarts[$lo];
        // C2-B-165: the byte-order mark is no code point of line 1.
        if ($lo === 0 && $this->bom > 0 && $offset >= $this->bom) {
            $lineStart = $this->bom;
        }
        // Columns are counted incrementally along a line, and an offset behind the last one is counted from a checkpoint,
        // so a long line costs linear time in total.
        if ($this->cacheLine === $lo && $offset >= $this->cacheOffset) {
            $col = $this->cacheCol + mb_strlen(substr($this->s, $this->cacheOffset, $offset - $this->cacheOffset), 'UTF-8');
        } elseif ($offset <= $lineStart) {
            $col = 0;
        } else {
            [$from, $base] = $this->checkpoint($lo, $lineStart, $offset);
            $col = $base + mb_strlen(substr($this->s, $from, $offset - $from), 'UTF-8');
        }
        $this->cacheLine = $lo;
        $this->cacheOffset = max($offset, $lineStart);
        $this->cacheCol = $col;

        return [$lo + 1, $col + 1];
    }

    /**
     * The last checkpoint of a line at or before `$offset`, made forward as needed.
     *
     * @param int $line
     * @param int $lineStart
     * @param int $offset
     *
     * @return array{0: int, 1: int}
     */
    private function checkpoint(int $line, int $lineStart, int $offset): array
    {
        $this->checkpoints[$line] ??= [[$lineStart, 0]];
        $points = &$this->checkpoints[$line];
        $want = intdiv($offset - $lineStart, self::CHECKPOINT);
        for ($k = count($points); $k <= $want; $k++) {
            [$from, $col] = $points[$k - 1];
            $at = $lineStart + $k * self::CHECKPOINT;
            // A checkpoint stands at the start of a code point, so the counts on both sides add up. A sequence has at most
            // three continuation bytes: behind a longer run the byte is a code point of its own.
            for ($back = 0; $back < 3 && $at - $back > $from && self::continuation($this->s, $at - $back); $back++) {
            }
            if (!self::continuation($this->s, $at - $back)) {
                $at -= $back;
            }
            $points[] = [$at, $col + mb_strlen(substr($this->s, $from, $at - $from), 'UTF-8')];
        }

        return $points[$want];
    }

    private static function continuation(string $s, int $at): bool
    {
        return (ord($s[$at] ?? "\0") & 0xC0) === 0x80;
    }
}
