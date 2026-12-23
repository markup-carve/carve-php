<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\AttributeKeyIndex;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Snippet\Syntax;
use MarkupCarve\Carve\Utf8;
use function count;
use function is_array;

/**
 * Operations of one parse session.
 *
 * @internal
 */
trait ParseSessionOpeners
{
    private function openBlock(int $j, int $c): void
    {
        $s = $this->source;
        $done = match ($s[$j]) {
            '>' => $this->openQuote($j, $c),
            '`' => $this->openCode($j, $c),
            ':' => $this->openDiv($j, $c) || $this->openLeafExtension($j),
            '%' => $this->openPercent($j, $c),
            '=', '#' => $this->openHeading($j, $c),
            '|' => $this->openTable($j),
            '*' => $this->openStar($j),
            '^' => $this->openCaption($j, $c),
            '[' => $this->openDefinition($j, $c),
            '{' => $this->openBrace($j),
            default => false,
        };
        if (!$done) {
            $this->openParagraph($j);
        }
    }

    /**
     * @param int $j
     *
     * @return void
     */
    private function openParagraph(int $j): void
    {
        $p = new Frame(Frame::PARAGRAPH, $j);
        $p->end = $this->le;
        $p->spans = [$j, $p->end];
        $p->n = 1;
        $this->take($p);
        $this->startLeaf($p);
    }

    /**
     * C2-B-031, C2-B-136.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openQuote(int $j, int $c): bool
    {
        $s = $this->source;
        if (($j + 1 < $this->le && $s[$j + 1] !== ' ') || $this->depth + 1 > Tables::BLOCK_DEPTH) {
            return false;
        }
        $quote = new Frame(Frame::QUOTE, $j);
        $quote->end = $j + 1 < $this->le ? $j + 2 : $j + 1;
        $this->take($quote);
        $this->push($quote);
        $this->i = $j;
        $this->col = $c;
        $this->matchQuote();
        if (LineShapes::trimEnd($s, $this->i, $this->le) === $this->i) {
            // C2-A-151: the empty quote owns spaces behind its final marker.
            $quote->end = $this->le;
        }
        $k = $this->i;
        $kc = $this->col;
        $this->skipWs($k, $kc);
        if ($k < $this->le) {
            $this->openLine(count($this->stack) - 1, $k, $kc);
        }

        return true;
    }

    /**
     * C2-B-108, C2-B-116, C2-B-117, C2-B-180.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openCode(int $j, int $c): bool
    {
        $info = LineShapes::codeFence($this->source, $j, $this->le);
        if ($info === null) {
            return false;
        }
        $f = new Frame(Frame::CODE, $j);
        $f->level = $info->run;
        $f->indent = $c - $this->col;
        $f->openCol = $c - $this->base;
        $f->end = $this->le;
        $syntax = $info->syntax;
        $f->syntax = $syntax;
        $f->raw = $info->raw;
        $f->title = $info->title;
        $f->label = $info->label;
        $this->takeOpener($f, $info);
        if ($f->attrs !== null && ($syntax === 'csv' || $syntax === 'tsv') && $f->attrs->exact('table') !== null) {
            $f->delimited = $syntax === 'csv' ? ',' : "\t";
        }
        $this->startLeaf($f);

        return true;
    }

    /**
     * C2-B-119, C2-B-125 to C2-B-129, C2-B-196.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openDiv(int $j, int $c): bool
    {
        $info = LineShapes::div($this->source, $j, $this->le);
        if ($info === null) {
            return false;
        }
        $run = $info->run;
        if ($info->bare && $this->closeDiv($run, $this->le)) {
            return true;
        }
        if ($this->depth + 1 > Tables::BLOCK_DEPTH) {
            return false;
        }
        $sigil = $info->sigil;
        $kind = $sigil === '|' ? Frame::LINE_BLOCK : Frame::DIV;
        $f = new Frame($kind, $j);
        $f->level = $run;
        $f->indent = $c - $this->col;
        $f->openCol = $c - $this->base;
        $f->end = $this->le;
        $this->divKind($f, $info);
        $this->takeOpener($f, $info);
        if ($kind === Frame::LINE_BLOCK) {
            $this->startLeaf($f);

            return true;
        }
        $this->push($f);

        return true;
    }

    /**
     * C2-B-255: opener attributes merge after the lines above. Only a raw format has the C2-B-105 fallback.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param \MarkupCarve\Carve\Block\Opener $info
     *
     * @return void
     */
    private function takeOpener(Frame $f, Opener $info): void
    {
        $this->take($f);
        if ($info->attributes !== null) {
            $f->attrs ??= new Attrs();
            $f->attrs->merge($info->attributes);
        }
        $at = $info->extra;
        if ($at < 0) {
            return;
        }
        $brace = $info->raw !== null && $this->source[$at] === '{'
            && AttributeParser::read($this->source, $at, $this->le, new Attrs()) > $at;
        $f->findings[] = [
            $brace && $at === $info->wordEnd
            ? 'fence-opener-fallback' : 'fence-title-syntax', $at,
        ];
    }

