<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use stdClass;
use function is_array;
use function is_bool;
use function is_string;

/**
 * The fields of a layout record given as JSON, as `data/layout-schema.json` allows them: the six root fields,
 * the fields of an entry and of a wrap, `version` (C2-L-008) and the values `LayoutDecoder` does not type itself.
 * `LayoutDecoder` types the other values and `LayoutCheck` checks them.
 *
 * @internal
 */
final class LayoutShape
{
    /**
     * @var array<string, true>
     */
    private const ROOT = ['version' => true, 'encoding' => true, 'source' => true, 'lineEndings' => true, 'bom' => true, 'nodes' => true];

    /**
     * The fields of a node entry (C2-L-009); true for a boolean, which `LayoutDecoder` leaves untyped.
     *
     * @var array<string, bool>
     */
    private const ENTRY = [
        'path' => false,
        'startOffset' => false,
        'endOffset' => false,
        'markerRaw' => false,
        'openerRaw' => false,
        'closerRaw' => false,
        'metadataSeparatorRaw' => false,
        'rawRef' => false,
        'markerColumn' => false,
        'contentColumn' => false,
        'blankLinesBefore' => false,
        'blankLinesAfter' => false,
        'continuationLines' => false,
        'bare' => true,
        'fenced' => true,
        'hardBreakOpener' => true,
        'headerRows' => false,
        'sourceFormat' => false,
        'continuationStyle' => false,
        'attachment' => false,
        'wraps' => false,
        'optionSpelling' => false,
    ];

    /**
     * @var array<string, true>
     */
    private const WRAP = ['line' => true, 'path' => true, 'offset' => true, 'row' => true, 'col' => true];

    /**
     * @var array<string>
     */
    private const REQUIRED_ENTRY = ['path', 'startOffset', 'endOffset'];

    /**
     * @var array<string>
     */
    private const REQUIRED_WRAP = ['line', 'path', 'offset'];

    /**
     * @param \stdClass $root The record decoded to objects.
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    public function check(stdClass $root): void
    {
        $this->fields($root, self::ROOT, array_keys(self::ROOT), '');
        if ($root->version !== Layout::VERSION) {
            throw new CarveLayoutError('/version', LayoutErrorReason::UnsupportedVersion, 'unsupported layout version');
        }
        if (!is_bool($root->bom)) {
            throw new CarveLayoutError('/bom', LayoutErrorReason::InvalidRecord, 'not a boolean');
        }
        foreach (['encoding', 'source', 'lineEndings'] as $key) {
            if (!is_string($root->{$key})) {
                throw new CarveLayoutError('/' . $key, LayoutErrorReason::InvalidRecord, 'not a string');
            }
        }
        if (!is_array($root->nodes)) {
            throw new CarveLayoutError('/nodes', LayoutErrorReason::InvalidRecord, 'not a list');
        }
        foreach ($root->nodes as $index => $entry) {
            if (!$entry instanceof stdClass) {
                throw new CarveLayoutError('/nodes/' . $index, LayoutErrorReason::InvalidRecord, 'not an object');
            }
            $this->entry($entry, '/nodes/' . $index);
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function entry(stdClass $entry, string $at): void
    {
        $this->fields($entry, self::ENTRY, self::REQUIRED_ENTRY, $at);
        foreach (get_object_vars($entry) as $key => $fact) {
            if (self::ENTRY[$key] ? !is_bool($fact) : $fact === null) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'wrong type');
            }
        }
        // An empty JSON list would decode to the same array as an empty object.
        if (property_exists($entry, 'optionSpelling') && !$entry->optionSpelling instanceof stdClass) {
            throw new CarveLayoutError($at . '/optionSpelling', LayoutErrorReason::InvalidRecord, 'not an object');
        }
        if (!is_array($entry->wraps ?? null)) {
            return;
        }
        foreach ($entry->wraps as $index => $wrap) {
            if ($wrap instanceof stdClass) {
                $this->wrap($wrap, $at . '/wraps/' . $index);
            }
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function wrap(stdClass $wrap, string $at): void
    {
        $this->fields($wrap, self::WRAP, self::REQUIRED_WRAP, $at);
        foreach (get_object_vars($wrap) as $key => $value) {
            if ($value === null) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'null');
            }
        }
    }

    /**
     * @param \stdClass $fields
     * @param array<string, bool> $known
     * @param array<string> $required
     * @param string $at
     *
     * @throws \MarkupCarve\Carve\Layout\CarveLayoutError
     */
    private function fields(stdClass $fields, array $known, array $required, string $at): void
    {
        foreach ($required as $key) {
            if (!property_exists($fields, $key)) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'missing');
            }
        }
        foreach (get_object_vars($fields) as $key => $unused) {
            if (!isset($known[$key])) {
                throw new CarveLayoutError($at . '/' . $key, LayoutErrorReason::InvalidRecord, 'not a field');
            }
        }
    }
}
