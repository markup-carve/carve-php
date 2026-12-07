<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-151: spaces and tabs that would end a source line in text are insignificant. The tree without them is what a
 * write is compared with: a parse never gives them. Mirrors carve-js `write-trim.ts`.
 *
 * @internal
 */
final class LineEndBlanks
{
    /**
     * The block nodes whose inline content ends at a line end.
     *
     * @var array<string, true>
     */
    private const LINE_HOLDERS = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'citation_definition' => true,
    ];

    /**
     * The fields that keep a text node as it is: its attribute block follows it, so its spaces end no line.
     *
     * @var array<string>
     */
    private const KEEPING_FIELDS = ['attrs', 'data', 'lang', 'dir', 'metadata'];

    private NodeRead $read;

    private function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * Drops the spaces and tabs at the end of each text node that stands before a soft break or at the end of the
     * content of a line holder, and the text nodes that hold nothing else. A table the writer writes delimited keeps
     * its cells as they are (C2-W-066), as does one that trimming would turn delimited.
     *
     * @param array<string, mixed> $tree
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats The recorded `sourceFormat` of a table by path.
     * @param array<string, array<int>> $removed The indexes of the dropped texts, by the path of their list.
     *
     * @return array<string, mixed>
     */
    public static function trimmed(array $tree, array $formats = [], array &$removed = []): array
    {
        $removed = [];

        return (new self())->node($tree, '', $formats, $removed) ?? $tree;
    }

    /**
     * `trimmed()` for a node below the root, whose dropped texts are added to `$removed`.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param array<string, array<int>> $removed
     *
     * @return array<mixed>
     */
    public static function below(array $node, string $path, array &$removed): array
    {
        return (new self())->node($node, $path, [], $removed) ?? $node;
    }

    /**
     * The path in the supplied tree of `$path` in the trimmed one.
     *
     * @param string $path
     * @param array<string, array<int>> $removed
     */
    public static function suppliedPath(string $path, array $removed): string
    {
        if ($removed === []) {
            return $path;
        }
        $supplied = '';
        foreach ($path === '' ? [] : explode('/', substr($path, 1)) as $step) {
            $gone = $removed[$supplied] ?? [];
            sort($gone);
            foreach (ctype_digit($step) ? $gone : [] as $at) {
                if ($at <= (int)$step) {
                    $step = (string)((int)$step + 1);
                }
            }
            $supplied .= '/' . $step;
        }

        return $supplied;
    }

    /**
     * The layout record with each node path moved past the dropped texts before it; an entry of a dropped text goes.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, array<int>> $removed
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    public static function remapLayout(?Layout $layout, array $removed): ?Layout
    {
        if ($layout === null || $removed === []) {
            return $layout;
        }
        $self = new self();
        $nodes = [];
        foreach ($layout->nodes as $entry) {
            $path = $self->remapPath($entry->path, $removed);
            if ($path !== null) {
                $nodes[] = $entry->withPath($path);
            }
        }

        return $layout->withNodes($nodes);
    }

    /**
     * @param string $path
     * @param array<string, array<int>> $removed
     *
     * @return string|null
     */
    private function remapPath(string $path, array $removed): ?string
    {
        $original = '';
        $moved = '';
        foreach ($path === '' ? [] : explode('/', substr($path, 1)) as $step) {
            $gone = $removed[$original] ?? null;
            $original .= '/' . $step;
            if ($gone !== null && ctype_digit($step)) {
                $index = (int)$step;
                if (in_array($index, $gone, true)) {
                    return null;
                }
                $step = (string)($index - count(array_filter($gone, static fn (int $at): bool => $at < $index)));
            }
            $moved .= '/' . $step;
        }

        return $moved;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<mixed>|null Null when nothing changed, so an unchanged part is not copied.
     */
    private function node(array $node, string $path, array $formats, array &$removed): ?array
    {
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            return null;
        }
        $holder = $type !== null && isset(self::LINE_HOLDERS[$type->value]);
        $any = false;
        foreach ($node as $key => $value) {
            if ($key === 'type' || !is_array($value) || $value === []) {
                continue;
            }
            $slot = $path . '/' . $key;
            if ($this->read->kind($value) !== null) {
                $changed = $this->node($value, $slot, $formats, $removed);
                if ($changed !== null) {
                    $node[$key] = $changed;
                    $any = true;
                }

                continue;
            }
            if (!array_is_list($value) || !is_array($value[0]) || $this->read->kind($value[0]) === null) {
                continue;
            }
            $changed = $type === NodeType::Table && $key === 'children'
                ? $this->cells($node, $value, $slot, $path, $formats, $removed)
                : $this->list($value, $slot, $holder && $key === 'children', $formats, $removed);
            if ($changed !== null) {
                $node[$key] = $changed;
                $any = true;
            }
        }

        return $any ? $node : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $table
     * @param array<mixed> $groups
     * @param string $slot
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<mixed>|null Null when nothing changed, so an unchanged part is not copied.
     */
    private function cells(Node|array $table, array $groups, string $slot, string $path, array $formats, array &$removed): ?array
    {
        $format = $formats[$path] ?? null;
        $spans = SpanMarks::of($this->read, $table, $path) !== null;
        if (TableWriter::writesDelimited($table, $format, $spans)) {
            return null;
        }
        $cells = [];
        $trimmed = $this->list($groups, $slot, false, $formats, $cells);
        if ($trimmed === null) {
            return null;
        }
        $table = $this->read->withChildren($table, $trimmed);
        if (TableWriter::writesDelimited($table, $format, $spans)) {
            return null;
        }
        $removed += $cells;

        return $trimmed;
    }

    /**
     * The value a text keeps when it ends a line and its spaces and tabs go; null when it stays as it is.
     *
     * @param array<mixed> $text
     * @param mixed $after
     * @param bool $atLineEnd
     */
    private function kept(array $text, mixed $after, bool $atLineEnd): ?string
    {
        if (array_intersect_key($text, array_flip(self::KEEPING_FIELDS)) !== []) {
            return null;
        }
        $endsLine = $after === null ? $atLineEnd : is_array($after) && $this->read->is($after, NodeType::SoftBreak);
        if (!$endsLine) {
            return null;
        }
        $value = $this->read->value($text);
        $kept = rtrim($value, " \t");

        return $kept === $value ? null : $kept;
    }

    /**
     * Right to left, so a text before a dropped text sees what follows it then.
     *
     * @param array<mixed> $nodes
     * @param string $slot
     * @param bool $atLineEnd
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<mixed>|null Null when nothing changed, so an unchanged part is not copied.
     */
    private function list(array $nodes, string $slot, bool $atLineEnd, array $formats, array &$removed): ?array
    {
        $next = null;
        $dropped = [];
        $any = false;
        for ($i = count($nodes) - 1; $i >= 0; $i--) {
            $child = $nodes[$i];
            $after = $next;
            $next = $child;
            if (!is_array($child)) {
                continue;
            }
            if (!$this->read->is($child, NodeType::Text)) {
                $changed = $this->node($child, $slot . '/' . $i, $formats, $removed);
                if ($changed !== null) {
                    $nodes[$i] = $changed;
                    $any = true;
                }

                continue;
            }
            $kept = $this->kept($child, $after, $atLineEnd);
            if ($kept === null) {
                continue;
            }
            if ($kept !== '') {
                $child['value'] = $kept;
                $nodes[$i] = $child;
                $any = true;

                continue;
            }
            $next = $after;
            unset($nodes[$i]);
            $dropped[] = $i;
        }
        if ($dropped === []) {
            return $any ? $nodes : null;
        }
        $removed[$slot] = $dropped;

        return array_values($nodes);
    }
}
