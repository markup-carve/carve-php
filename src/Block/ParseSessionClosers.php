<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use function array_slice;
use function count;
use function strlen;

/**
 * Operations of one parse session.
 *
 * @internal
 */
trait ParseSessionClosers
{
    private function opaqueLine(Frame $f): void
    {
        // G-blocks-7: an opener left of the content column strips the body only to its own column.
        if ($f->kind !== Frame::LINE_BLOCK && $this->stripI >= 0 && $this->col - $this->base > $f->openCol) {
            $this->i = $this->stripI;
            $this->col = $this->stripCol;
        }
        if ($f->kind !== Frame::LINE_BLOCK && $this->stripI >= 0) {
            // C2-B-029: a tab may leave container matching short of the fence opener column.
            $this->stripTo($f->openCol);
        }
        $s = $this->source;
        $j = $this->i;
        $c = $this->col;
        $w = strspn($this->source, ' ', $j, $this->le - $j);
        $j += $w;
        $c += $w;
        if ($j < $this->le && $this->source[$j] === "\t") {
            $this->skipWs($j, $c);
        }
        if ($f->kind === Frame::CODE || $f->kind === Frame::COMMENT_BLOCK) {
            $this->fenceBodyLine($f, $j);

            return;
        }
        $end = $this->trimEnd($j);
        switch ($f->kind) {
            case Frame::FRONTMATTER:
                // C2-B-162.
                if ($this->ls === $j && $end - $j === 3 && substr($s, $j, 3) === '---') {
                    $f->end = $this->le;
                    $f->closed = true;
                    $this->leaf = null;
                    $this->emitLeaf($f);

                    return;
                }
                $f->spans[] = $this->ls;
                $f->spans[] = $this->le;
                $f->end = $this->le;

                return;
            case Frame::LINE_BLOCK:
                $this->lineBlockBodyLine($f, $j, $c, $end);

                return;
        }
    }

    private function lineBlockBodyLine(Frame $f, int $j, int $c, int $end): void
    {
        $s = $this->source;
        if ($j < $end && $s[$j] === ':' && strspn($s, ':', $j, $end - $j) === $end - $j && $end - $j >= $f->level) {
            if ($f->lineComment !== null) {
                $commentEnd = $this->ls;
                if ($commentEnd > $f->lineComment->start && $s[$commentEnd - 1] === "\n") {
                    $commentEnd--;
                }
                if ($commentEnd > $f->lineComment->start && $s[$commentEnd - 1] === "\r") {
                    $commentEnd--;
                }
                $f->lineComment->end = $commentEnd;
                $f->hiddenComments[] = $f->lineComment;
                $f->lineComment = null;
            }
            $this->closeOpaque($f, $this->le);

            return;
        }
        $comment = $f->lineComment;
        if ($comment !== null) {
            $this->lineBlockCommentLine($f, $comment, $j, $end);

            return;
        }
        $run = $j < $end && $s[$j] === '%' ? strspn($s, '%', $j, $end - $j) : 0;
        if ($run >= 3) {
            $comment = new Frame(Frame::COMMENT_BLOCK, $j);
            $comment->level = $run;
            $comment->openCol = $c - $this->base;
            $comment->end = $this->le;
            $text = $j + $run + strspn($s, " \t", $j + $run, $end - $j - $run);
            if ($text < $end) {
                $comment->spans = [$text, $this->le];
            }
            $f->lineComment = $comment;
            $this->blank = 0;
            $f->end = $this->le;

            return;
        }
        $f->spans[] = $this->i;
        $f->spans[] = $this->le;
        if ($j < $end) {
            $f->end = $this->le;
            $this->blank = 0;
        } else {
            // C2-B-113: held back blank lines count as blank lines above the next line.
            $this->blank++;
        }
    }

