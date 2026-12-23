<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * Operations of one parse session.
 *
 * @internal
 */
trait ParseSessionLines
{
    private function frontmatter(int $ls, int $le): bool
    {
        $format = LineShapes::frontmatter($this->source, $ls, $le);
        if ($format === null) {
            return false;
        }
        $f = new Frame(Frame::FRONTMATTER, $ls);
        $f->value = $format;
        $f->end = $le;
        $this->leaf = $f;

        return true;
    }

    /**
     * Whether every container that owns the line is a list, a list item, a description list or a description.
     *
     * @param int $owner
     *
     * @return bool
     */
    private function listsOnly(int $owner): bool
    {
        for ($k = $owner; $k > 0; $k--) {
            $kind = $this->stack[$k]->kind;
            if ($kind !== Frame::LIST && $kind !== Frame::ITEM && $kind !== Frame::DLIST && $kind !== Frame::DESC) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-232, C2-B-233: after a blank line or pending top-level attribute lines, a typed opener opens frontmatter.
     *
     * @param int $ls
     * @param int $le
     *
     * @return bool
     */
    private function metadataBlock(int $ls, int $le): bool
    {
        if ($this->leaf !== null) {
            return false;
        }
        $pending = $this->pending;
        if ($pending !== null ? $pending->depth !== 0 : $this->blank === 0) {
            return false;
        }
        $f = new Frame(Frame::FRONTMATTER, $ls);
        $f->value = (string)LineShapes::typedFrontmatter($this->source, $ls, $le);
        $f->end = $le;
        $this->take($f);
        $this->leaf = $f;
        $this->closed = null;
        $this->blank = 0;

        return true;
    }

    /**
     * @param int $ls
     * @param int $le
     *
     * @return void
     */

    /**
     * Reads one line under the ordinary rules, or with the virtual prefix of an open attachment region.
     */
    private function feed(int $ls, int $le): void
    {
        if ($this->region !== null) {
            $this->regionLine($ls, $le);

            return;
        }
        if ($ls === $le && ($this->leaf === null || !isset(self::OPAQUE[$this->leaf->kind]))) {
            $this->emptyLine();
        } else {
            $this->line($ls, $le);
        }
    }

    private function line(int $ls, int $le): void
    {
        $this->markerAt = -1;
        $this->ls = $ls;
        $this->le = $le;
        $this->i = $ls;
        $this->col = 0;
        $this->base = 0;
        $top = count($this->stack) - 1;
        if ($top === 0) {
            $this->stripI = -1;
            $owner = 0;
        } else {
            $owner = $this->matchContainers();
        }
        if ($this->commentCloserLine($le)) {
            return;
        }
        $leaf = $this->leaf;
        $forced = false;
        if ($leaf !== null && isset(self::OPAQUE[$leaf->kind])) {
            if ($leaf->kind === Frame::LINE_BLOCK && $owner < $top && $this->lazyLineBlockComment($leaf)) {
                return;
            }
            if ($owner === $top || $leaf->kind === Frame::LINE_BLOCK && $this->lazyLineBlock($leaf, $owner)) {
                $this->opaqueLine($leaf);

                return;
            }
            $leaf = null;
            $forced = true;
        }
        $j = $this->i;
        $c = $this->col;
        $w = strspn($this->source, ' ', $j, $this->le - $j);
        $j += $w;
        $c += $w;
        if ($j < $this->le && $this->source[$j] === "\t") {
            $this->skipWs($j, $c);
        }
        if ($forced && !$this->closeUnownedBody($owner, $j, $c)) {
            return;
        }
        if ($j >= $le) {
            $this->blankLine($owner);

            return;
        }
        $this->contentLine($owner, $top, $leaf, $forced, $j, $c);
    }

    /**
     * C2-B-111, C2-B-135: an unclosed fence ends with its container; the line is then read normally. A line that ends
     * the attachment region is read again without the prefix, so the body is still open for it (C2-B-250).
     *
     * @return bool Whether the line is still to be read.
     */
    private function closeUnownedBody(int $owner, int $j, int $c): bool
    {
        if ($this->virtual && $j < $this->le && !$this->isCommentLine($j, $this->le) && $this->opensBesideTarget($owner, $j, $c)) {
            $this->endRegion($this->ls, $this->le);

            return false;
        }
        $this->closeLeaf();

        return true;
    }

    private function contentLine(int $owner, int $top, ?Frame $leaf, bool $forced, int $j, int $c): void
    {
        $ls = $this->ls;
        $le = $this->le;
        $s = $this->source;
        if (
            $j === $ls && !$this->virtual && $s[$j] === '-' && ($leaf === null || $leaf->kind !== Frame::PARAGRAPH)
            && LineShapes::typedFrontmatter($s, $j, $le) !== null && $this->listsOnly($owner)
        ) {
            // C2-B-232: with no paragraph open, a column-0 typed opener ends the containers it does not
            // indent past (C2-B-026); below an open paragraph it is a lazy line of that paragraph (C2-B-024).
            $this->closeTo(0);
            $owner = 0;
            $top = 0;
            $leaf = $this->leaf;
            if ($this->metadataBlock($ls, $le)) {
                return;
            }
        }
        if ($s[$j] === '%' && $this->isCommentLine($j, $le)) {
            $this->readCommentLine($owner, $forced, $j, $c);

            return;
        }
        $ch = $s[$j];
        if ($this->virtual && $leaf === null && $this->opensBesideTarget($owner, $j, $c)) {
            $this->endRegion($this->ls, $this->le);

            return;
        }
        if (($ch === '-' || $ch === '*') && ($leaf === null || $leaf->kind === Frame::PARAGRAPH) && $this->siblingItem($owner, $j, $c)) {
            $this->blank = 0;

            return;
        }
        if ($leaf !== null && $this->continues($leaf, $owner, $top, $j, $c)) {
            $this->blank = 0;

            return;
        }
        if ($this->virtual && $this->opensBesideTarget($owner, $j, $c)) {
            $this->endRegion($this->ls, $this->le);

            return;
        }
        $this->closeLeaf();
        $this->openLine($owner, $j, $c);
        $this->blank = 0;
    }

    private function isCommentLine(int $j, int $le): bool
    {
        $s = $this->source;

        return $s[$j] === '%' && $j + 1 < $le && $s[$j + 1] === '%' && ($j + 2 >= $le || $s[$j + 2] !== '%');
    }

    private function readCommentLine(int $owner, bool $forced, int $j, int $c): void
    {
        if ($this->regionMarker($j)) {
            if ($this->virtual && $this->regionMarkerEnds($owner)) {
                $this->endRegion($this->ls, $this->le);

                return;
            }
            $this->closeLeaf();
            $this->closeTo($owner);
            $this->emitComment($j, $this->trimEnd($j));
            $this->closed = null;
            $this->closedParent = null;
            $this->blank = 0;

            return;
        }
        if ($forced) {
            $this->closeTo($this->bodyContainerKeep($owner));
        }
        if ($this->virtual && $this->commentEnds($owner)) {
            $this->endRegion($this->ls, $this->le);

            return;
        }
        $leaf = $this->leaf;
        if ($leaf !== null && isset(self::LABELS[$leaf->kind]) && !$this->holdsLine($leaf, $owner, $c)) {
            $this->contentLines?->endLabel($j);
        }
        $this->commentLine($j);
    }

    /**
     * C2-B-109, C2-B-137: a bare `%` run behind the prefixes of the containers that own the line closes an open
     * comment block, also one in a line block, also where the comment's container does not own the line, and closes
     * no container.
     */
    private function commentCloserLine(int $le): bool
    {
        $ls = $this->i;
        $leaf = $this->leaf;
        if ($leaf !== null && $leaf->kind === Frame::COMMENT_BLOCK && $this->bareCommentCloser($ls, $le, $leaf->level)) {
            $this->closeOpaque($leaf, $le);

            return true;
        }
        $comment = $leaf !== null && $leaf->kind === Frame::LINE_BLOCK ? $leaf->lineComment : null;
        if ($leaf === null || $comment === null || !$this->bareCommentCloser($ls, $le, $comment->level)) {
            return false;
        }
        $comment->end = $le;
        $comment->closed = true;
        $leaf->hiddenComments[] = $comment;
        $leaf->lineComment = null;
        $leaf->end = $le;
        $this->blank = 0;

        return true;
    }

    private function closesComment(Frame $leaf, int $le): bool
    {
        $comment = $leaf->kind === Frame::LINE_BLOCK ? $leaf->lineComment : $leaf;

        return $comment !== null && $comment->kind === Frame::COMMENT_BLOCK && $this->bareCommentCloser($this->i, $le, $comment->level);
    }

    /**
     * C2-B-137, C2-W-123: a comment-only line that ended an opaque body closes only the body's container, the innermost
     * item, description, footnote or quote above the owner, with the list of an item or description.
     */
    private function bodyContainerKeep(int $owner): int
    {
        $k = count($this->stack) - 1;
        while ($k > $owner && !isset(self::BODY_CONTAINER[$this->stack[$k]->kind])) {
            $k--;
        }
        if ($k === $owner) {
            return $owner;
        }
        $wrapper = $this->stack[$k - 1]->kind;

        return $wrapper === Frame::LIST || $wrapper === Frame::DLIST ? $k - 2 : $k - 1;
    }

    private function bareCommentCloser(int $ls, int $le, int $level): bool
    {
        $j = $ls + strspn($this->source, " \t", $ls, $le - $ls);
        $end = LineShapes::trimEnd($this->source, $j, $le);

        return $j < $end && strspn($this->source, '%', $j, $end - $j) === $end - $j && $end - $j >= $level;
    }

    private function regionMarker(int $j): bool
    {
        $line = substr($this->source, $j, $this->le - $j);

        $shape = '/^%%[ \t]*#(?:region[ \t]+[A-Za-z_][A-Za-z0-9_-]*'
            . '|endregion(?:[ \t]+[A-Za-z_][A-Za-z0-9_-]*)?)[ \t]*$/';

        return preg_match($shape, $line) === 1;
    }

    /**
     * C2-B-024: an open stanza takes an unowned line as a lazy line unless the line interrupts a paragraph or is a
     * shape that takes no lazy place (a quote, a heading, an attribute line, a definition).
     *
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     * @param int $owner
     *
     * @return bool
     */
    private function lazyLineBlock(Frame $leaf, int $owner): bool
    {
        if (!$this->stanzaOpen($leaf)) {
            return false;
        }
        $j = $this->i;
        $c = $this->col;
        $w = strspn($this->source, ' ', $j, $this->le - $j);
        $j += $w;
        $c += $w;
        if ($j < $this->le && $this->source[$j] === "\t") {
            $this->skipWs($j, $c);
        }
        if ($j >= $this->le || $this->regionMarker($j)) {
            return false;
        }
        $ch = $this->source[$j];
        if ($ch === '>' && ($j + 1 === $this->le || $this->source[$j + 1] === ' ')) {
            return false;
        }
        if (($ch === '#' || $ch === '=') && $this->headingContent($j) >= 0) {
            return false;
        }
        if ($ch === '{' && LineShapes::attributeLine($this->source, $j, $this->le, new Attrs())) {
            return false;
        }
        if (($ch === '[' || $ch === '*') && $this->isDefinition($j)) {
            return false;
        }

        return !LineShapes::isFenceLine($this->source, $j, $this->le) && !$this->interrupts($leaf, $owner, $j, $c);
    }

    /**
     * C2-B-024: only an open stanza takes a lazy line; a blank last line, also one of spaces and tabs, has closed it.
     *
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     *
     * @return bool
     */
    private function stanzaOpen(Frame $leaf): bool
    {
        // A blank line held in an open comment block of the body ends the stanza as well.
        $comment = $leaf->lineComment;
        if ($comment !== null && $comment->spans !== [] && !$this->spanHasText($comment->spans)) {
            return false;
        }

        return $leaf->spans !== [] && $this->spanHasText($leaf->spans);
    }

    /**
     * @param array<int> $spans
     *
     * @return bool Whether the last span holds more than spaces and tabs.
     */
    private function spanHasText(array $spans): bool
    {
        $n = count($spans);
        $start = $spans[$n - 2];
        $end = $spans[$n - 1];
        $j = $start + strspn($this->source, " \t", $start, $end - $start);

        return $j < LineShapes::trimEnd($this->source, $j, $end);
    }

    private function lazyLineBlockComment(Frame $leaf): bool
    {
        $j = $this->i + strspn($this->source, " \t", $this->i, $this->le - $this->i);
        if (
            $j + 1 >= $this->le || substr($this->source, $j, 2) !== '%%' || ($this->source[$j + 2] ?? '') === '%'
            || $this->regionMarker($j) || !$this->stanzaOpen($leaf) || $leaf->lineComment !== null
        ) {
            return false;
        }
        $lineIndex = count($leaf->spans) - 2;
        $leaf->lazyLineComments[$lineIndex][] = [$j, $this->le, $this->commentValue($j, $this->trimEnd($j))];
        $leaf->end = $this->le;

        return true;
    }

    /**
     * Fast path of openMarker() and openItem() for the common sibling bullet item `- text`: one space
     * after the marker and content that starts with a letter and is no marker (C2-B-049). Anything
     * else takes the general path.
     *
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function siblingItem(int $owner, int $j, int $c): bool
    {
        $s = $this->source;
        $k = $j + 2;
        if ($k >= $this->le || $s[$j + 1] !== ' ' || !ctype_alpha($s[$k]) || $this->pending !== null) {
            return false;
        }
        if (!Markers::quickReject($s, $k, $this->le)) {
            return false;
        }
        $list = $this->stack[$owner + 1] ?? null;
        if ($list !== null && $list->kind === Frame::LIST && $list->key === $s[$j] && $this->blank < Tables::LIST_END_BLANK_LINES) {
            if ($this->depth + 1 > Tables::BLOCK_DEPTH) {
                return false;
            }
            $this->closeLeaf();
            $this->closeTo($owner + 1);
            if ($this->blank > 0) {
                $list->loose = true;
            }
        } elseif ($this->leaf === null && $this->depth + 2 <= Tables::BLOCK_DEPTH) {
            $this->closeTo($owner);
            $list = $this->newList($j, $c);
        } else {
            return false;
        }
        $item = new Frame(Frame::ITEM, $j);
        $item->markerCol = $c - $this->base;
        $item->contentCol = $item->markerCol + 2;
        $item->end = $j + 1;
        $list->items++;
        $this->push($item);
        $p = new Frame(Frame::PARAGRAPH, $k);
        $p->end = $this->le;
        $p->spans = [$k, $p->end];
        $p->n = 1;
        $this->leaf = $p;
        $this->i = $k;
        $this->col = $c + 2;

        return true;
    }

    /**
     * The list a bullet marker without attributes opens (openMarker()).
     *
     * @param int $j
     * @param int $c
     *
     * @return \MarkupCarve\Carve\Block\Frame
     */
}
