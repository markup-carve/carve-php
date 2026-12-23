<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use function count;
use function in_array;
use function strlen;

/**
 * Column-0 plus attachment for the block parser (C2-B-240 to C2-B-253). A region line is read with the host's
 * continuation prefix as virtual columns, so offsets stay authored and no line is copied.
 *
 * @internal
 */
trait PlusLines
{
    private ?PlusPending $plus = null;

    private ?PlusRegion $region = null;

    private bool $virtual = false;

    private function resetPlus(): void
    {
        $this->plus = null;
        $this->region = null;
        $this->virtual = false;
        $this->plusEvents = [];
    }

    /**
     * Whether the line was taken by a pending plus or is a plus line that now waits (C2-B-242, C2-B-243).
     *
     * @param int $ls
     * @param int $le
     *
     * @return bool
     */
    private function plusLine(int $ls, int $le): bool
    {
        $p = $this->plus;
        if ($p !== null) {
            return $p->marker ? $this->markerNext($p, $ls, $le) : $this->standaloneNext($p, $ls, $le);
        }
        if (
            $this->region !== null || $ls === $le || $this->source[$ls] !== '+'
            || LineShapes::trimEnd($this->source, $ls + 1, $le) !== $ls + 1
        ) {
            return false;
        }

        return $this->standalone($ls, $le);
    }

    private function standalone(int $ls, int $le): bool
    {
        // C2-B-242: an open body has its turn first. An open stanza takes the plus as a lazy line (C2-B-024); a fence,
        // comment or line block body takes no other line its containers do not own, so the plus is tested.
        $leaf = $this->leaf;
        if ($leaf !== null && $leaf->kind === Frame::LINE_BLOCK && $this->stanzaOpen($leaf)) {
            return false;
        }
        $top = count($this->stack) - 1;
        $host = $this->stack[$top];
        $reason = null;
        $first = str_starts_with($this->source, "\u{FEFF}") ? 3 : 0;
        if ($ls <= $first) {
            $reason = PlusEvent::OTHER;
        } elseif ($this->blankAbove($ls)) {
            $reason = PlusEvent::BLANK_ABOVE;
        } elseif ($host->kind !== Frame::ITEM && $host->kind !== Frame::QUOTE) {
            $reason = PlusEvent::OTHER;
        }
        if ($reason !== null) {
            if ($this->insideItemOrQuote()) {
                $this->refusedEvent(false, $ls, $le, $ls, $reason);
            }

            return false;
        }
        $this->plus = new PlusPending(false, $top, $ls, $le, $ls);

        return true;
    }

    private function standaloneNext(PlusPending $p, int $ls, int $le): bool
    {
        $s = $this->source;
        $this->ls = $ls;
        $this->le = $le;
        $j = $ls + strspn($s, " \t", $ls, $le - $ls);
        if ($j >= $le) {
            return $this->refuse($p, PlusEvent::NEXT_BLANK);
        }
        if ($this->commentOnly($j)) {
            if ($this->regionMarker($j)) {
                return $this->refuse($p, PlusEvent::OTHER);
            }
            $p->comments[] = [$ls, $le];

            return true;
        }
        if ($j !== $ls) {
            return $this->refuse($p, PlusEvent::NEXT_INDENTED);
        }
        $this->plus = null;
        $event = new PlusEvent(false, $p->ls, $p->le, $p->at);
        $this->plusEvents[] = $event;
        $this->endLeftBody($p->host, $event);
        // C2-B-245: the plus reads as a blank line in its host, inside an open fence or comment body too.
        $leaf = $this->leaf;
        if ($leaf !== null && isset(self::OPAQUE[$leaf->kind])) {
            $this->bodyBlankLine($leaf, $p->ls);
        } else {
            $this->blankLine($p->host);
        }
        $this->region = new PlusRegion($this->stack, $p->host, $event);
        $this->region->closedAtStart = $this->closed;
        foreach ($p->comments as [$a, $b]) {
            $this->feed($a, $b);
        }

        return false;
    }