    /**
     * C2-B-125: a bare run closes the innermost open div it is long enough for.
     *
     * @param int $run
     * @param int $end
     *
     * @return bool
     */
    private function closeDiv(int $run, int $end): bool
    {
        for ($k = count($this->stack) - 1; $k > 0; $k--) {
            $f = $this->stack[$k];
            if ($f->kind !== Frame::DIV) {
                return false;
            }
            if ($f->level <= $run) {
                // C2-A-154: only this div has a closer; inner divs end at their last child.
                $f->end = $end;
                $f->closed = true;
                $this->closeTo($k - 1);

                return true;
            }
        }

        return false;
    }

    /**
     * C2-B-127, C2-B-128: the node a div name or sigil gives.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     * @param \MarkupCarve\Carve\Block\Opener $info
     *
     * @return void
     */
    private function divKind(Frame $f, Opener $info): void
    {
        $f->node = 'div';
        $f->title = $info->title;
        $f->label = $info->label;
        $sigil = $info->sigil;
        if ($sigil === '>') {
            $f->node = 'block_quote';

            return;
        }
        if ($sigil === '\\') {
            $f->sigilClass = 'hardbreaks';

            return;
        }
        if ($sigil === '|') {
            $f->node = 'line_block';

            return;
        }
        if ($info->name === null) {
            return;
        }
        $name = $info->name;
        $kind = Tables::DIV_NAME_KINDS[$name] ?? null;
        if ($kind === 'admonition' || $kind === 'directive') {
            $f->node = $kind;
            $f->divKind = $name;
        } elseif ($kind === 'figure_group' && $info->title === null && $info->label === null) {
            $insideGroup = false;
            foreach ($this->stack as $open) {
                if ($open->node === 'figure_group') {
                    $insideGroup = true;

                    break;
                }
            }
            if ($insideGroup) {
                $f->nameClass = 'figure';
            } else {
                $f->node = 'figure_group';
            }
        } else {
            $f->nameClass = $name;
        }
    }

    /**
     * C2-B-108: a percent run of three or more opens a comment block; `%%` after a marker is a comment (C2-B-136).
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openPercent(int $j, int $c): bool
    {
        $s = $this->source;
        $n = strspn($s, '%', $j, $this->le - $j);
        if ($n === 2) {
            $this->emitComment($j, $this->trimEnd($j));

            return true;
        }
        if ($n < 3) {
            return false;
        }
        $f = new Frame(Frame::COMMENT_BLOCK, $j);
        $f->level = $n;
        $f->indent = $c - $this->col;
        $f->openCol = $c - $this->base;
        $f->end = $this->le;
        $k = $j + $n;
        $k += strspn($s, " \t", $k, $this->le - $k);
        // C2-B-108: only the spaces and tabs before the opener text are dropped.
        if ($k < $this->le) {
            $f->spans = [$k, $this->le];
        }
        $this->take($f);
        $this->startLeaf($f);

        return true;
    }

    /**
     * C2-B-151: the offset of the text behind a heading marker run at `$j`, or -1 where the line is no heading.
     */
    private function headingContent(int $j): int
    {
        $s = $this->source;
        $n = strspn($s, $s[$j], $j, $this->le - $j);
        if ($n > 6 || $j + $n >= $this->le || $s[$j + $n] !== ' ') {
            return -1;
        }
        $k = $j + $n + 1;
        $k += strspn($s, " \t", $k, $this->le - $k);

        return $k < $this->le ? $k : -1;
    }