    private function lineBlockCommentLine(Frame $f, Frame $comment, int $j, int $end): void
    {
        $s = $this->source;
        if (
            $j < $end && $s[$j] === '%' && strspn($s, '%', $j, $end - $j) === $end - $j
            && $end - $j >= $comment->level
        ) {
            $comment->end = $this->le;
            $comment->closed = true;
            $f->hiddenComments[] = $comment;
            $f->lineComment = null;
        } else {
            // C2-B-029, C2-B-123: the comment body is stripped by at most its opener's indent.
            if ($this->stripI >= 0 && $this->col - $this->base > $comment->openCol) {
                $this->i = $this->stripI;
                $this->col = $this->stripCol;
            }
            if ($comment->openCol > 0) {
                $this->stripTo($comment->openCol);
            }
            $comment->spans[] = $this->i;
            $comment->spans[] = $this->le;
            if ($j >= $end) {
                // C2-B-113: held back blank lines count as blank lines above the next line.
                $this->blank++;

                return;
            }
            $comment->end = $this->le;
        }
        $f->end = $this->le;
        $this->blank = 0;
    }

    /**
     * A body line of a code fence or comment block (C2-B-109, C2-B-110, C2-B-029, C2-B-113).
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param int $j First byte after the leading spaces and tabs.
     *
     * @return void
     */
    private function fenceBodyLine(Frame $f, int $j): void
    {
        $s = $this->source;
        $ch = $f->kind === Frame::CODE ? '`' : '%';
        if ($j < $this->le && $s[$j] === $ch) {
            // C2-B-109, C2-B-110: a bare run of the opener's character, at least as long.
            $end = $this->trimEnd($j);
            if (strspn($s, $ch, $j, $end - $j) === $end - $j && $end - $j >= $f->level) {
                $f->closed = true;
                $this->closeOpaque($f, $this->le);

                return;
            }
        }
        // C2-B-029: the body is stripped by at most the indent of its opener.
        if ($f->indent > 0 && $this->stripI < 0) {
            $this->stripTo($this->col - $this->base + $f->indent);
        }
        $f->spans[] = $this->i;
        $f->spans[] = $this->le;
        if ($j < $this->le) {
            $f->end = $this->le;
            $this->blank = 0;
        } else {
            // C2-B-113: held back blank lines count as blank lines above the next line.
            $this->blank++;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param int $end
     *
     * @return void
     */
    private function closeOpaque(Frame $f, int $end): void
    {
        $this->blank = 0;
        $f->end = $end;
        $f->closed = true;
        $this->leaf = null;
        $this->emitLeaf($f);
    }

    /**
     * Blocks the pending attribute lines go to (C2-B-091): the next block of the same container.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function take(Frame $f): void
    {
        $p = $this->pending;
        if ($p === null || $p->depth !== count($this->stack) - 1) {
            return;
        }
        $this->pending = null;
        $f->attrs = $p->attrs;
        $f->own = $f->start;
        $f->start = $p->start;
    }

    /**
     * C2-B-092, C2-B-192: attribute lines that no block takes become one closed paragraph.
     *
     * @return void
     */
    private function flushPending(): void
    {
        $p = $this->pending;
        if ($p === null) {
            return;
        }
        $this->pending = null;
        $p->attrs = null;
        $p->kind = Frame::PARAGRAPH;
        $p->n = 2;
        $this->emitLeaf($p);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function startLeaf(Frame $f): void
    {
        $this->closed = null;
        $this->leaf = $f;
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function push(Frame $f): void
    {
        $parent = $this->stack[count($this->stack) - 1];
        $f->depth = count($this->stack);
        $this->stack[] = $f;
        if (isset(self::COUNTED[$f->kind])) {
            $this->depth++;
        }
        $this->closed = null;
        $this->sink->enter($f, $parent);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function emitLeaf(Frame $f): void
    {
        $parent = $this->stack[count($this->stack) - 1];
        if ($f->end > $parent->end) {
            $parent->end = $f->end;
        }
        $this->sink->leaf($f, $parent);
        $this->closed = $f;
        $this->closedParent = $parent;
    }

    /**
     * @return void
     */
    private function closeLeaf(): void
    {
        $leaf = $this->leaf;
        if ($leaf === null) {
            return;
        }
        $this->leaf = null;
        $kind = $leaf->kind;
        if ($kind === Frame::PARAGRAPH) {
            $leaf->role = $this->role($leaf);
        } elseif (($kind === Frame::CODE || $kind === Frame::COMMENT_BLOCK || $kind === Frame::LINE_BLOCK) && !$leaf->closed) {
            $this->trimHeldBlank($leaf);
        } elseif ($kind === Frame::CAPTION) {
            $parent = $this->stack[count($this->stack) - 1];
            $target = $leaf->target;
            assert($target !== null);
            if ($leaf->end > $parent->end) {
                $parent->end = $leaf->end;
            }
            $this->sink->caption($leaf, $parent, $target);
            $this->closed = null;

            return;
        }
        $this->emitLeaf($leaf);
    }

    /**
     * C2-B-113: blank lines at the end of an unclosed code fence, comment block or line block are not body.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
    private function trimHeldBlank(Frame $f): void
    {
        if ($f->lineComment !== null) {
            $this->trimHeldBlank($f->lineComment);
        }
        $s = $this->source;
        $n = count($f->spans);
        // C2-B-123: a comment block in a line block ends no stanza, so a blank line above it is body.
        $after = -1;
        foreach ([...$f->hiddenComments, $f->lineComment] as $comment) {
            if ($comment !== null && $comment->start > $after) {
                $after = $comment->start;
            }
        }
        while (
            $n >= 2 && $f->spans[$n - 2] > $after
            && LineShapes::trimEnd($s, $f->spans[$n - 2], $f->spans[$n - 1]) === $f->spans[$n - 2]
        ) {
            $n -= 2;
        }
        if ($n !== count($f->spans) || $f->kind === Frame::LINE_BLOCK && $f->lineComment !== null) {
            // The body and its position must stop at the same retained line (C2-A-151).
            $openerStart = $f->own >= 0 ? $f->own : $f->start;
            $openerEnd = strpos($s, "\n", $openerStart);
            $openerEnd = $openerEnd === false ? strlen($s) : $openerEnd;
            if ($openerEnd > $openerStart && $s[$openerEnd - 1] === "\r") {
                $openerEnd--;
            }
            $f->end = $n > 0 ? $f->spans[$n - 1] : $openerEnd;
            if ($f->kind === Frame::LINE_BLOCK) {
                // Lazy comments belong to their line but have no ordinary body span (C2-A-154).
                foreach ($f->lazyLineComments as $comments) {
                    $f->end = max($f->end, $comments[array_key_last($comments)][1]);
                }
                // An open nested comment is a child, even though its lines are absent from line-block spans.
                foreach ($f->hiddenComments as $comment) {
                    $f->end = max($f->end, $comment->end);
                }
                if ($f->lineComment !== null) {
                    $f->end = max($f->end, $f->lineComment->end);
                }
            }
        }
        $f->spans = array_slice($f->spans, 0, $n);
    }

    /**
     * Closes every container above index `$keep`.
     *
     * @param int $keep
     *
     * @return void
     */
    private function closeTo(int $keep): void
    {
        $n = count($this->stack) - 1;
        if ($n <= $keep) {
            return;
        }
        $this->closeLeaf();
        // C2-B-192: attribute lines that no block took stay in the container that ends.
        if ($this->pending !== null && $this->pending->depth > $keep) {
            $this->flushPending();
        }
        for ($k = $n; $k > $keep; $k--) {
            $f = $this->stack[$k];
            array_pop($this->stack);
            if (isset(self::COUNTED[$f->kind])) {
                $this->depth--;
            }
            $this->sink->exit($f);
            $parent = $this->stack[$k - 1];
            if ($f->end > $parent->end) {
                $parent->end = $f->end;
            }
            $this->closed = $f;
            $this->closedParent = $parent;
        }
    }
}
