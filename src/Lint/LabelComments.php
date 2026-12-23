<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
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
     * The nodes whose brackets pair with nothing outside them.
     *
     * @var list<string>
     */
    public const CLOSED = [
        'code', 'math', 'literal_inline', 'raw_inline', 'autolink', 'symbol', 'link', 'image', 'span', 'inline_extension',
        'critic_comment', 'comment', 'xref',
    ];

    /**
     * An open note changes a footnote reference inside it, so the scan reads the brackets of both.
     *
     * @var list<string>
     */
    private const CARETS = ['inline_footnote', 'footnote_ref'];

    /**
     * The nodes that hold inline content of their own; a table cell starts within its line.
     *
     * @var list<string>
     */
    public const CONTENT = [
        'paragraph', 'heading', 'caption', 'definition_term', 'line', 'table_cell', 'cell_paragraph', 'table',
    ];

    /**
     * The nodes that hold only the lines indented past their marker (C2-B-234).
     *
     * @var list<string>
     */
    private const INDENTED = ['heading', 'caption', 'definition_term'];

    /**
     * @var list<string>
     */
    public const NODES = [...self::CLOSED, ...self::CARETS, ...self::CONTENT];

    /**
     * @var array<int, true> The numbers of the lines that could hold a finding.
     */
    private array $candidates = [];

    /**
     * @var array<int, list<\MarkupCarve\Carve\Ast\Node>> The nodes of the current content seen so far by the line they end on.
     */
    private array $closed = [];

    private ?Node $content = null;

    private int $contentStart = 0;

    private int $contentEnd = 0;

    /**
     * The scan of the current content, made for its first comment that hides a `]`.
     */
    private ?LabelScan $scan = null;

    /**
     * Where the first text of each line of the current content starts, read for its first comment that needs it.
     *
     * @var array<int, int>|null
     */
    private ?array $textStarts = null;

    /**
     * Whether the current content is a table cell that continues on another row; such a cell has no position.
     */
    private bool $split = false;

    private int $tableEnd = 0;

    /**
     * The last heading, caption or term, and where it ends.
     */
    private ?Node $indented = null;

    private int $indentedEnd = 0;

    /**
     * The marker of that node, read for its first comment on a later line.
     */
    private ?LabelIndent $indent = null;

    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Lint\Line> $lines
     * @param string|null $definitions The source of the `PercentDefinitions`.
     */
    public function __construct(
        private readonly string $source,
        private readonly array $lines,
        private readonly ?string $definitions,
    ) {
        if (!str_contains($source, '%%') || !str_contains($source, '[')) {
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
        } elseif ($pos !== null && isset($this->candidates[$pos->endLine])) {
            $this->closed[$pos->endLine][] = $node;
        }

        return null;
    }

    /**
     * Whether a `]` follows a `%%` on the line; its label may open on an earlier line (C2-I-080).
     */
    private function mayHoldFinding(string $line): bool
    {
        $comment = strpos($line, '%%');

        return $comment !== false && strpos($line, ']', $comment) !== false;
    }

    private function enterContent(Node $node, ?Position $pos): void
    {
        $this->closed = [];
        $this->scan = null;
        $this->textStarts = null;
        $this->content = $node;
        $this->split = $pos === null;
        if ($pos === null) {
            return;
        }
        $this->contentStart = $pos->startOffset;
        $this->contentEnd = $pos->endOffset;
        if ($node instanceof Table) {
            $this->tableEnd = $pos->endOffset;
        }
        if (in_array($node->type()->value, self::INDENTED, true)) {
            $this->indented = $node;
            $this->indentedEnd = $pos->endOffset;
            $this->indent = null;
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
        $ends = $start < $this->indentedEnd ? $this->endsIndented($lineStart, $start) : false;
        if ($ends === true) {
            return false;
        }
        $split = $this->split && $start < $this->tableEnd;
        // A comment behind the last cell of a row is no part of that cell.
        if (!$split && $this->contentEnd > $lineStart && $start >= $this->contentEnd) {
            return false;
        }
        if ($this->content !== null && !$split && $this->contentStart <= $start && $start < $this->contentEnd) {
            $this->scan ??= new LabelScan(
                $this->source,
                $this->contentStart,
                $this->contentEnd,
                $this->content,
                definitions: $this->definitions,
            );

            // Text before the comment on its line shows that the block holds the line.
            $stays = $ends === false || $this->followsText($this->content, $comment);

            return $this->scan->interrupts($start, $comment->endOffset, $stays);
        }
        // Content without a node of its own, or one part of a split cell: only what stands on the line.
        $nodes = $this->closed[$comment->endLine] ?? [];
        $from = $split ? $this->partStart($lineStart, $start, $this->closedRanges($nodes)) : $lineStart;

        $before = array_values(array_filter(
            $nodes,
            static fn (Node $node): bool => (Support::pos($node)->endOffset ?? PHP_INT_MAX) <= $start,
        ));

        return (new LabelScan($this->source, $from, $comment->endOffset, null, $before))->interrupts($start, $comment->endOffset);
    }

    /**
     * Whether the comment on a line would, as text, end the heading, caption or term before it, or null where that is not
     * known.
     */
    private function endsIndented(int $lineStart, int $start): ?bool
    {
        $first = $this->indented === null ? null : (Support::kids($this->indented)[0] ?? null);
        $text = $first === null ? null : Support::bounds($first)[0] ?? null;
        if ($text === null || $lineStart <= $text) {
            return false;
        }
        $this->indent ??= new LabelIndent($this->source, $text);

        return $this->indent->endsAt($lineStart, $start);
    }

    /**
     * Whether a text of the content stands before a comment on its line.
     */
    private function followsText(Node $content, Position $comment): bool
    {
        if ($this->textStarts === null) {
            $this->textStarts = [];
            $this->collectTexts($content);
        }

        return ($this->textStarts[$comment->startLine] ?? PHP_INT_MAX) < $comment->startOffset;
    }

    private function collectTexts(Node $node): void
    {
        foreach (Support::kids($node) as $child) {
            $pos = $child instanceof Text ? Support::pos($child) : null;
            if ($pos !== null) {
                $this->textStarts[$pos->startLine] ??= $pos->startOffset;
            }
            $this->collectTexts($child);
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<array{int, int}>
     */
    private function closedRanges(array $nodes): array
    {
        $ranges = [];
        foreach ($nodes as $node) {
            $range = Support::bounds($node);
            if ($range !== null && (new BracketNode($node))->isClosed()) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * Where the part of a split cell that holds a byte starts: behind the last bar that no closed node holds.
     *
     * @param int $lineStart
     * @param int $at
     * @param list<array{int, int}> $ranges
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
}
