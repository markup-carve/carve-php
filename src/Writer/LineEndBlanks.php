<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutWrap;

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
    use TrimsLineEnds;

    /**
     * The fields that keep a text node as it is: its attribute block follows it, so its spaces end no line.
     *
     * @var array<string>
     */
    public const KEEPING_FIELDS = ['attrs', 'data', 'lang', 'dir', 'metadata'];

    /**
     * What stands behind a place in its line: content, the line ending, or the one CR that the line ending takes (C2-W-016).
     *
     * @var string
     */
    private const CONTENT = 'content';

    /**
     * @var string
     */
    private const LINE = 'line';

    /**
     * @var string
     */
    private const CR = 'cr';

    private NodeRead $read;

    /**
     * Whether the list stands in a table cell, where a line feed of a text is written as a space and ends no line.
     */
    private bool $isInCell = false;

    /**
     * Whether the list is a snippet value, which keeps the blanks before a CR (C2-B-236).
     */
    private bool $isInSnippet = false;

    /**
     * @param array<string> $keeping
     */
    private function __construct(private readonly array $keeping = self::KEEPING_FIELDS)
    {
        $this->read = new NodeRead();
    }

    /**
     * Drops the spaces and tabs at the end of each text node that stands before a soft break or at the end of the
     * content of a line holder, and the text nodes that hold nothing else. A table the writer writes delimited keeps
     * its cells as they are (C2-W-066), as does one that trimming would turn delimited.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats The recorded `sourceFormat` of a table by path.
     * @param array<string, array<int>> $removed The indexes of the dropped texts, by the path of their list.
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    public static function trimmed(Node $tree, array $formats = [], array &$removed = []): Node
    {
        $removed = [];

        return (new self())->node($tree, '', $formats, $removed) ?? $tree;
    }

    /**
     * `trimmed()` for a node below the root, whose dropped texts are added to `$removed`. A text that keeps its place for
     * a field outside of `$keeping` stays, without the blanks.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, array<int>> $removed
     * @param array<string> $keeping
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    public static function below(Node $node, string $path, array &$removed, array $keeping = self::KEEPING_FIELDS): Node
    {
        return (new self($keeping))->node($node, $path, [], $removed) ?? $node;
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
     * The layout record with each node and wrap path moved past the dropped texts before it; an entry of a dropped text goes.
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
                $nodes[] = $entry->withPath($path)->withWraps($entry->wraps === null ? null : array_map(
                    static fn (LayoutWrap $wrap): LayoutWrap => new LayoutWrap(
                        $wrap->line,
                        $self->remapPath($wrap->path, $removed) ?? $wrap->path,
                        $wrap->offset,
                        $wrap->row,
                        $wrap->col,
                    ),
                    $entry->wraps,
                ));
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return \MarkupCarve\Carve\Ast\Node|null Null when nothing changed, so an unchanged part is
     *   not copied.
     */
    private function node(Node $node, string $path, array $formats, array &$removed): ?Node
    {
        if ($node instanceof ReadonlyText) {
            return null;
        }
        $type = $this->read->kind($node);
        if ($type === NodeType::Text) {
            return null;
        }
        // The content of an extension with a source is what its transform gives, blanks included, and is not written.
        if (($node instanceof InlineExtension || $node instanceof BlockExtension) && $node->source !== null) {
            return null;
        }
        $holder = self::holdsLines($type);
        $any = false;
        foreach ($this->read->fieldValues($node) as $key => $value) {
            if ($value === []) {
                continue;
            }
            $slot = $path . '/' . $key;
            if ($value instanceof Node) {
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
            $outer = $this->isInSnippet;
            $this->isInSnippet = $outer || $node instanceof SnippetDefinition;
            $changed = $type === NodeType::Table && $key === 'children'
                ? $this->cells($node, $list, $slot, $path, $formats, $removed)
                : $this->list($list, $slot, $holder && $key === 'children', $formats, $removed);
            $this->isInSnippet = $outer;
            if ($changed === [] && $node instanceof SnippetDefinition) {
                // The node takes no empty value, and the writer reports it as it stands (C2-B-236).
                unset($removed[$slot]);

                return null;
            }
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $value
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function nodeList(Node|array $value): ?array
    {
        if ($value instanceof Node || !array_is_list($value)) {
            return null;
        }
        $list = [];
        foreach ($value as $item) {
            if (!$item instanceof Node) {
                return null;
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * The block nodes whose inline content ends at a line end.
     */
    public static function holdsLines(?NodeType $type): bool
    {
        return match ($type) {
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition, NodeType::SnippetDefinition => true,
            default => false,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $table
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $groups
     * @param string $slot
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null Null when nothing changed, so an
     *   unchanged part is not copied.
     */
    private function cells(Node $table, array $groups, string $slot, string $path, array $formats, array &$removed): ?array
    {
        $format = $formats[$path] ?? null;
        $spans = SpanMarks::of($this->read, $table, $path) !== null;
        if (TableWriter::writesDelimited($table, $format, $spans)) {
            return null;
        }
        $cells = [];
        $this->isInCell = true;
        $trimmed = $this->list($groups, $slot, false, $formats, $cells);
        $this->isInCell = false;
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
     * The value a text keeps when the spaces and tabs before a line end behind it or a line feed in it go; null when it
     * stays as it is.
     *
     * @param \MarkupCarve\Carve\Ast\Node $text
     * @param string $behind One of the constants for what stands behind it.
     */
    private function kept(Node $text, string $behind): ?string
    {
        $value = $this->read->value($text);
        $kept = $behind === self::CONTENT ? $value : $this->trimLine($value, !$this->takesCr($behind));
        if (!$this->isInCell && str_contains($kept, "\n")) {
            $kept = (string)preg_replace('/(?<![ \t])[ \t]++(?=\r?\n)/', '', $kept);
        }

        return $kept === $value || $this->read->hasAny($text, $this->keeping) ? null : $kept;
    }

    /**
     * Whether the line ending takes a CR here. A cell and a snippet value keep it as data.
     */
    private function takesCr(string $behind): bool
    {
        return $behind === self::LINE && !$this->isInCell && !$this->isInSnippet;
    }

    /**
     * What stands behind the place before `$text`, which is written as `$value`.
     */
    private function behindText(Node $text, string $value, string $behind): string
    {
        if ($this->isInCell) {
            return self::CONTENT;
        }

        if ($value === "\r" && $this->takesCr($behind) && !$this->read->hasAny($text, $this->keeping)) {
            return self::CR;
        }

        // A line ending of its own has its CR already.
        return str_starts_with($value, "\r\n") ? self::CR : (str_starts_with($value, "\n") ? self::LINE : self::CONTENT);
    }

    /**
     * Whether the source of `$node` starts with a line ending. A ruby is written as its base and annotation (C2-A-175).
     */
    private function opensWithBreak(Node $node): bool
    {
        $base = $node instanceof Ruby ? $node->pairs[0]->base ?? [] : [];

        return $node instanceof SoftBreak || (!$this->isInSnippet && !$this->isInCell && ($base[0] ?? null) instanceof SoftBreak);
    }

    /**
     * Right to left, so a text before a dropped text sees what follows it then.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $slot
     * @param bool $atLineEnd
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null Null when nothing changed, so an
     *   unchanged part is not copied.
     */
    private function list(array $nodes, string $slot, bool $atLineEnd, array $formats, array &$removed): ?array
    {
        $behind = $atLineEnd ? self::LINE : self::CONTENT;
        $dropped = [];
        $end = $atLineEnd ? $this->read->leafEnd(array_values($nodes)) : count($nodes);
        for ($i = count($nodes) - 1; $i >= $end; $i--) {
            unset($nodes[$i]);
            $dropped[] = $i;
        }
        $any = false;
        for ($i = $end - 1; $i >= 0; $i--) {
            $child = $nodes[$i];
            if (!$child instanceof ReadonlyText) {
                $behind = $this->opensWithBreak($child) ? self::LINE : self::CONTENT;
                $changed = $this->node($child, $slot . '/' . $i, $formats, $removed);
                if ($changed !== null) {
                    $nodes[$i] = $changed;
                    $any = true;
                }

                continue;
            }
            $kept = $this->kept($child, $behind);
            if ($kept !== '') {
                $behind = $this->behindText($child, $kept ?? $child->value, $behind);
            }
            if ($kept === null) {
                continue;
            }
            if ($kept !== '') {
                $nodes[$i] = $this->read->withValue($child, $kept);
                $any = true;

                continue;
            }
            if ($this->read->hasAny($child, self::KEEPING_FIELDS)) {
                $nodes[$i] = $this->read->withValue($child, '');
                $any = true;

                continue;
            }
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
