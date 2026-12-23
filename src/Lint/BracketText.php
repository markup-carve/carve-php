<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;

/**
 * A part of the source with its closed nodes masked byte for byte, so that only the brackets a label may depend on are
 * left. Every offset counts from the start of the part.
 *
 * @internal
 */
final class BracketText
{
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

    public readonly string $source;

    public readonly string $text;

    /**
     * @var array<int, int> The ends of the footnote references by their start.
     */
    public array $footnotes = [];

    /**
     * @var array<int, int> The ends of the inline footnotes by their start.
     */
    public array $notes = [];

    /**
     * @var list<int> The ends of the line comments.
     */
    public array $commentEnds = [];

    private string $masked = '';

    private int $previousEnd = -1;

    private bool $bars = false;

    /**
     * What follows the content of the open nodes that hold a line comment, the innermost last.
     *
     * @var list<array{int, int}>
     */
    private array $tails = [];

    /**
     * @param string $source
     * @param int $from
     * @param int $to
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes The nodes of the part in tree order.
     */
    public function __construct(string $source, private readonly int $from, int $to, array $nodes)
    {
        $this->source = $this->withoutMarks(substr($source, $from, $to - $from), $nodes);
        $comments = $this->lineComments($nodes);
        $next = 0;
        foreach ($nodes as $node) {
            $pos = Support::pos($node);
            if ($pos === null || $pos->endOffset <= $from || $pos->endOffset > $to) {
                continue;
            }
            [$start, $end] = [$pos->startOffset - $from, $pos->endOffset - $from];
            $this->maskTails($start);
            while (isset($comments[$next]) && $comments[$next] < $start) {
                $next++;
            }
            $this->read($node, $start, $end, isset($comments[$next]) && $comments[$next] < $end);
        }
        $this->maskTails(strlen($this->source));
        $this->text = $this->masked . substr($this->source, strlen($this->masked));
    }

    /**
     * The source with spaces for what is no part of the content: the quote marks behind a line break and the carriage
     * return before it.
     *
     * @param string $source
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function withoutMarks(string $source, array $nodes): string
    {
        $source = str_replace("\r\n", " \n", $source);
        if ($nodes === [] || preg_match('/\n[ \t]*+>/', $source) !== 1) {
            return $source;
        }
        foreach ($nodes as $node) {
            $pos = $node instanceof SoftBreak || $node instanceof HardBreak ? Support::pos($node) : null;
            if ($pos === null || $pos->startOffset < $this->from || $pos->endOffset > $this->from + strlen($source)) {
                continue;
            }
            for ($at = $pos->startOffset - $this->from; $at < $pos->endOffset - $this->from; $at++) {
                if ($source[$at] === '>') {
                    $source[$at] = ' ';
                }
            }
        }

        return $source;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<int>
     */
    private function lineComments(array $nodes): array
    {
        $starts = [];
        foreach ($nodes as $node) {
            $pos = $node instanceof Comment && $node->form === CommentForm::Line ? Support::pos($node) : null;
            if ($pos !== null) {
                $starts[] = $pos->startOffset - $this->from;
                $this->commentEnds[] = $pos->endOffset - $this->from;
            }
        }

        return $starts;
    }

    private function read(Node $node, int $start, int $end, bool $holdsComment): void
    {
        if ($node instanceof FootnoteRef) {
            $this->footnotes[$start] = $end;
        } elseif ($node instanceof InlineFootnote) {
            $this->notes[$start] = $end;
        } elseif ((new BracketNode($node))->isClosed()) {
            if ($holdsComment && !$node instanceof Comment) {
                // At the comment the node is still open: its content is read, and only what follows it is masked.
                $children = Support::kids($node);
                $last = $children === [] ? null : Support::bounds($children[count($children) - 1]);
                $close = LabelEnds::nextClose($this->source, max($start, ($last[1] ?? 0) - $this->from));
                if ($close !== null && $close + 1 < $end) {
                    $this->tails[] = [$close + 1, $end];
                }
            } else {
                $this->mask($start, $end, $node);
            }
        }
    }

    /**
     * Masks the tails that start before a byte.
     */
    private function maskTails(int $before): void
    {
        while ($this->tails !== []) {
            [$start, $end] = $this->tails[count($this->tails) - 1];
            if ($start >= $before) {
                return;
            }
            array_pop($this->tails);
            $this->mask($start, $end, null);
        }
    }

    private function mask(int $start, int $end, ?Node $node): void
    {
        $at = strlen($this->masked);
        if ($end <= $at) {
            return;
        }
        if ($start > $at) {
            $this->masked .= substr($this->source, $at, $start - $at);
            $at = $start;
        }
        if ($start !== $this->previousEnd) {
            $this->bars = $start > 0 && OpenBrackets::barsExtension($this->source, $start);
        }
        $this->previousEnd = $end;
        // A braced comment leaves what stands before it to decide.
        $this->bars = ($node instanceof Symbol && $this->source[$end - 1] === ':') || ($node instanceof Comment && $this->bars);
        $this->masked .= str_repeat(self::MASK, $end - $at - 1) . ($this->bars ? self::WORD_MASK : self::MASK);
    }
}
