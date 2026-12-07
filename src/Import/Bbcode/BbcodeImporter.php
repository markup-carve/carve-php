<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HubImporter;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Import\ReferenceForms;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;

/**
 * BBCode import (C2-T-076 to C2-T-079): the reader pairs the tags, the HTML they make is read by the HTML importer.
 *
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
     * C2-T-076: the loss options of a BBCode import; every HTML and hub option is refused.
     *
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     *
     * @return array<string, mixed>
     */
    public static function options(array $options): array
    {
        foreach (array_intersect_key(self::REFUSED, $options) as $name => $reason) {
            throw new OptionError('option ' . $name . ': ' . $reason);
        }
        Options::from($options);

        return $options;
    }

    /**
     * @param string $input
     * @param array<string, mixed> $options `strictLosses`, `allowLosses` and `maxLosses`.
     * @param bool $checksTree Internal: as `HtmlImporter::import()`.
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     * @throws \MarkupCarve\Carve\Import\Bbcode\BbcodeInputTooLargeError
     */
    public static function import(string $input, array $options = [], bool $checksTree = true): ImportResult
    {
        $length = strlen($input);
        if ($length > self::MAX_INPUT_LENGTH) {
            throw new BbcodeInputTooLargeError($length);
        }
        if (!mb_check_encoding($input, 'UTF-8')) {
            throw new ImportInputError('BBCode input is not valid UTF-8');
        }
        $reader = new BbcodeReader(str_replace(["\r\n", "\r"], "\n", $input), $input);
        $html = (new BbcodeHtml())->blocks($reader->read());
        $findings = $reader->diagnostics;

        return HtmlImporter::import(
            $html,
            ['rawHtml' => false] + array_intersect_key($options, ['strictLosses' => true, 'allowLosses' => true, 'maxLosses' => true]),
            finish: static fn (array $children): array => ReferenceForms::checkedBlocks(
                self::tightLists(HubImporter::commentEmptyBodies($children)),
            ),
            // The HTML is generated here; its byte positions do not locate the BBCode input.
            report: static fn (array $diagnostics): array => array_merge(
                $findings,
                HubImporter::withoutHtmlRanges($diagnostics, ImportFormat::Bbcode),
            ),
            checksTree: $checksTree,
        );
    }

    /**
     * BBCode has no loose list: the 0.1 importer wrote every list tight, whatever its items hold.
     *
     * @param array<mixed> $nodes
     *
     * @return array<mixed>
     */
    private static function tightLists(array $nodes): array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'list') {
                $node['spacing'] = 'tight';
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::tightLists($node['children']);
            }
            $nodes[$i] = $node;
        }

        return $nodes;
    }
}
