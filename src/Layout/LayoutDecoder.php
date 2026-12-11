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
 * @phpstan-import-type ParserFact from \MarkupCarve\Carve\Layout\SourceFacts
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
     * The entry fields `LayoutNode` takes as a record spells them; `node()` converts the others.
     *
     * @var array<string, true>
     */
    private const PLAIN = [
        'path' => true,
        'startOffset' => true,
        'endOffset' => true,
        'bare' => true,
        'contentColumn' => true,
        'continuationLines' => true,
        'fenced' => true,
        'hardBreakOpener' => true,
        'markerRaw' => true,
        'markerColumn' => true,
        'metadataSeparatorRaw' => true,
        'openerRaw' => true,
        'closerRaw' => true,
        'rawRef' => true,
        'headerRows' => true,
        'blankLinesBefore' => true,
        'blankLinesAfter' => true,
    ];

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
     * `layout()` of a record a layout builder gave. An entry of plain and enum fields is passed to `LayoutNode` by name,
     * so a parse does not check each field again; any other entry is read as `layout()` reads it.
     *
     * @param array{nodes: array<int, array<string, ParserFact>>} $record
     */
    public function built(array $record): Layout
    {
        $nodes = [];
        foreach ($record['nodes'] as $index => $entry) {
            $nodes[] = $this->builtNode($entry) ?? $this->node($entry, '/nodes/' . $index);
        }

        // The header is read as `layout()` reads it; a record without entries costs no entry checks.
        return $this->layout(['nodes' => []] + $record)->withNodes($nodes);
    }

    /**
     * The entries of `$layout` as a layout builder gives them: what `built()` reads back.
     *
     * @return array<int, array<string, ParserFact>>
     */
    public function entries(Layout $layout): array
    {
        $entries = [];
        foreach ($layout->nodes as $node) {
            $entries[] = $node->jsonSerialize();
        }

        return $entries;
    }

    /**
     * @param array<string, ParserFact> $entry
     */
    private function builtNode(array $entry): ?LayoutNode
    {
        foreach (array_diff_key($entry, self::PLAIN) as $key => $value) {
            $enum = is_string($value) ? match ($key) {
                'attachment' => Attachment::tryFrom($value),
                'continuationStyle' => ContinuationStyle::tryFrom($value),
                'sourceFormat' => SourceFormat::tryFrom($value),
                default => null,
            } : null;
            if ($enum === null) {
                return null;
            }
            $entry[$key] = $enum;
        }

        // @phpstan-ignore argument.type (each field now has the type of the parameter of the same name)
        return new LayoutNode(...$entry);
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
