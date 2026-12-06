<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;

/**
 * The plain-text and ANSI exports of an unchanged `parse()` result, read from its readonly nodes. Null sends the
 * export to the engine path: another document, an option the readonly export does not read, or a node it does not
 * write without a loss.
 *
 * @internal
 */
final class TypedExports
{
    /**
     * The options the readonly text export reads; any other is checked, or refused, by the engine path.
     *
     * @var array<string>
     */
    private const OPTIONS = ['smartTypography', 'strictLosses', 'maxLosses', 'urlPolicy'];

    public function text(Document $tree, ?TypedOptions $options, bool $ansi, bool $colors = true): ?ExportResult
    {
        $origin = TypedSources::origin($tree);
        $selected = $options?->toSelectedArray() ?? [];
        // The export resolves the tree again with its own options, whose heading ids are the default ones.
        $other = array_diff(array_keys($selected), self::OPTIONS);
        if ($origin === null || $origin->headingIds !== Options::from([])->headingIds || $other !== []) {
            return null;
        }
        $output = (new TypedTextExport(Options::from($selected), $ansi))->export($tree);
        if ($output === null) {
            return null;
        }

        return new ExportResult($colors ? $output : (string)preg_replace('/\e\[[0-9;]*m/', '', $output), [], 0);
    }
}
