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
 * The export of a 0.2 tree as text styled with ANSI escape sequences for a terminal.
 * It is also the writer of the reserved target `ansi`.
 */
final class AnsiExporter implements OutputWriter
{
    /**
     * @param bool $useColors False keeps the ANSI layout without SGR sequences.
     */
    public function __construct(private readonly bool $useColors = true)
    {
    }

    /**
     * The ANSI-styled text of `$tree` and the losses of the run.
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
        return (new TypedExports())->text($tree, $options, TypedTextTarget::Ansi, $this->useColors) ?? Exports::run(
            'ansi',
            TypedSources::internal($tree),
            (new OptionsConverter($options))->toSelectedArray() + ['useColors' => $this->useColors],
        );
    }

    public function target(): string
    {
        return 'ansi';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return $this->export($tree, $options)->output;
    }
}