    /**
     * C2-B-256: a plus ends the open code fence or comment block that opened left of its item's content column. Read on,
     * each line of the body would hold prefix spaces that no source byte holds.
     */
    private function endLeftBody(int $host, PlusEvent $event): void
    {
        $leaf = $this->leaf;
        // C2-B-123: a comment block of a line block ends alone; the line block goes on.
        $body = $leaf->lineComment ?? $leaf;
        $item = $this->stack[$host];
        if (
            $leaf === null || ($body->kind !== Frame::CODE && $body->kind !== Frame::COMMENT_BLOCK)
            || $item->kind !== Frame::ITEM || $body->openCol >= $item->contentCol
        ) {
            return;
        }
        $body->plusEnded = true;
        $event->closer = str_repeat($body->kind === Frame::CODE ? '`' : '%', $body->level);
        if ($leaf === $body) {
            $this->closeLeaf();

            return;
        }
        $leaf->hiddenComments[] = $body;
        $leaf->lineComment = null;
        $leaf->end = max($leaf->end, $body->end);
    }

    /**
     * An empty body line at `$at` that every open container carries (C2-B-245, C2-B-113).
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param int $at
     *
     * @return void
     */
    private function bodyBlankLine(Frame $f, int $at): void
    {
        $this->ls = $at;
        $this->le = $at;
        $this->i = $at;
        $this->col = 0;
        $this->base = 0;
        $this->stripI = -1;
        $this->opaqueLine($f);
    }

    private function markerNext(PlusPending $p, int $ls, int $le): bool
    {
        $s = $this->source;
        $this->ls = $ls;
        $this->le = $le;
        $j = $ls + strspn($s, " \t", $ls, $le - $ls);
        $reason = null;
        if ($j >= $le) {
            $reason = PlusEvent::NEXT_BLANK;
        } elseif ($j !== $ls) {
            $reason = PlusEvent::NEXT_INDENTED;
        } elseif ($this->commentOnly($j)) {
            $reason = $this->regionMarker($j) ? PlusEvent::OTHER : PlusEvent::COMMENT;
        } elseif (
            ($s[$j] === '{' && LineShapes::attributeLine($s, $j, $le, new Attrs()))
            || $this->continuesList($p->host, $ls, $le)
        ) {
            $reason = PlusEvent::OTHER;
        }
        if ($reason !== null) {
            return $this->refuse($p, $reason);
        }
        $this->plus = null;
        $event = new PlusEvent(true, $p->ls, $p->le, $p->at);
        $this->plusEvents[] = $event;
        $region = new PlusRegion($this->stack, $p->host, $event);
        $region->closedAtStart = $this->closed;
        $this->region = $region;
        $event->lines[] = [$ls, $le];
        // C2-B-252: the next line is read behind the marker, as the merged marker line.
        $this->lineAt($ls, $le, $ls, $p->col, $p->base);
        $task = $p->acceptsTask ? Markers::taskAt($s, $ls, $le) : null;
        if ($task !== null) {
            $region->hostFrame->task = $task;
            $this->i += 4;
            $this->col += 4;
            $this->skipWs($this->i, $this->col);
        }
        $this->openLine($p->host, $this->i, $this->col);
        $this->blank = 0;
        $this->detectTarget($region);

        return true;
    }

    /**
     * C2-B-244: a refused plus reads as it would without plus attachment, then the lines it waited across.
     *
     * @param \MarkupCarve\Carve\Block\PlusPending $p
     * @param string $reason
     *
     * @return bool
     */
    private function refuse(PlusPending $p, string $reason): bool
    {
        $this->plus = null;
        $this->refusedEvent($p->marker, $p->ls, $p->le, $p->at, $reason);
        if ($p->marker) {
            $this->lineAt($p->ls, $p->le, $p->content, $p->col, $p->base);
            $this->openLine($p->host, $p->content, $p->col);
            $this->blank = 0;
        } else {
            $this->feed($p->ls, $p->le);
        }
        foreach ($p->comments as [$a, $b]) {
            $this->feed($a, $b);
        }

        return false;
    }

    private function plusAtEnd(): void
    {
        if ($this->plus !== null) {
            $this->refuse($this->plus, PlusEvent::OTHER);
        }
    }

    private function refusedEvent(bool $marker, int $ls, int $le, int $at, string $reason): void
    {
        $event = new PlusEvent($marker, $ls, $le, $at);
        $event->refused = $reason;
        $this->plusEvents[] = $event;
    }

    /**
     * C2-B-241: an item whose marker-line content is exactly `+` waits for its next line.
     *
     * @param int $content
     * @param \MarkupCarve\Carve\Block\Marker $marker
     *
     * @return bool
     */
    private function markerPlus(int $content, Marker $marker): bool
    {
        $s = $this->source;
        if (
            $this->region !== null || $this->plus !== null || $content >= $this->le || $s[$content] !== '+'
            || LineShapes::trimEnd($s, $content + 1, $this->le) !== $content + 1
        ) {
            return false;
        }
        $p = new PlusPending(true, count($this->stack) - 1, $this->ls, $this->le, $content);
        $p->col = $this->col;
        $p->base = $this->base;
        $p->content = $content;
        $p->acceptsTask = $content === $marker->taskAt;
        $this->plus = $p;

        return true;
    }

