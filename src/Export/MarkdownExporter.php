<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Output\OutputWriter;

/**
 * The Markdown export of a 0.2 tree: CommonMark with the GFM tables, task lists, strikethrough and footnotes.
 * It is also the writer of the reserved target `markdown`.
 */
final class MarkdownExporter implements OutputWriter
{
    /**
     * The Markdown of `$tree` and the losses of the run.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree A tree of `Carve::parse()` or `Carve::decodeTree()`; it is not
     *   changed.
     * @param \MarkupCarve\Carve\Generated\Options|null $options `smartTypography`, `strictLosses`, `maxLosses` (C2-H-205),
     *   `urlPolicy`, `extensions`, `profile`, `headingShift` (C2-H-209), `social` (C2-H-126: a resolved mention or tag is
     *   written as a link), `roundtrip` (default false; carries flattened colon-fence containers in `<!-- carve: ... -->`
     *   comments).
     *
     * @return \MarkupCarve\Carve\Export\ExportResult
     */
    public function export(Document $tree, ?Options $options = null): ExportResult
    {
        return (new TypedExports())->markdown($tree, $options)
            ?? Exports::run('markdown', TypedSources::internal($tree), (new OptionsConverter($options))->toSelectedArray());
    }

    public function target(): string
    {
        return 'markdown';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return $this->export($tree, $options)->output;
    }
}