    /**
     * C2-B-151 to C2-B-154.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openHeading(int $j, int $c): bool
    {
        $k = $this->headingContent($j);
        if ($k < 0) {
            return false;
        }
        $f = new Frame(Frame::HEADING, $j);
        $f->level = strspn($this->source, $this->source[$j], $j, $this->le - $j);
        $f->markerCol = $c - $this->base;
        $f->end = $this->le;
        $f->spans = [$k, $f->end];
        $this->take($f);
        $this->startLeaf($f);

        return true;
    }

    /**
     * @param int $j
     *
     * @return bool
     */
    private function openTable(int $j): bool
    {
        $split = TableBuilder::split($this->source, $j, $this->le);
        if ($split === null) {
            return false;
        }
        $f = new Frame(Frame::TABLE, $j);
        $this->addRow($f, $j, $split);
        $this->take($f);
        $this->startLeaf($f);

        return true;
    }

    /**
     * A thematic break (C2-B-159) or an abbreviation definition (C2-B-084).
     *
     * @param int $j
     *
     * @return bool
     */
    private function openStar(int $j): bool
    {
        if (LineShapes::isThematic($this->source, $j, $this->le)) {
            $f = new Frame(Frame::THEMATIC, $j);
            $f->end = $this->le;
            $this->take($f);
            $this->emitLeaf($f);

            return true;
        }
        if (!$this->atDefinitionColumn($j)) {
            return false;
        }
        $def = LineShapes::abbreviationDef($this->source, $j, $this->le);
        if ($def === null) {
            return false;
        }
        $f = new Frame(Frame::ABBR_DEF, $j);
        $f->value = $def['key'];
        $f->href = $def['expansion'];
        $f->end = $this->le;
        $this->take($f);
        $this->startLeaf($f);

        return true;
    }

    /**
     * C2-B-081: a definition stands at column 0 outside every container.
     *
     * @param int $j
     *
     * @return bool
     */
    private function atDefinitionColumn(int $j): bool
    {
        return $j === $this->ls && count($this->stack) === 1;
    }

    /**
     * C2-B-146 to C2-B-149, C2-B-096.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openCaption(int $j, int $c): bool
    {
        $content = LineShapes::caption($this->source, $j, $this->le);
        if ($content < 0) {
            return false;
        }
        if ($this->pending !== null) {
            $this->flushPending();
        }
        $target = $this->closed;
        if ($target === null || $this->closedParent !== $this->stack[count($this->stack) - 1] || !$this->captionable($target)) {
            return false;
        }
        $f = new Frame(Frame::CAPTION, $j);
        $f->markerCol = $c - $this->base;
        $f->end = $this->le;
        $f->spans = [$content, $f->end];
        $f->target = $target;
        $this->startLeaf($f);

        return true;
    }

    /**
     * C2-B-147: an image, a table, a code block, a quote, a math block or a figure group.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return bool
     */
    private function captionable(Frame $f): bool
    {
        return match ($f->kind) {
            Frame::TABLE, Frame::QUOTE => true,
            Frame::CODE => $f->raw === null,
            Frame::INCLUDE => is_array($f->include['options'] ?? null) && isset($f->include['options']['code']),
            Frame::DIV => $f->node === 'block_quote' || $f->node === 'figure_group',
            Frame::PARAGRAPH => $f->role !== null,
            default => false,
        };
    }

