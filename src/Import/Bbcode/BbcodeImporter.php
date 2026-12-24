<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Import\ReferenceForms;
use MarkupCarve\Carve\Merge\JsonValue;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\OptionErrorReason;
use stdClass;

/**
 * BBCode import (C2-T-076 to C2-T-079): the reader pairs the tags, the HTML they make is read by the HTML importer.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class BbcodeImporter
{
    /**
     * BBCode is bounded forum content; a larger input is refused.
     *
     * @var int
     */
    public const MAX_INPUT_LENGTH = 262144;

    /**
     * The options a BBCode import reads; the HTML importer checks their values.
     *
     * @var array<string, true>
     */
    public const LOSS_OPTIONS = ['strictLosses' => true, 'allowLosses' => true, 'maxLosses' => true];

    /**
     * Options of the HTML importer and of the Markdown hub, which a BBCode import refuses.
     *
     * @var array<string, string>
     */
    private const REFUSED = [
        'rawHtml' => 'HTML only',
        'adapter' => 'HTML only',
        'listTable' => 'HTML only',
        'maxNodes' => 'HTML only',
        'maxDepth' => 'HTML only',
        'math' => 'Markdown or GFM only',
        'highlight' => 'Markdown or GFM only',
        'fencedDivs' => 'Markdown or GFM only',
        'attributes' => 'Markdown or GFM only',
        'inlineFootnotes' => 'Markdown or GFM only',
        'abbreviations' => 'Markdown or GFM only',
    ];

    /**
     * The findings of the BBCode reader in the running import.
     *
     * @var array<int, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $findings = [];

    private readonly JsonValue $json;

    public function __construct()
    {
        $this->json = new JsonValue();
    }

    /**
     * C2-T-076: every HTML and hub option is refused.
     *
     * @param array<int, string> $names The names of the given options.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function refuse(array $names): void
    {
        foreach (array_intersect_key(self::REFUSED, array_flip($names)) as $name => $reason) {
            throw new CarveOptionError($name, '' . $reason, OptionErrorReason::UnreadOption);
        }
    }

    /**
     * @param string $input
     * @param array<string, Json> $losses `strictLosses`, `allowLosses` and `maxLosses`; other options are ignored.
     * @param bool $checksTree Internal: as `HtmlImporter::import()`.
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    public function import(string $input, array $losses = [], bool $checksTree = true): ImportResult
    {
        $length = strlen($input);
        if ($length > self::MAX_INPUT_LENGTH) {
            throw new ImportInputError(
                ImportFormat::Bbcode,
                ImportInputReason::InputTooLong,
                'BBCode input exceeds maximum length of ' . self::MAX_INPUT_LENGTH . ' bytes (got ' . $length . ')',
            );
        }
        if (!mb_check_encoding($input, 'UTF-8')) {
            throw new ImportInputError(ImportFormat::Bbcode, ImportInputReason::InvalidEncoding, 'BBCode input is not valid UTF-8');
        }
        $reader = new BbcodeReader(str_replace(["\r\n", "\r"], "\n", $input), $input);
        $html = (new BbcodeHtml())->blocks($reader->read());
        $this->findings = $reader->diagnostics;

        try {
            return HtmlImporter::import(
                $html,
                ['rawHtml' => false] + array_intersect_key($losses, self::LOSS_OPTIONS),
                finish: $this->finish(...),
                report: $this->report(...),
                checksTree: $checksTree,
                spacedCellBreaks: true,
            );
        } catch (ImportInputError $e) {
            throw $e->withFrom(ImportFormat::Bbcode);
        }
    }

    /**
     * @param array<array<string, DecodedValue>> $children
     *
     * @return array<array<string, DecodedValue>>
     */
    private function finish(array $children): array
    {
        $nodes = HubImporter::commentEmptyBodies($children);
        foreach ($nodes as $at => $node) {
            if ($this->json->isJson($node)) {
                $nodes[$at] = $this->tightList($node);
            }
        }

        return ReferenceForms::checkedBlocks($nodes);
    }

    /**
     * The HTML is generated here; its byte positions do not locate the BBCode input.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function report(array $diagnostics): array
    {
        return array_merge($this->findings, HubImporter::withoutHtmlRanges($diagnostics, ImportFormat::Bbcode));
    }

    /**
     * BBCode has no loose list: the 0.1 importer wrote every list tight, whatever its items hold.
     *
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $node
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function tightList(stdClass|array|string|float|int|bool|null $node): stdClass|array|string|float|int|bool|null
    {
        if (!is_array($node)) {
            return $node;
        }
        if (($node['type'] ?? null) === 'list') {
            $node['spacing'] = 'tight';
        }
        if (is_array($node['children'] ?? null)) {
            foreach ($node['children'] as $at => $child) {
                $node['children'][$at] = $this->tightList($child);
            }
        }

        return $node;
    }
}
