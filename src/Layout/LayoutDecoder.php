<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use BackedEnum;
use Closure;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * Reads a layout record array, as the builders and `SidecarReader` give it, into `Layout`.
 *
 * @internal
 */
final class LayoutDecoder
{
    /**
     * @var array<string>
     */
    private const STRINGS = ['markerRaw', 'metadataSeparatorRaw', 'openerRaw', 'closerRaw', 'rawRef'];

    /**
     * @var array<string>
     */
    private const INTS = ['contentColumn', 'continuationLines', 'markerColumn', 'headerRows', 'blankLinesBefore', 'blankLinesAfter'];

    /**
     * @var array<string>
     */
    private const BOOLS = ['bare', 'fenced', 'hardBreakOpener'];

    /**
     * @var array<string>
     */
    private const OPTIONS = ['lines', 'region', 'rows', 'cols', 'shift', 'code'];

    /**
     * A record an engine caller passes as an array, read once; a `Layout` or null passes through.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|array<mixed>|null $record
     */
    public function record(Layout|array|null $record): ?Layout
    {
        return is_array($record) ? $this->layout($record) : $record;
    }

    /**
     * @param array<mixed> $record
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    public function layout(array $record): Layout
    {
        $entries = $record['nodes'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new CarveLayoutError('/nodes', LayoutErrorReason::InvalidRecord, 'not a list');
        }
        $nodes = [];
        foreach ($entries as $index => $entry) {
            if (!is_array($entry)) {
                throw new CarveLayoutError('/nodes/' . $index, LayoutErrorReason::InvalidRecord, 'not an object');
            }
            $nodes[] = $this->node($entry, '/nodes/' . $index);
        }

        return new Layout(
            $nodes,
            isset($record['encoding']) ? LayoutEncoding::tryFrom($this->string($record, 'encoding', ''))
                ?? throw new CarveLayoutError('/encoding', LayoutErrorReason::InvalidRecord, 'unknown encoding') : null,
            isset($record['source']) ? $this->string($record, 'source', '') : null,
            isset($record['lineEndings']) ? LineEndings::tryFrom($this->string($record, 'lineEndings', ''))
                ?? throw new CarveLayoutError('/lineEndings', LayoutErrorReason::InvalidRecord, 'unknown line endings') : null,
            is_bool($record['bom'] ?? null) ? $record['bom'] : null,
        );
    }

    /**
     * @param array<mixed> $entry
     * @param string $at
     */
    private function node(array $entry, string $at): LayoutNode
    {
        $strings = [];
        foreach (self::STRINGS as $key) {
            $strings[$key] = isset($entry[$key]) ? $this->string($entry, $key, $at) : null;
        }
        $ints = [];
        foreach (['startOffset', 'endOffset', ...self::INTS] as $key) {
            $ints[$key] = isset($entry[$key]) ? $this->int($entry, $key, $at) : null;
        }
        $bools = [];
        foreach (self::BOOLS as $key) {
            $bools[$key] = is_bool($entry[$key] ?? null) ? $entry[$key] : null;
        }

        return new LayoutNode(
            $this->string($entry, 'path', $at),
            $ints['startOffset'],
            $ints['endOffset'],
            wraps: isset($entry['wraps']) ? $this->wraps($entry['wraps'], $at . '/wraps') : null,
            lazyComments: isset($entry['lazyComments']) ? $this->lazyComments($entry['lazyComments'], $at . '/lazyComments') : null,
            optionSpelling: isset($entry['optionSpelling'])
                ? $this->optionSpelling($entry['optionSpelling'], $at . '/optionSpelling') : null,
            attachment: $this->enum($entry, 'attachment', $at, Attachment::tryFrom(...)),
            continuationStyle: $this->enum($entry, 'continuationStyle', $at, ContinuationStyle::tryFrom(...)),
            sourceFormat: $this->enum($entry, 'sourceFormat', $at, SourceFormat::tryFrom(...)),
            bare: $bools['bare'],
            fenced: $bools['fenced'],
            hardBreakOpener: $bools['hardBreakOpener'],
            contentColumn: $ints['contentColumn'],
            continuationLines: $ints['continuationLines'],
            markerColumn: $ints['markerColumn'],
            headerRows: $ints['headerRows'],
            blankLinesBefore: $ints['blankLinesBefore'],
            blankLinesAfter: $ints['blankLinesAfter'],
            markerRaw: $strings['markerRaw'],
            metadataSeparatorRaw: $strings['metadataSeparatorRaw'],
            openerRaw: $strings['openerRaw'],
            closerRaw: $strings['closerRaw'],
            rawRef: $strings['rawRef'],
        );
    }

    /**
     * @template TEnum of \BackedEnum
     *
     * @param array<mixed> $entry
     * @param string $key
     * @param string $at
     * @param \Closure(string): (TEnum|null) $from
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     *
     * @return TEnum|null
     */
    private function enum(array $entry, string $key, string $at, Closure $from): ?BackedEnum
    {
        if (!isset($entry[$key])) {
            return null;
        }

        return $from($this->string($entry, $key, $at)) ?? throw new CarveLayoutError(
            $at . '/' . $key,
            LayoutErrorReason::InvalidRecord,
            'unknown ' . $key,
        );
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     *
     * @return array<\MarkupCarve\Carve\Layout\LayoutWrap>
     */
    private function wraps(mixed $value, string $at): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveLayoutError($at, LayoutErrorReason::InvalidRecord, 'not a list');
        }
        $out = [];
        foreach ($value as $index => $wrap) {
            $where = $at . '/' . $index;
            if (!is_array($wrap)) {
                throw new CarveLayoutError($where, LayoutErrorReason::InvalidRecord, 'not an object');
            }
            $out[] = new LayoutWrap(
                $this->int($wrap, 'line', $where),
                $this->string($wrap, 'path', $where),
                $this->int($wrap, 'offset', $where),
                isset($wrap['row']) ? $this->int($wrap, 'row', $where) : null,
                isset($wrap['col']) ? $this->int($wrap, 'col', $where) : null,
            );
        }

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     *
     * @return array<\MarkupCarve\Carve\Layout\LazyComment>
     */
    private function lazyComments(mixed $value, string $at): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveLayoutError($at, LayoutErrorReason::InvalidRecord, 'not a list');
        }
        $out = [];
        foreach ($value as $index => $item) {
            if (!is_array($item) || !is_int($item[0] ?? null) || !is_int($item[1] ?? null) || !is_string($item[2] ?? null)) {
                throw new CarveLayoutError($at . '/' . $index, LayoutErrorReason::InvalidRecord, 'not a lazy comment');
            }
            $out[] = new LazyComment($item[0], $item[1], $item[2]);
        }

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function optionSpelling(mixed $value, string $at): OptionSpelling
    {
        if (!is_array($value)) {
            throw new CarveLayoutError($at, LayoutErrorReason::InvalidRecord, 'not an object');
        }
        $spellings = [];
        foreach ($value as $key => $spelling) {
            if (!in_array($key, self::OPTIONS, true) || !is_string($spelling)) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'not an include option spelling');
            }
            $spellings[$key] = $spelling;
        }

        return new OptionSpelling($spellings);
    }

    /**
     * @param array<mixed> $map
     * @param string $key
     * @param string $at
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function string(array $map, string $key, string $at): string
    {
        $value = $map[$key] ?? null;

        return is_string($value) ? $value : throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'not a string');
    }

    /**
     * @param array<mixed> $map
     * @param string $key
     * @param string $at
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function int(array $map, string $key, string $at): int
    {
        $value = $map[$key] ?? null;

        return is_int($value) ? $value : throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'not an integer');
    }
}