    /**
     * C2-B-246 to C2-B-250: one line while an attachment region is open.
     *
     * @param int $ls
     * @param int $le
     *
     * @return void
     */
    private function regionLine(int $ls, int $le): void
    {
        $r = $this->region;
        assert($r !== null);
        $j = $ls + strspn($this->source, " \t", $ls, $le - $ls);
        if (!$this->regionBodyTakes($r, $ls, $le) && ($j >= $le || ($r->target !== null && $this->continuesList($r->host, $ls, $le)))) {
            $this->endRegion($ls, $le);

            return;
        }
        $r->event->lines[] = [$ls, $le];
        $leaf = $this->leaf;
        $this->virtual = true;
        $this->line($ls, $le);
        $this->virtual = false;
        if ($leaf !== null && $leaf === $this->leaf) {
            $r->event->literal[$ls] = true;
        }
        if ($this->region === $r && $r->target === null) {
            $this->detectTarget($r);
        }
    }

    /**
     * Ends the region before the line, which is then read without the prefix (C2-B-250).
     *
     * @param int $ls
     * @param int $le
     *
     * @return void
     */
    private function endRegion(int $ls, int $le): void
    {
        $r = $this->region;
        assert($r !== null);
        $this->region = null;
        $this->virtual = false;
        $last = array_key_last($r->event->lines);
        if ($last !== null && $r->event->lines[$last][0] === $ls) {
            array_pop($r->event->lines);
        }
        if (!$this->plusLine($ls, $le)) {
            $this->feed($ls, $le);
        }
    }

    private function detectTarget(PlusRegion $r): void
    {
        if (count($this->stack) - 1 > $r->host) {
            $r->target = $this->stack[$r->host + 1];
        } elseif ($this->leaf !== null) {
            $r->target = $this->leaf;
        } elseif ($this->closed !== null && $this->closed !== $r->closedAtStart) {
            $r->target = $this->closed;
        }
    }

    /**
     * C2-B-248: an open fence, comment, line block or div body of the region takes the lines its containers own, and a
     * comment block its closer.
     *
     * @param \MarkupCarve\Carve\Block\PlusRegion $r
     * @param int $ls
     * @param int $le
     *
     * @return bool
     */
    private function regionBodyTakes(PlusRegion $r, int $ls, int $le): bool
    {
        $leaf = $this->leaf;
        $top = count($this->stack) - 1;
        $opaque = $leaf !== null && isset(self::OPAQUE[$leaf->kind]);
        $div = $r->host + 1;
        while ($div <= $top && $this->stack[$div]->kind !== Frame::DIV) {
            $div++;
        }
        if (!$opaque && $div > $top) {
            return false;
        }
        $this->virtual = true;
        $this->lineAt($ls, $le, $ls, 0, 0);
        $owner = $this->matchContainers();
        $this->virtual = false;

        return $owner >= $div || ($opaque && ($owner === $top || $this->closesComment($leaf, $le)));
    }

    /**
     * C2-B-247, C2-B-250: a region marker before the target ends the region where its authored line leaves the host;
     * after the target it ends the region unless the target owns it.
     *
     * @param int $owner
     *
     * @return bool
     */
    private function regionMarkerEnds(int $owner): bool
    {
        $r = $this->region;
        assert($r !== null);
        if ($r->target !== null) {
            return $owner <= $r->host;
        }
        [$i, $col, $base, $stripI, $stripCol] = [$this->i, $this->col, $this->base, $this->stripI, $this->stripCol];
        $this->virtual = false;
        $this->i = $this->ls;
        $this->col = 0;
        $this->base = 0;
        $authored = $this->matchContainers();
        $this->virtual = true;
        [$this->i, $this->col, $this->base, $this->stripI, $this->stripCol] = [$i, $col, $base, $stripI, $stripCol];

        return $authored < $r->host;
    }

    /**
     * C2-B-249: after the target opened, a comment-only line in the host belongs to the region only while the target
     * is open or stays eligible for a caption.
     *
     * @param int $owner
     *
     * @return bool
     */
    private function commentEnds(int $owner): bool
    {
        $r = $this->region;
        assert($r !== null);
        if ($r->target === null || $owner > $r->host || in_array($r->target, $this->stack, true)) {
            return false;
        }
        $leaf = $this->leaf;
        if ($leaf !== null && !isset(self::OPAQUE[$leaf->kind])) {
            return false;
        }

        return !($this->closed === $r->target && $this->captionable($r->target));
    }

