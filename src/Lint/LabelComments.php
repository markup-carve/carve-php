<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * C2-I-077: a line comment that starts inside a reference label. The rule asks whether the brackets before the comment
 * leave a label open, so it needs the atoms and complete references of the parsed line first and must see the nodes in
 * tree order.
 *
 * @internal
 */
final class LabelComments
{
    /**
     * The nodes whose brackets pair with nothing outside them. An open note changes a footnote inside it, so the scan
     * reads both.
     *
     * @var list<string>
     */
    private const CLOSED = [
        'code', 'math', 'literal_inline', 'raw_inline', 'autolink', 'symbol', 'link', 'image', 'span', 'inline_extension',
        'critic_comment', 'comment', 'xref',
    ];

    /**
     * The nodes that hold inline content of their own; a table cell starts within its line.
     *
     * @var list<string>
     */
    private const CONTENT = [
        'paragraph', 'heading', 'caption', 'definition_term', 'line', 'table_cell', 'cell_paragraph', 'table',
    ];

    /**
     * @var list<string>
     */
    public const NODES = [...self::CLOSED, ...self::CONTENT];

    /**
     * Stands for a byte of a closed node: no bracket, space or part of a name.
     *
     * @var string
     */
    private const MASK = "\xFF";

    /**
     * The end of a closed node that no sigil may follow.
     *
     * @var string
     */
    private const WORD_MASK = 'x';

    /**
     * @var array<int, true> The numbers of the lines that could hold a finding.
     */
    private array $candidates = [];

    /**
     * @var array<int, list<\MarkupCarve\Carve\Ast\Node>> The closed nodes of the current content by the line they end on.
     */
    private array $closed = [];

    private int $contentStart = 0;

    private int $contentEnd = 0;

    /**
     * Whether the current content is a table cell that continues on another row; such a cell has no position.
     */
    private bool $split = false;

    private int $tableEnd = 0;

    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Lint\Line> $lines
     */
    public function __construct(private readonly string $source, private readonly array $lines)
    {
        if (!str_contains($source, '%%')) {
            return;
        }
        foreach ($lines as $line) {
            if ($this->mayHoldFinding($line->text)) {
                $this->candidates[$line->number] = true;
            }
        }
    }

    public function possible(): bool
    {
        return $this->candidates !== [];
    }

    /**
     * Takes the next node of the tree. The position of a line comment that starts inside a label, else null.
     */
    public function interrupting(Node $node): ?Position
    {
        $pos = Support::pos($node);
        if ($node instanceof Comment && $node->form === CommentForm::Line) {
            return $pos !== null && isset($this->candidates[$pos->endLine]) && $this->startsInLabel($pos) ? $pos : null;
        }
        if (in_array($node->type()->value, self::CONTENT, true)) {
            $this->enterContent($node, $pos);
        } elseif ($pos !== null && isset($this->candidates[$pos->endLine]) && !$this->isShortcut($node)) {
            $this->closed[$pos->endLine][] = $node;
        }

        return null;
    }

