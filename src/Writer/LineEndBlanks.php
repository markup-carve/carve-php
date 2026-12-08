<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-151: spaces and tabs that would end a source line in text are insignificant. The tree without them is what a
 * write is compared with: a parse never gives them. Mirrors carve-js `write-trim.ts`. Each change is a copy of the nodes
 * on its path.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class LineEndBlanks
{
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
     * @phpstan-return ($tree is array ? array<string, DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue> $tree
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats The recorded `sourceFormat` of a table by path.
     * @param array<string, array<int>> $removed The indexes of the dropped texts, by the path of their list.
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<string, DecodedValue>
     */
    public static function trimmed(Node|array $tree, array $formats = [], array &$removed = []): Node|array
    {
        $removed = [];
        $trimmed = (new self())->node($tree, '', $formats, $removed);
        if (!is_array($trimmed)) {
            return $trimmed ?? $tree;
        }

        // The fields of a node are named, so this keeps every one of them.
        return array_filter($trimmed, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * `trimmed()` for a node below the root, whose dropped texts are added to `$removed`.
     *
     * @phpstan-return ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param array<string, array<int>> $removed
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public static function below(Node|array $node, string $path, array &$removed): Node|array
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
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null Null when nothing changed, so an unchanged part is
     *   not copied.
     */
    private function node(Node|array $node, string $path, array $formats, array &$removed): Node|array|null
    {
        if ($node instanceof ReadonlyText) {
            return null;
        }
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            return null;
        }
        $holder = self::holdsLines($type);
        $any = false;
        foreach (is_array($node) ? $node : $this->read->fieldValues($node) as $key => $value) {
            if (!is_string($key) || $value === [] || (!is_array($value) && !$value instanceof Node)) {
                continue;
            }
            $slot = $path . '/' . $key;
            if ($value instanceof Node || $this->read->kind($value) !== null) {
                $changed = $this->node($value, $slot, $formats, $removed);
                if ($changed !== null) {
                    $node = $this->read->with($node, [$key => $changed]);
                    $any = true;
                }

                continue;
            }
            $list = $this->nodeList($value);
            if ($list === null) {
                continue;
            }
            $changed = $type === NodeType::Table && $key === 'children'
                ? $this->cells($node, $list, $slot, $path, $formats, $removed)
                : $this->list($list, $slot, $holder && $key === 'children', $formats, $removed);
            if ($changed !== null) {
                $node = $this->read->with($node, [$key => $changed]);
                $any = true;
            }
        }

        return $any ? $node : null;
    }

    /**
     * `$value` where it is a list of nodes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>|null
     */
    private function nodeList(Node|array $value): ?array
    {
        if ($value instanceof Node || !array_is_list($value)) {
            return null;
        }
        $list = [];
        foreach ($value as $item) {
            if (!$item instanceof Node && (!is_array($item) || $this->read->kind($item) === null)) {
                return null;
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * The block nodes whose inline content ends at a line end.
     */
    private static function holdsLines(?NodeType $type): bool
    {
        return match ($type) {
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition => true,
            default => false,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $table
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $groups
     * @param string $slot
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>|null Null when nothing changed, so an
     *   unchanged part is not copied.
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
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $text
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $after
     * @param bool $atLineEnd
     */
    private function kept(Node|array $text, Node|array|null $after, bool $atLineEnd): ?string
    {
        foreach (self::KEEPING_FIELDS as $field) {
            if ($text instanceof Node ? isset($text->{$field}) : isset($text[$field])) {
                return null;
            }
        }
        $endsLine = $after === null ? $atLineEnd
            : ($after instanceof Node ? $after instanceof SoftBreak : $this->read->is($after, NodeType::SoftBreak));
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $nodes
     * @param string $slot
     * @param bool $atLineEnd
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>|null Null when nothing changed, so an
     *   unchanged part is not copied.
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
            if ($child instanceof Node ? !$child instanceof ReadonlyText : !$this->read->is($child, NodeType::Text)) {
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
                $nodes[$i] = $this->read->withValue($child, $kept);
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
