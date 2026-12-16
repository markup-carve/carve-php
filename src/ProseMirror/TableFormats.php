<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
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
     * The format an editor table's `$data` names.
     */
    public function of(mixed $data): ?SourceFormat
    {
        return match ($data) {
            SourceFormat::Csv->value => SourceFormat::Csv,
            SourceFormat::Tsv->value => SourceFormat::Tsv,
            default => null,
        };
    }

    /**
     * Marks the tables an opaque editor block holds with their format, for the save.
     *
     * @param array<array-key, mixed> $node
     * @param mixed $tables The `inside()` of the loaded node.
     *
     * @return array<array-key, mixed>
     */
    public function mark(array $node, mixed $tables): array
    {
        foreach (is_array($tables) ? $tables : [] as $entry) {
            if (!is_array($entry) || !is_string($entry[0] ?? null)) {
                continue;
            }
            $at = &$node;
            foreach (array_slice(explode('/', $entry[0]), 1) as $key) {
                if (!is_array($at[$key] ?? null)) {
                    continue 2;
                }
                $at = &$at[$key];
            }
            $format = $this->of($entry[1] ?? null);
            if ($format !== null && ($at['type'] ?? null) === NodeType::Table->value) {
                $at['$format'] = $format->value;
            }
            unset($at);
        }

        return $node;
    }

    public function add(string $path, mixed $format): void
    {
        $format = $this->of($format);
        if ($format !== null) {
            $this->nodes[] = new LayoutNode($path, sourceFormat: $format);
        }
    }

    public function layout(): ?Layout
    {
        return $this->nodes === [] ? null : new Layout($this->nodes);
    }
}
