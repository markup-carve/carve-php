<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Moves the last CR of a blank line to the line feed behind it, so that one text holds the whole line ending. The two can stand
 * at different levels, in the nodes that the writer writes as what they hold, and with blanks between them where content
 * stands behind the line: a heading of one CR and a blank can read back. There a soft break takes the CR as well.
 *
 * @internal
 */
final class WholeLineEnds
{
    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Text> The changed texts, by their place among the nodes with a form of their own.
     */
    private array $changed = [];

    /**
     * How many nodes with a form of their own the walk has met.
     */
    private int $count = 0;

    /**
     * The place of the text that ends in a CR in front of the current node, null where there is none.
     */
    private ?int $crAt = null;

    /**
     * That text without its CR.
     */
    private ?Text $withoutCr = null;

    /**
     * Whether content stands behind the blank lines.
     */
    private bool $hasContent = false;

    /**
     * The heading of the last `in()`, which several checks ask for in turn.
     */
    private ?Heading $last = null;

    /**
     * @var array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private array $lastNodes = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\LineStarts $starts The rules for a line where a lone CR is text.
     * @param \MarkupCarve\Carve\Writer\LineStarts $blankStarts The rules for a line where a lone CR is blank.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly LineStarts $starts,
        private readonly LineStarts $blankStarts,
    ) {
    }

    /**
     * The inline nodes of `$heading` with whole line endings.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function in(Heading $heading): array
    {
        if ($this->last !== $heading) {
            $this->lastNodes = $this->joined($heading->children);
            $this->last = $heading;
        }

        return $this->lastNodes;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function joined(array $nodes): array
    {
        if ($this->opensInSoftBreak($nodes)) {
            return $nodes;
        }
        $this->changed = [];
        $this->count = 0;
        $this->crAt = null;
        $this->withoutCr = null;
        $this->hasContent = !$this->blankStarts->areBlank($nodes);
        $this->find($nodes);
        if ($this->changed === []) {
            return $nodes;
        }
        $this->count = 0;

        return $this->rebuilt($nodes);
    }

    /**
     * Whether a text of one CR opens the heading directly in front of a soft break. That CR stays, and the heading is reported.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function opensInSoftBreak(array $nodes): bool
    {
        $first = $nodes[0] ?? null;

        return $first instanceof Text && ($nodes[1] ?? null) instanceof SoftBreak && trim($first->value, " \t") === "\r";
    }

    /**
     * Whether `$nodes` leave the line open for the nodes behind them.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function find(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $inner = $this->starts->inner($node);
            if ($inner === null ? !$this->takes($node) : !$this->find($inner)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Looks at `$node`, which has a form of its own. Whether the nodes behind it can still open the block.
     */
    private function takes(InlineContent $node): bool
    {
        $at = $this->count++;
        if (($node instanceof Ruby && $node->pairs === []) || ($node instanceof Node && $this->read->writesNothing($node))) {
            return true;
        }
        if ($node instanceof SoftBreak) {
            return $this->takesSoftBreak();
        }
        if (!$node instanceof Text) {
            return false;
        }
        $value = $node->value;
        $blanks = $this->hasContent ? strspn($value, " \t") : 0;
        if ($this->crAt !== null && $this->withoutCr !== null) {
            if ($this->hasContent && $blanks === strlen($value)) {
                return true;
            }
            if (($value[$blanks] ?? '') !== "\n") {
                return false;
            }
            $this->changed[$this->crAt] = $this->withoutCr;
            $value = substr($value, 0, $blanks) . "\r" . substr($value, $blanks);
            $this->crAt = null;
        }
        $value = $this->hasContent ? $this->withWholeLines($value) : $value;
        if ($value !== $node->value) {
            $node = $this->read->withValue($node, $value);
            $this->changed[$at] = $node;
        }
        $text = $this->hasContent ? rtrim($value, " \t") : $value;
        if (str_ends_with($text, "\r")) {
            $node = $this->read->withValue($node, substr($text, 0, -1) . substr($value, strlen($text)));
            $this->crAt = $at;
            $this->withoutCr = $node;
        }

        return $this->starts->areBlank([$node]);
    }

    /**
     * Whether the CR in front of a soft break, if any, leaves the heading with it.
     */
    private function takesSoftBreak(): bool
    {
        if ($this->crAt === null || $this->withoutCr === null) {
            return true;
        }
        if (!$this->hasContent) {
            return false;
        }
        $this->changed[$this->crAt] = $this->withoutCr;
        $this->crAt = null;

        return true;
    }

    /**
     * `$value` with each CR of the blank lines that open it at the end of its line.
     */
    private function withWholeLines(string $value): string
    {
        if (!str_contains($value, "\r ") && !str_contains($value, "\r\t")) {
            return $value;
        }
        $lines = substr($value, 0, strspn($value, " \t\r\n"));
        if (preg_match('/\r[ \t]*+\r/', $lines, $match, PREG_OFFSET_CAPTURE) === 1) {
            // The first of two CRs on a line is text.
            $lines = substr($lines, 0, $match[0][1]);
        }

        return preg_replace('/\r([ \t]++)\n/', "$1\r\n", $lines) . substr($value, strlen($lines));
    }

    /**
     * `$nodes` with the changed texts, up to the last of them.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function rebuilt(array $nodes): array
    {
        $last = array_key_last($this->changed);
        foreach ($nodes as $at => $node) {
            if ($this->count > $last) {
                break;
            }
            $inner = $this->starts->inner($node);
            if ($inner === null) {
                $nodes[$at] = $this->changed[$this->count++] ?? $node;

                continue;
            }
            $new = $this->rebuilt($inner);
            if ($new !== $inner && $node instanceof Node) {
                $field = $node instanceof InlineExtension && $node->fallback !== null ? 'fallback' : 'children';
                $nodes[$at] = $this->read->with($node, [$field => $new]);
            }
        }

        return $nodes;
    }
}
