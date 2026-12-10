<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedTextTarget;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Output\OutputWriter;

/**
 * The plain-text export of a 0.2 tree.
 * It is also the writer of the reserved target `plain`.
 */
final class PlainTextExporter implements OutputWriter
{
    /**
     * The plain text of `$tree` and the losses of the run.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree A tree of `Carve::parse()` or `Carve::decodeTree()`; it is not
     *   changed.
     * @param \MarkupCarve\Carve\Generated\Options|null $options `smartTypography`, `strictLosses`, `maxLosses` (C2-H-205),
     *   `urlPolicy`, `extensions`, `profile`.
     *
     * @return \MarkupCarve\Carve\Export\ExportResult
     */
    public function export(Document $tree, ?Options $options = null): ExportResult
    {
        return (new TypedExports())->text($tree, $options, TypedTextTarget::Plain)
            ?? Exports::run('plain', TypedSources::internal($tree), (new OptionsConverter($options))->toSelectedArray());
    }

    public function target(): string
    {
        return 'plain';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return $this->export($tree, $options)->output;
    }
}
