<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use WeakMap;

/**
 * C2-W-067: a value in a cell of a pipe table with a space in place of each line feed. No candidate of the escape rounds
 * reads back beside such a line feed, so it is replaced before them.
 *
 * @internal
 */
final class CellLineFeeds
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $lost = [];

    /**
     * The new texts, whose blanks a later pass leaves in place.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    public readonly WeakMap $blanks;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats The recorded format of each table by path.
     */
    public function __construct(private readonly NodeRead $read, private readonly array $formats)
    {
        $this->blanks = new WeakMap();
    }

    /**
     * @return \MarkupCarve\Carve\Ast\Node\Document|null Null where no value changes.
     */
    public function without(Document $tree): ?Document
    {
        return $this->changed($tree, '', $this->blocks(...));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The losses of the write without the line feeds.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $entries): array
    {
        $others = array_filter($entries, fn (Diagnostic $entry): bool => !isset($this->lost[(string)$entry->path]));

        return [...$others, ...array_values($this->lost)];
    }

    private function blocks(Node $node, string $path): ?Node
    {
        // An extension or an include writes its source.
        if ($node instanceof BlockExtension || $node instanceof IncludeNode || $this->read->holdsInlines($node->type())) {
            return null;
        }
        if ($node instanceof Table) {
            return $this->table($node, $path);
        }

        return $this->changed($node, $path, $this->blocks(...));
    }

    private function table(Table $table, string $path): ?Table
    {
        $lost = $this->lost;
        $changed = $this->changed($table, $path, fn (Node $group, string $at): ?Node => $this->changed(
            $group,
            $at,
            fn (Node $row, string $at): ?Node => $this->changed($row, $at, $this->inlines(...)),
        ));
        if (
            $changed !== null && (new TableShape($this->read))->writesDelimited(
                $table,
                $this->formats[$path] ?? null,
                SpanMarks::of($this->read, $table, $path) !== null,
            )
        ) {
            $this->lost = $lost;

            return null;
        }

        return $changed;
    }

    private function inlines(Node $node, string $path): ?Node
    {
        if (
            $node instanceof Text || $node instanceof Code || $node instanceof Math || $node instanceof LiteralInline
            || $node instanceof RawInline || $node instanceof Comment
        ) {
            if (!str_contains($node->value, "\n")) {
                return null;
            }
            $this->lost[$path . '/value'] = (new LossEntry())->field($node, $path, 'value');

            $line = $this->read->withValue($node, str_replace("\n", ' ', $node->value));
            $this->blanks[$line] = '';

            return $line;
        }

        return $node instanceof InlineExtension ? null : $this->changed($node, $path, $this->inlines(...));
    }

    /**
     * `$node` with the children that `$change` gives; null where it changes none.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param string $path
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): (\MarkupCarve\Carve\Ast\Node|null) $change
     *
     * @return T|null
     */
    private function changed(Node $node, string $path, Closure $change): ?Node
    {
        $changes = [];
        foreach (['children', 'pairs', 'base', 'annotation'] as $field) {
            $changed = [];
            $nodes = $this->read->nodes($node, $field) ?? [];
            foreach ($nodes as $at => $child) {
                $other = $change($child, $path . '/' . $field . '/' . $at);
                if ($other !== null) {
                    $changed[$at] = $other;
                }
            }
            if ($changed !== []) {
                $changes[$field] = array_replace($nodes, $changed);
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }
}
