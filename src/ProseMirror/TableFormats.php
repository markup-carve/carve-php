<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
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
    public static function of(mixed $data): ?SourceFormat
    {
        return match ($data) {
            SourceFormat::Csv->value => SourceFormat::Csv,
            SourceFormat::Tsv->value => SourceFormat::Tsv,
            default => null,
        };
    }

    /**
     * The path and format of each table of `$formats` below `$value`.
     *
     * @param mixed $value
     * @param array<int, string> $formats By object id.
     * @param string $path
     *
     * @return array<array{string, string}>
     */
    public static function inside(mixed $value, array $formats, string $path = ''): array
    {
        $found = [];
        if ($value instanceof Table && isset($formats[spl_object_id($value)])) {
            $found[] = [$path, $formats[spl_object_id($value)]];
        }
        if ($value instanceof Node) {
            $value = get_object_vars($value);
        }
        foreach (is_array($value) ? $value : [] as $key => $item) {
            array_push($found, ...self::inside($item, $formats, $path . '/' . $key));
        }

        return $found;
    }

    /**
     * Marks the tables an opaque editor block holds with their format, for the save.
     *
     * @param array<array-key, mixed> $node
     * @param mixed $tables The `inside()` of the loaded node.
     *
     * @return array<array-key, mixed>
     */
    public static function mark(array $node, mixed $tables): array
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
            $format = self::of($entry[1] ?? null);
            if ($format !== null && ($at['type'] ?? null) === 'table') {
                $at['$format'] = $format->value;
            }
            unset($at);
        }

        return $node;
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