    /**
     * C2-B-250: a line that would open a block next to the target in the host ends the region, unless it is a caption
     * of the target, an item of a target list or an entry of a target description list (C2-B-249). Below three blank lines
     * a marker starts a new list, a sibling of the target (C2-B-052).
     *
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function opensBesideTarget(int $owner, int $j, int $c): bool
    {
        $r = $this->region;
        assert($r !== null);
        $target = $r->target;
        if ($target === null || $owner > $r->host) {
            return false;
        }
        if (
            LineShapes::caption($this->source, $j, $this->le) >= 0
            && ($this->captionable($target) || ($target->kind === Frame::PARAGRAPH && $this->role($target) !== null))
            && ($this->leaf === $target || $this->closed === $target || in_array($target, $this->stack, true))
        ) {
            return false;
        }
        if ($this->source[$j] === ':' && $this->descInterrupts($owner, $j, $c)) {
            return $this->blank >= Tables::LIST_END_BLANK_LINES || !$this->entryFits($owner + 1, $j);
        }
        $next = $this->stack[$owner + 1] ?? null;
        if ($next !== null && $next->kind === Frame::LIST && $next->marker !== null) {
            $m = $this->marker($j);

            return $m === null || !$this->canAppendItem($next, $m);
        }

        return true;
    }

    /**
     * C2-B-190: whether the description list at `$list` has room for the entry; a term opens no container.
     *
     * @param int $list
     * @param int $j
     *
     * @return bool
     */
    private function entryFits(int $list, int $j): bool
    {
        return $this->source[$j + 1] === ':' || count($this->stack) - 1 > $list || $this->depth < Tables::BLOCK_DEPTH;
    }

    /**
     * C2-B-015: whether the line, read without a prefix, is a marker that continues the list of the item at `$item`.
     *
     * @param int $item
     * @param int $ls
     * @param int $le
     *
     * @return bool
     */
    private function continuesList(int $item, int $ls, int $le): bool
    {
        $list = $this->stack[$item - 1] ?? null;
        if ($this->stack[$item]->kind !== Frame::ITEM || $list === null || $list->marker === null) {
            return false;
        }
        $this->lineAt($ls, $le, $ls, 0, 0);
        if ($this->matchContainers() !== $item - 2) {
            return false;
        }
        $j = $this->i;
        $c = $this->col;
        $this->skipWs($j, $c);
        if ($j >= $le) {
            return false;
        }
        $m = $this->marker($j);

        return $m !== null && Markers::matches($list->marker, $m);
    }

    private function lineAt(int $ls, int $le, int $i, int $col, int $base): void
    {
        $this->markerAt = -1;
        $this->ls = $ls;
        $this->le = $le;
        $this->i = $i;
        $this->col = $col;
        $this->base = $base;
        $this->stripI = -1;
    }

    /**
     * Places the line behind the virtual prefix of the region, with the host and its ancestors matched (C2-B-251).
     *
     * @return void
     */
    private function virtualPrefix(): void
    {
        $r = $this->region;
        assert($r !== null);
        $this->i = $this->ls;
        $this->col = $r->col;
        $this->base = $r->base;
        $this->stripI = $r->stripped ? $this->ls : -1;
        $this->stripCol = $r->stripCol;
    }

    private function commentOnly(int $j): bool
    {
        $s = $this->source;

        return $s[$j] === '%' && $j + 1 < $this->le && $s[$j + 1] === '%' && ($j + 2 >= $this->le || $s[$j + 2] !== '%');
    }

    /**
     * C2-B-242: whether the line above the plus is blank or holds only quote marks.
     *
     * @param int $ls The start of the plus line.
     *
     * @return bool
     */
    private function blankAbove(int $ls): bool
    {
        $end = $ls - 1;
        $start = $end > 0 ? strrpos($this->source, "\n", $end - 1 - strlen($this->source)) : false;
        $start = $start === false ? 0 : $start + 1;

        return strspn($this->source, " \t>\r", $start, $end - $start) === $end - $start;
    }

    private function insideItemOrQuote(): bool
    {
        foreach ($this->stack as $f) {
            if ($f->kind === Frame::ITEM || $f->kind === Frame::QUOTE) {
                return true;
            }
        }

        return false;
    }
}
