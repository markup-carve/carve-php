<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionError;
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
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree A tree of `Carve::parse()` or `Carve::decodeTree()`, or decoded AST JSON
     *   as `Carve::render()` takes it; it is not changed.
     * @param array<string, mixed> $options `smartTypography`, `strictLosses`, `maxLosses` (C2-H-205), `urlPolicy`, `extensions`,
     *   `profile`, `headingShift` (C2-H-209), `social` (C2-H-126: a resolved mention or tag is written as a link),
     *   `roundtrip` (default false; carries flattened colon-fence containers in `<!-- carve: ... -->` comments).
     *
     * @throws \MarkupCarve\Carve\OptionError
     *
     * @return \MarkupCarve\Carve\Export\ExportResult
     */
    public function export(Node|array $tree, array $options = []): ExportResult
    {
        $roundtrip = $options['roundtrip'] ?? false;
        if (!is_bool($roundtrip)) {
            throw new OptionError('option roundtrip: not a boolean', path: '/roundtrip');
        }
        unset($options['roundtrip']);
        $x = Exporter::start('markdown', $tree, $options);

        $output = $x->write(static fn (): string => Markdown::export($x, $roundtrip));

        return $x->finish($output, ($options['strictLosses'] ?? false) === true);
    }

    public function target(): string
    {
        return 'markdown';
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed> $options
     *
     * @return string
     */
    public function write(Node|array $tree, array $options = []): string
    {
        return $this->export($tree, $options)->output;
    }
}
