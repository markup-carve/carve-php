<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-A-069, C2-W-117, C2-W-124: each line of a line block is its own inline content, so a mark, a link or a note around a
 * break inside a line reads back as text. Each such node and each break in it is lost. A line comment is text there
 * (C2-B-135), so a backslash at its end escapes the mark behind it.
 *
 * @internal
 */
final class LineBlockLosses
{
    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @var array<string, string> The kinds of the lost nodes, by path.
     */
    private array $crossed = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> The nodes of a line block with a mark that a comment escapes, by path.
     */
    private array $escaped = [];

    /**
     * @var array<string, true> The hard breaks that read back.
     */
    private array $kept = [];

    private bool $afterBlank = false;

    /**
     * Whether the source so far ends in a backslash of a comment.
     */
    private bool $escapes = false;

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    public function with(Node $tree, Node $readback): WriteResult
    {
        $blocks = $this->blocks($tree, '');
        $read = null;
        foreach ($blocks as $nth => [$block, $path]) {
            $this->escaped = [];
            foreach ($block->children as $at => $line) {
                if ($line instanceof Line) {
                    [$this->afterBlank, $this->escapes] = [true, false];
                    $this->inlines($this->read->childList($line), $path . '/children/' . $at . '/children', false);
                }
            }
            if ($this->escaped !== []) {
                $read ??= $this->blocks($readback, '');
                $this->loseEscaped($block, count($read) === count($blocks) ? $read[$nth][0] : null);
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
                if ($child instanceof Node && $child instanceof BlockContent) {
                    $below = $path . '/' . $field . ($value instanceof Node ? '' : '/' . $at);
                    array_push($found, ...$this->blocks($child, $below));
                }
            }
        }

        return $found;
    }

    /**
     * A mark whose braces a comment escapes can still read as its bare form.
     */
    private function loseEscaped(LineBlock $block, ?LineBlock $read): void
    {
        $written = $this->marks($block);
        $kept = $read === null ? [] : $this->marks($read);
        foreach ($this->escaped as $path => $node) {
            $key = $this->key($node);
            if (($kept[$key] ?? 0) < ($written[$key] ?? 0)) {
                $this->crossed[$path] = Kinds::name($node);
            }
        }
    }

    /**
     * @return array<string, int> How often each node with a mark stands in `$block`.
     */
    private function marks(LineBlock $block): array
    {
        $counts = [];
        foreach ((new NodeWalker($block))->walk() as $node) {
            if (!$node instanceof Text) {
                $counts[$this->key($node)] = ($counts[$this->key($node)] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function key(Node $node): string
    {
        return $node->type()->value . ' ' . Carve::plainText($node);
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
            if ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $breaks = true;
                // C2-W-080: only a hard break at a line start or behind a blank keeps its backslash.
                if ($node instanceof HardBreak && $this->afterBlank) {
                    $this->kept[$below] = true;
                } elseif ($marked) {
                    $this->crossed[$below] = Kinds::name($node);
                }
                [$this->afterBlank, $this->escapes] = [true, false];
            } elseif ($node instanceof Text) {
                if ($node->value !== '') {
                    [$this->afterBlank, $this->escapes] = [rtrim($node->value, " \t") !== $node->value, false];
                }
            } elseif ($node instanceof Comment && $node->form === CommentForm::Line) {
                [$this->afterBlank, $this->escapes] = [false, (strlen($node->value) - strlen(rtrim($node->value, '\\'))) % 2 === 1];
            } else {
                $breaks = $this->node($node, $below, $marked) || $breaks;
            }
        }

        return $breaks;
    }

    private function node(Node $node, string $path, bool $marked): bool
    {
        if ($node instanceof SmallCaps) {
            return $this->inlines($this->read->childList($node), $path . '/children', $marked);
        }
        if ($node instanceof Ruby) {
            return $this->ruby($node, $path, $marked);
        }
        $lost = $this->mark($node);
        $breaks = $this->inlines($this->read->childList($node), $path . '/children', true);
        $lost = $this->mark($node) || $lost;
        $this->afterBlank = $node instanceof NonBreakingSpace;
        if ($breaks) {
            $this->crossed[$path] = Kinds::name($node);
        } elseif ($lost) {
            $this->escaped[$path] = $node;
        }

        return $breaks;
    }

    /**
     * Passes a mark of the source of `$node`. An abbreviation has none.
     *
     * @return bool Whether a comment escapes it.
     */
    private function mark(Node $node): bool
    {
        $lost = $this->escapes && !$node instanceof Abbreviation;
        [$this->afterBlank, $this->escapes] = [false, false];

        return $lost;
    }

    private function ruby(Ruby $node, string $path, bool $marked): bool
    {
        $breaks = false;
        foreach ($node->pairs as $at => $pair) {
            $under = $path . '/pairs/' . $at;
            $breaks = $this->inlines($this->read->nodes($pair, 'base') ?? [], $under . '/base', $marked) || $breaks;
            // C2-A-175: the annotation is written in parentheses.
            [$this->afterBlank, $this->escapes] = [false, false];
            $breaks = $this->inlines($this->read->nodes($pair, 'annotation') ?? [], $under . '/annotation', $marked) || $breaks;
            [$this->afterBlank, $this->escapes] = [false, false];
        }

        return $breaks;
    }
}
