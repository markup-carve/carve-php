<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-A-069, C2-W-117, C2-W-124: each line of a line block is its own inline content, so a mark, a link or a note around a
 * break or a line feed inside a line reads back as text. Each such node and each break in it is lost.
 *
 * @internal
 */
final class LineBlockLosses
{
    /**
     * A line of a text that does not read back on its own: a control character or a blank at an edge.
     *
     * @var string
     */
    private const CHANGED_ALONE = '/\p{Cc}|^[ \t]|[ \t]$/u';

    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @var array<string, string> The kinds of the lost nodes, by path.
     */
    private array $crossed = [];

    /**
     * @var array<string, true> The hard breaks that read back, and the values of the texts whose loss is that of the mark
     *   around them.
     */
    private array $kept = [];

    private bool $afterBlank = false;

    /**
     * The path of the inlines of the current line.
     */
    private string $line = '';

    /**
     * Whether a hard break that reads back has ended the source line of the current line, so the next node moves to
     * a line of its own.
     */
    private bool $splits = false;

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    public function with(Node $tree): WriteResult
    {
        foreach ($this->blocks($tree, '') as [$block, $path]) {
            foreach ($block->children as $at => $line) {
                if ($line instanceof Line) {
                    [$this->afterBlank, $this->splits] = [true, false];
                    $this->line = $path . '/children/' . $at . '/children';
                    $this->inlines($this->read->childList($line), $this->line, false);
                }
            }
        }
        $found = array_values(array_filter(
            $this->written->diagnostics,
            fn (Diagnostic $entry): bool => !isset($this->kept[(string)$entry->path]),
        ));
        foreach (array_diff_key($this->crossed, $this->lost) as $path => $kind) {
            $found[] = new Diagnostic(
                new RecordCode('structure-unspellable'),
                Severity::Warning,
                Channel::RenderLoss,
                "Carve source cannot spell a $kind node here",
                $path,
            );
        }

        return $found === $this->written->diagnostics ? $this->written : new WriteResult($this->written->source, $found);
    }

    /**
     * @return list<array{\MarkupCarve\Carve\Ast\Node\LineBlock, string}> The line blocks below `$node` with their paths.
     */
    private function blocks(Node $node, string $path): array
    {
        if ($node instanceof LineBlock) {
            return [[$node, $path]];
        }
        $found = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            foreach ($value instanceof Node ? [$value] : $value as $at => $child) {
                if ($child instanceof Node && !$child instanceof InlineContent) {
                    $below = $path . '/' . $field . ($value instanceof Node ? '' : '/' . $at);
                    array_push($found, ...$this->blocks($child, $below));
                }
            }
        }

        return $found;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $marked Whether a mark stands around `$nodes`.
     *
     * @return bool Whether `$nodes` hold a break.
     */
    private function inlines(array $nodes, string $path, bool $marked): bool
    {
        $breaks = false;
        foreach ($nodes as $at => $node) {
            $below = $path . '/' . $at;
            if ($this->read->isLineComment($node)) {
                // It stands on a line of its own.
                continue;
            }
            $moved = $this->splits && $path === $this->line && !($node instanceof Text && $node->value === '');
            if ($moved) {
                $this->crossed[$below] = Kinds::name($node);
                $this->splits = false;
            }
            if ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $breaks = true;
                // C2-W-080: only a hard break at a line start or behind a blank keeps its backslash.
                if ($node instanceof HardBreak && $this->afterBlank) {
                    $this->splits = !$marked;
                    if (!$moved) {
                        $this->kept[$below] = true;
                    }
                } elseif ($marked) {
                    $this->crossed[$below] = Kinds::name($node);
                }
                $this->afterBlank = true;
            } elseif ($node instanceof Text) {
                $breaks = $this->text($node, $below, $marked) || $breaks;
            } else {
                $breaks = $this->node($node, $below, $marked) || $breaks;
            }
        }

        return $breaks;
    }

    /**
     * @return bool Whether the text holds a line feed, which ends the line like a break does.
     */
    private function text(Text $node, string $path, bool $marked): bool
    {
        if ($node->value === '') {
            return false;
        }
        $this->afterBlank = rtrim($node->value, " \t\n") !== $node->value;
        if (!str_contains($node->value, "\n")) {
            return false;
        }
        if ($marked && preg_grep(self::CHANGED_ALONE, explode("\n", $node->value)) === []) {
            $this->kept[$path . '/value'] = true;
        }

        return true;
    }

    private function node(Node $node, string $path, bool $marked): bool
    {
        if ($node instanceof SmallCaps) {
            return $this->inlines($this->read->childList($node), $path . '/children', $marked);
        }
        if ($node instanceof Ruby) {
            return $this->ruby($node, $path, $marked);
        }
        $this->afterBlank = false;
        $breaks = $this->inlines($this->read->childList($node), $path . '/children', true);
        $this->afterBlank = $node instanceof NonBreakingSpace;
        if ($breaks) {
            $this->crossed[$path] = Kinds::name($node);
        }

        return $breaks;
    }

    private function ruby(Ruby $node, string $path, bool $marked): bool
    {
        $breaks = false;
        foreach ($node->pairs as $at => $pair) {
            $under = $path . '/pairs/' . $at;
            $breaks = $this->inlines($this->read->nodes($pair, 'base') ?? [], $under . '/base', $marked) || $breaks;
            // C2-A-175: the annotation is written in parentheses.
            $this->afterBlank = false;
            $breaks = $this->inlines($this->read->nodes($pair, 'annotation') ?? [], $under . '/annotation', $marked) || $breaks;
            $this->afterBlank = false;
        }

        return $breaks;
    }
}
