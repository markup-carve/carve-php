<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * The CSV and TSV tables of one save by tree path. The tree does not tell them from pipe tables.
 *
 * @internal
 */
final class TableFormats
{
    /**
     * @var array<\MarkupCarve\Carve\Layout\LayoutNode>
     */
    private array $nodes = [];

    /**
     * The format an editor table's `$data` names; `true` is the marker of documents saved before it had a format.
     */
    public static function of(mixed $data): ?SourceFormat
    {
        return match ($data) {
            true, SourceFormat::Csv->value => SourceFormat::Csv,
            SourceFormat::Tsv->value => SourceFormat::Tsv,
            default => null,
        };
    }

    public function add(string $path, mixed $format): void
    {
        $format = self::of($format);
        if ($format !== null) {
            $this->nodes[] = new LayoutNode($path, sourceFormat: $format);
        }
    }

    public function layout(): ?Layout
    {
        return $this->nodes === [] ? null : new Layout($this->nodes);
    }
}
