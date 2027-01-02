<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use MarkupCarve\Carve\Ast\NodeType;
use function in_array;
use function strlen;

/**
 * The checks of C2-L-058 on a typed record: the encoding (C2-L-056), the paths, counts and ranges (C2-L-010,
 * C2-L-012), the entry order (C2-L-011), and on an entry whose node type defines them the wraps (C2-L-020) and the
 * raw runs (C2-L-027). An entry whose path names no node of the tree gets no fact check (C2-L-058).
 *
 * @internal
 */
final class LayoutCheck
{
    /**
     * The pattern of a base64 `source` in `data/layout-schema.json` (C2-L-056).
     *
     * @var string
     */
    private const BASE64 = '~^(?:[A-Za-z0-9+/]{4})*+(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$~D';

    /**
     * The node types with `openerRaw` and `closerRaw` (C2-L-027, the table of block runs).
     *
     * @var array<string, true>
     */
    private const RAW_OWNERS = [
        'code_block' => true,
        'div' => true,
        'admonition' => true,
        'directive' => true,
        'line_block' => true,
        'block_quote' => true,
        'comment' => true,
        'raw_block' => true,
        'frontmatter' => true,
    ];

    private SlotOrder $order;

    public function __construct(private ?DeclaredSlots $tree)
    {
        $this->order = new SlotOrder($tree);
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    public function check(Layout $layout): Layout
    {
        $length = $this->inputLength($layout);
        $previous = null;
        foreach ($layout->nodes as $index => $entry) {
            $at = '/nodes/' . $index;
            $segments = explode('/', $entry->path);
            $this->entry($entry, $segments, $at, $length);
            if ($previous !== null && !$this->order->follows($segments, $previous)) {
                throw new CarveLayoutError(
                    $at . '/path',
                    LayoutErrorReason::EntryOrder,
                    $segments === $previous ? 'duplicate path' : 'not in document order',
                );
            }
            $previous = $segments;
        }

        return $layout;
    }

    /**
     * C2-L-012, C2-L-056: the byte length of the input; null for a sidecar without its source.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function inputLength(Layout $layout): ?int
    {
        if ($layout->source === null || $layout->encoding !== LayoutEncoding::Base64) {
            return $layout->source === null ? null : strlen($layout->source);
        }
        $bytes = preg_match(self::BASE64, $layout->source) === 1 ? $layout->bytes() : null;
        if ($bytes === null) {
            throw new CarveLayoutError('/source', LayoutErrorReason::InvalidEncoding, 'not base64');
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            throw new CarveLayoutError('/encoding', LayoutErrorReason::InvalidEncoding, 'base64 of well-formed UTF-8');
        }

        return strlen($bytes);
    }

    /**
     * @param \MarkupCarve\Carve\Layout\LayoutNode $entry
     * @param array<string> $segments The entry path split at its slashes.
     * @param string $at
     * @param int|null $length
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function entry(LayoutNode $entry, array $segments, string $at, ?int $length): void
    {
        $this->pointer($entry->path, $at . '/path');
        // C2-L-011: the nodes in a fallback have no entry.
        if (in_array('fallback', $segments, true)) {
            throw new CarveLayoutError($at . '/path', LayoutErrorReason::InvalidRecord, 'an entry in a fallback');
        }
        $this->counts($entry, $at);
        if ($entry->startOffset !== null && $entry->endOffset !== null && $entry->startOffset > $entry->endOffset) {
            throw new CarveLayoutError($at . '/startOffset', LayoutErrorReason::InvalidRange, 'behind endOffset');
        }
        if ($length !== null && $entry->endOffset !== null && $entry->endOffset > $length) {
            throw new CarveLayoutError($at . '/endOffset', LayoutErrorReason::InvalidRange, 'past the end of the source');
        }
        // The node type is looked up only for an entry that carries a fact it decides.
        $raw = $entry->openerRaw !== null || $entry->closerRaw !== null;
        if (!$raw && $entry->wraps === null) {
            return;
        }
        $type = $this->tree?->nodeType($entry->path);
        if ($type === null) {
            return;
        }
        if ($raw && isset(self::RAW_OWNERS[$type->value])) {
            $this->raw($entry, $at);
        }
        if ($type === NodeType::TableCell && $entry->wraps !== null) {
            $this->wraps($entry, $at, $length !== null && $length > 0);
        }
    }

    /**
     * The schema minimum of every count (`data/layout-schema.json`).
     */
    private function counts(LayoutNode $entry, string $at): void
    {
        $least = min(
            $entry->startOffset ?? 0,
            $entry->endOffset ?? 0,
            $entry->markerColumn ?? 0,
            $entry->contentColumn ?? 0,
            $entry->blankLinesBefore ?? 0,
            $entry->blankLinesAfter ?? 0,
            $entry->continuationLines ?? 0,
            $entry->headerRows ?? 0,
        );
        if ($least < 0) {
            $this->negative($entry, $at);
        }
        foreach ($entry->wraps ?? [] as $index => $wrap) {
            $this->wrapCounts($wrap, $at . '/wraps/' . $index);
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function negative(LayoutNode $entry, string $at): void
    {
        $counts = [
            'startOffset' => $entry->startOffset,
            'endOffset' => $entry->endOffset,
            'markerColumn' => $entry->markerColumn,
            'contentColumn' => $entry->contentColumn,
            'blankLinesBefore' => $entry->blankLinesBefore,
            'blankLinesAfter' => $entry->blankLinesAfter,
            'continuationLines' => $entry->continuationLines,
            'headerRows' => $entry->headerRows,
        ];
        foreach ($counts as $key => $count) {
            if ($count !== null && $count < 0) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'negative');
            }
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function wrapCounts(LayoutWrap $wrap, string $where): void
    {
        $this->pointer($wrap->path, $where . '/path');
        $least = [
            'line' => [$wrap->line, 1],
            'offset' => [$wrap->offset, 0],
            'row' => [$wrap->row ?? 0, 0],
            'col' => [$wrap->col ?? 0, 0],
        ];
        foreach ($least as $key => [$value, $minimum]) {
            if ($value < $minimum) {
                throw new CarveLayoutError($where . '/' . $key, LayoutErrorReason::InvalidRecord, 'below ' . $minimum);
            }
        }
    }

    /**
     * C2-L-027: the two runs come as a pair, and the opener is never empty.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function raw(LayoutNode $entry, string $at): void
    {
        if (($entry->openerRaw === null) !== ($entry->closerRaw === null)) {
            throw new CarveLayoutError($at, LayoutErrorReason::UnpairedRaw, 'openerRaw and closerRaw come as a pair');
        }
        if ($entry->openerRaw === '') {
            throw new CarveLayoutError($at . '/openerRaw', LayoutErrorReason::UnpairedRaw, 'empty');
        }
    }

    /**
     * C2-L-020, C2-L-048: sorted by line, then row, then col; an offset inside the cell's span. The path names the
     * field of the later wrap that breaks the order.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function wraps(LayoutNode $entry, string $at, bool $hasSource): void
    {
        $span = $hasSource && $entry->startOffset !== null && $entry->endOffset !== null ? $entry->endOffset - $entry->startOffset : null;
        $last = null;
        foreach ($entry->wraps ?? [] as $index => $wrap) {
            $where = $at . '/wraps/' . $index;
            $key = [$wrap->line, $wrap->row ?? 0, $wrap->col ?? 0];
            if ($last !== null && $key < $last) {
                $field = $key[0] < $last[0] ? 'line' : ($key[1] < $last[1] ? 'row' : 'col');

                throw new CarveLayoutError($where . '/' . $field, LayoutErrorReason::InvalidWraps, 'not sorted by ' . $field);
            }
            $last = $key;
            if ($span !== null && $wrap->offset > $span) {
                throw new CarveLayoutError($where . '/offset', LayoutErrorReason::InvalidRange, 'past the span of its cell');
            }
        }
    }

    /**
     * C2-L-010: the empty string, or parts that each start with a slash, where a tilde stands before 0 or 1.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function pointer(string $path, string $at): void
    {
        if ($path !== '' && ($path[0] !== '/' || (str_contains($path, '~') && preg_match('/~(?![01])/', $path) === 1))) {
            throw new CarveLayoutError($at, LayoutErrorReason::InvalidRecord, 'not a JSON Pointer');
        }
    }
}