    /**
     * C2-B-081 to C2-B-087: a footnote definition or a link definition.
     *
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openDefinition(int $j, int $c): bool
    {
        if (!$this->atDefinitionColumn($j)) {
            return false;
        }
        $s = $this->source;
        $fn = LineShapes::footnoteDef($s, $j, $this->le);
        if ($fn !== null) {
            $f = new Frame(Frame::FOOTNOTE, $j);
            $f->value = $fn['key'];
            $f->markerCol = 0;
            $f->contentCol = Utf8::columnBehind($s, $j, $fn['content'], $c);
            $f->end = $fn['content'];
            $this->take($f);
            $this->push($f);
            $this->i = $fn['content'];
            $this->col = $f->contentCol;
            $this->openLine(1, $fn['content'], $this->col);

            return true;
        }
        $def = LineShapes::linkDef($s, $j, $this->le);
        if ($def === null) {
            return false;
        }
        $f = new Frame(Frame::LINK_DEF, $j);
        $f->value = $def['key'];
        $f->href = $def['href'];
        $f->tooltip = $def['tooltip'] ?? null;
        $f->end = $this->le;
        $this->take($f);
        if (isset($def['attrs'])) {
            $f->attrs ??= new Attrs();
            $f->attrs->merge($def['attrs']);
        }
        // What a tail line may still hold: 0 a title and an attribute block, 1 an attribute block, 2 nothing.
        $f->n = isset($def['attrs']) ? 2 : (isset($def['tooltip']) ? 1 : 0);
        $this->startLeaf($f);

        return true;
    }

    /**
     * An attribute line (C2-B-090 to C2-B-102) or an include directive (C2-B-156, C2-B-201).
     *
     * @param int $j
     *
     * @return bool
     */
    private function openBrace(int $j): bool
    {
        if ($this->atDefinitionColumn($j) && $this->openSnippetDefinition($j)) {
            return true;
        }
        $attrs = new Attrs();
        $top = count($this->stack) - 1;
        if (LineShapes::attributeLine($this->source, $j, $this->le, $attrs)) {
            $end = $this->le;
            $pending = $this->pending;
            if ($pending !== null && $pending->depth === $top && $pending->attrs !== null) {
                $pending->pendingKeys ??= new AttributeKeyIndex();
                $pending->attrs->merge($attrs, $pending->pendingKeys);
                $pending->spans[] = $j;
                $pending->spans[] = $end;
                $pending->end = $end;

                return true;
            }
            $pending = new Frame(Frame::ATTR_PARAGRAPH, $j);
            $pending->attrs = $attrs;
            $pending->spans = [$j, $end];
            $pending->end = $end;
            $pending->depth = $top;
            $this->pending = $pending;
            $this->closed = null;

            return true;
        }
        // C2-B-237: a block snippet use is tested before the include directive.
        if (Syntax::isBlockUse($this->source, $j, $this->le)) {
            $f = new Frame(Frame::SNIPPET_USE, $j);
            $f->value = Syntax::useName($this->source, $j);
            $f->end = $this->le;
            // C2-B-096: a block use takes no attribute line; the pending one closes as a paragraph (C2-B-092).
            if ($this->pending !== null && $this->pending->depth === $top) {
                $this->flushPending();
            }
            $this->emitLeaf($f);

            return true;
        }
        $inc = IncludeShape::parse($this->source, $j, $this->le);
        if ($inc === null) {
            return false;
        }
        $f = new Frame(Frame::INCLUDE, $j);
        $f->include = $inc;
        $f->end = $this->le;
        $this->take($f);
        $this->emitLeaf($f);

        return true;
    }

    /**
     * C2-B-238, C2-B-239: a leaf extension line; the attribute blocks glued to its label merge after an attribute line above.
     *
     * @param int $j
     *
     * @return bool
     */
    private function openLeafExtension(int $j): bool
    {
        $parts = LineShapes::leafExtension($this->source, $j, $this->le);
        if ($parts === null) {
            return false;
        }
        $f = new Frame(Frame::LEAF_EXTENSION, $j);
        $f->value = $parts['name'];
        $f->spans = [$parts['labelStart'], $parts['labelEnd']];
        $f->end = $this->le;
        $this->take($f);
        $attrs = new Attrs();
        AttributeParser::readRun($this->source, $parts['attrsStart'], $this->le, $attrs, true);
        if (!$attrs->isEmpty()) {
            $f->attrs ??= new Attrs();
            $f->attrs->merge($attrs);
        }
        $this->emitLeaf($f);

        return true;
    }

    /**
     * C2-B-236: a snippet definition, a block of one line at column 0 outside every container.
     *
     * @param int $j
     *
     * @return bool
     */
    private function openSnippetDefinition(int $j): bool
    {
        $attrs = new Attrs();
        $marker = Syntax::marker($this->source, $j, $this->le, $attrs);
        $value = Syntax::valueStart($this->source, $this->le, $marker);
        if ($marker === null || $value < 0) {
            return false;
        }
        // An id in the attribute line above refuses the definition as one in the marker does.
        $p = $this->pending;
        if ($p !== null && $p->depth === count($this->stack) - 1 && $p->attrs?->id !== null) {
            return false;
        }
        $f = new Frame(Frame::SNIPPET_DEF, $j);
        $f->value = substr($this->source, $marker[0], $marker[1] - $marker[0]);
        $f->spans = [$value, $this->le];
        $f->end = $this->le;
        $this->take($f);
        if (!$attrs->isEmpty()) {
            $f->attrs ??= new Attrs();
            $f->attrs->merge($attrs);
        }
        $this->emitLeaf($f);

        return true;
    }

    /**
     * A line owned by the container of an open opaque leaf.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return void
     */
}
