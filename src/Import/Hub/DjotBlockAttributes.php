<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * carve#7402 (carve-js `import/src/djot-block-attributes.ts`): a Djot block attribute group applies only to a block in
 * its own container, so a group a container close, a blank line or the end of the input leaves pending is a loss.
 *
 * @internal
 */
final class DjotBlockAttributes
{
    /**
     * @var string
     */
    private const MESSAGE = 'Block attributes have no following block in their container; dropped.';

    /**
     * One `import-attribute-dropped` entry per dropped group, from its `{` to the end of that line. A group the
     * footnote definition loss already reports at the same offset is left out.
     *
     * @param string $input The Djot source.
     * @param array<array{int, int}> $groups The one-based line and byte column of each dropped group, in source order.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $reported
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function losses(string $input, array $groups, array $reported = []): array
    {
        if ($groups === []) {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];
        $lineStarts = [0];
        preg_match_all('/\r\n|\r|\n/', $input, $breaks, PREG_OFFSET_CAPTURE);
        foreach ($breaks[0] as [$break, $at]) {
            $lineStarts[] = $at + strlen($break);
        }
        $taken = [];
        foreach ($reported as $entry) {
            $taken[$entry->range->startOffset ?? -1] = true;
        }
        $out = [];
        foreach ($groups as [$sourceLine, $column]) {
            $text = $lines[$sourceLine - 1] ?? null;
            if ($text === null) {
                continue;
            }
            $start = $lineStarts[$sourceLine - 1] + min($column, strlen($text));
            if (isset($taken[$start])) {
                continue;
            }
            $out[] = new Diagnostic(
                new RecordCode(
                    'import-attribute-dropped',
                ),
                Severity::Warning,
                Channel::RenderLoss,
                self::MESSAGE,
                range: new ByteRange($start, $lineStarts[$sourceLine - 1] + strlen($text)),
                foreignType: 'block_attributes',
                sourceLine: $sourceLine,
                fidelity: Fidelity::Dropped,
                confidence: Confidence::Exact,
            );
        }

        return $out;
    }
}