    /**
     * C2-I-072: a shortcut reference is a bracket pair that a label behind it would take.
     */
    private function isShortcut(Node $node): bool
    {
        return ($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Shortcut;
    }

    /**
     * Whether a `[`, a `%%` and a `]` follow each other on the line.
     */
    private function mayHoldFinding(string $line): bool
    {
        $open = strpos($line, '[');
        $comment = $open === false ? false : strpos($line, '%%', $open);

        return $comment !== false && strpos($line, ']', $comment) !== false;
    }

    private function enterContent(Node $node, ?Position $pos): void
    {
        $this->closed = [];
        $this->split = $pos === null;
        if ($pos === null) {
            return;
        }
        $this->contentStart = $pos->startOffset;
        $this->contentEnd = $pos->endOffset;
        if ($node instanceof Table) {
            $this->tableEnd = $pos->endOffset;
        }
    }

    private function startsInLabel(Position $comment): bool
    {
        $start = $comment->startOffset;
        // Only a comment that takes the label's closer leaves the label unclosed; `[ %%` had none to take.
        if (LabelEnds::nextClose(substr($this->source, $start, $comment->endOffset - $start), 0) === null) {
            return false;
        }
        $lineStart = $this->lines[$comment->startLine - 1]->start ?? 0;
        $split = $this->split && $start < $this->tableEnd;
        // A comment behind the last cell of a row is no part of that cell.
        if (!$split && $this->contentEnd > $lineStart && $start >= $this->contentEnd) {
            return false;
        }
        $ranges = isset($this->closed[$comment->endLine]) ? $this->closedRanges($this->closed[$comment->endLine]) : [];
        $from = $split ? $this->partStart($lineStart, $start, $ranges) : max($lineStart, $this->contentStart);
        $source = substr($this->source, $from, $start - $from);

        return (new OpenBrackets($source, $ranges === [] ? $source : $this->masked($from, $start, $ranges)))->leavesLabelOpen();
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<array{int, int, \MarkupCarve\Carve\Ast\Node}>
     */
    private function closedRanges(array $nodes): array
    {
        $ranges = [];
        foreach ($nodes as $node) {
            $pos = Support::pos($node);
            if ($pos !== null) {
                $ranges[] = [$pos->startOffset, $pos->endOffset, $node];
            }
        }

        return $ranges;
    }

    /**
     * Where the part of a split cell that holds a byte starts: behind the last bar that no closed node holds.
     *
     * @param int $lineStart
     * @param int $at
     * @param list<array{int, int, \MarkupCarve\Carve\Ast\Node}> $ranges
     */
    private function partStart(int $lineStart, int $at, array $ranges): int
    {
        // Of nested nodes only the outermost counts.
        $end = 0;
        $outer = [];
        foreach ($ranges as $range) {
            if ($range[1] > $end) {
                $outer[] = $range;
                $end = $range[1];
            }
        }
        // The bars and the nodes are both walked from the end.
        $last = count($outer) - 1;
        $bar = $this->barBefore($at);
        while ($bar >= $lineStart) {
            while ($last >= 0 && $outer[$last][0] > $bar) {
                $last--;
            }
            if ($last >= 0 && $bar < $outer[$last][1]) {
                $bar = $this->barBefore($outer[$last][0]);
            } elseif (Support::escaped($this->source, $bar)) {
                $bar = $this->barBefore($bar);
            } else {
                break;
            }
        }

        return max($lineStart, $bar + 1);
    }

    /**
     * The last bar before a byte, or -1.
     */
    private function barBefore(int $at): int
    {
        $bar = $at > 0 ? strrpos($this->source, '|', $at - 1 - strlen($this->source)) : false;

        return $bar === false ? -1 : $bar;
    }

    /**
     * The source between two bytes with the closed nodes in it masked.
     *
     * @param int $from
     * @param int $to
     * @param list<array{int, int, \MarkupCarve\Carve\Ast\Node}> $ranges
     */
    private function masked(int $from, int $to, array $ranges): string
    {
        $text = '';
        $at = $from;
        $previousEnd = -1;
        $bars = false;
        foreach ($ranges as [$start, $end, $node]) {
            if ($end <= $at || $end > $to) {
                continue;
            }
            if ($start > $at) {
                $text .= substr($this->source, $at, $start - $at);
            }
            if ($start !== $previousEnd) {
                $bars = OpenBrackets::barsExtension($this->source, $start);
            }
            $previousEnd = $end;
            // A braced comment leaves what stands before it to decide.
            $bars = ($node instanceof Symbol && $this->source[$end - 1] === ':') || ($node instanceof Comment && $bars);
            $text .= str_repeat(self::MASK, $end - max($at, $start) - 1) . ($bars ? self::WORD_MASK : self::MASK);
            $at = $end;
        }

        return $text . substr($this->source, $at, $to - $at);
    }
}
