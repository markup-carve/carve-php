<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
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
     * The hard break of the current line that keeps its backslash. Its source line ends there, so where more of the line
     * follows, the line is lost at the break.
     *
     * @var array{string, string}|null Its path and kind.
     */
    private ?array $split = null;

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $readback What the source reads back as.
     */
    public function with(Node $tree, Node $readback): WriteResult
    {
        $blocks = $this->blocks($tree, '');
        $crossedBlocks = [];
        foreach ($blocks as $index => [$block, $path]) {
            $before = count($this->crossed);
            foreach ($block->children as $at => $line) {
                if ($line instanceof Line) {
                    $this->startLine($path . '/children/' . $at . '/children');
                    $this->inlines($this->read->childList($line), $this->line, false);
                }
            }
            if (count($this->crossed) > $before) {
                $crossedBlocks[] = $index;
            }
        }
        $found = array_values(array_filter(
            $this->written->diagnostics,
            fn (Diagnostic $entry): bool => !isset($this->kept[(string)$entry->path]),
        ));
        $unread = $crossedBlocks === [] ? [] : $this->unread($blocks, $crossedBlocks, $this->blocks($readback, ''));
        // A fence in a span ends the line block, so the rest of the block reads back behind it.
        $unread = array_map(Kinds::name(...), (new SurvivingNodes($this->read, $readback))->missing($tree, $unread));
        foreach (array_diff_key($this->crossed + $unread, $this->lost) as $path => $kind) {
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
     * The nodes that a loss beside them hides, by path.
     *
     * @param list<array{\MarkupCarve\Carve\Ast\Node\LineBlock, string}> $blocks
     * @param list<int> $indexes The blocks with a mark over the end of a line.
     * @param list<array{\MarkupCarve\Carve\Ast\Node\LineBlock, string}> $back The line blocks of the read-back.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function unread(array $blocks, array $indexes, array $back): array
    {
        if (count($blocks) !== count($back)) {
            return [];
        }
        $unread = new UnreadLineNodes($this->read, $this->written->diagnostics);
        $found = [];
        foreach ($indexes as $index) {
            [$block, $path] = $blocks[$index];
            $found += $unread->in($block, $path, $back[$index][0], $this->crossed);
        }

        return $found;
    }

    public function holdsBlocks(Node $tree): bool
    {
        return $this->blocks($tree, '') !== [];
    }

    /**
     * The write without the losses of the hard breaks that read back inside a node of `$tree` that is lost itself. The
     * write saw the content of that node in its place, where such a break splits the line.
     */
    public function withoutKept(Node $tree): WriteResult
    {
        if ($this->lost === []) {
            return $this->written;
        }
        foreach ($this->blocks($tree, '') as [$block, $path]) {
            foreach ($block->children as $at => $line) {
                if ($line instanceof Line) {
                    $this->startLine($path . '/children/' . $at . '/children');
                    $this->inlines($this->read->childList($line), $this->line, false);
                }
            }
        }
        $found = array_values(array_filter(
            $this->written->diagnostics,
            fn (Diagnostic $entry): bool => !isset($this->kept[(string)$entry->path]),
        ));

        return new WriteResult($this->written->source, $found);
    }

    private function startLine(string $path): void
    {
        [$this->afterBlank, $this->split] = [true, null];
        $this->line = $path;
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
     * Whether nothing of `$node` is written where the line block line ends behind it.
     */
    private function endsUnwritten(Node $node): bool
    {
        return $node instanceof SoftBreak || ($node instanceof Text && $node->value === '');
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
            if ($this->split !== null && $path === $this->line && !$this->endsUnwritten($node)) {
                [$break, $kind] = $this->split;
                $this->crossed[$break] = $kind;
                unset($this->kept[$break]);
                $this->split = null;
            }
            if ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $breaks = true;
                // C2-W-080: only a hard break at a line start or behind a blank keeps its backslash.
                if ($node instanceof HardBreak && $this->afterBlank) {
                    // A node around the break is reported itself.
                    $this->split = $path === $this->line ? [$below, Kinds::name($node)] : $this->split;
                    $this->kept[$below] = true;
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
        $breaks = $this->inlines($this->read->childList($node), $path . '/children', true) || $this->isBrokenSpan($node);
        $this->afterBlank = $node instanceof NonBreakingSpace;
        // The write reports a math span without a mark around it.
        if ($breaks && ($marked || !$node instanceof Math)) {
            $this->crossed[$path] = Kinds::name($node);
        }

        return $breaks;
    }

    /**
     * Whether `$node` is written as one span with a line feed in it.
     */
    private function isBrokenSpan(Node $node): bool
    {
        $value = match (true) {
            $node instanceof Code => (new CodeValue($node->value))->joined(),
            $node instanceof LiteralInline, $node instanceof Math, $node instanceof RawInline,
            $node instanceof CriticComment, $node instanceof Comment => $node->value,
            default => '',
        };

        return str_contains($value, "\n");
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
