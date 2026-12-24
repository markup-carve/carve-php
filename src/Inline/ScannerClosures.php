<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use function array_slice;
use function count;
use function is_int;
use function ord;
use function strlen;

/**
 * Internal scanner stage.
 *
 * @internal
 */
trait ScannerClosures
{
    /**
     * C2-I-006: a closing bracket pairs with the nearest open one.
     *
     * @param int $i
     *
     * @return int
     */
    private function closeBracket(int $i): int
    {
        $this->altImages?->closeBracket(count($this->frames) - 1);
        if ($this->frames === []) {
            return -1;
        }
        $frame = new BracketFrame(...array_pop($this->frames));
        $kind = $frame->kind;
        $start = $frame->start;
        $this->dropTextNoteFloors();
        $this->reading?->close($i, count($this->frames));
        if ($kind === self::F_FOOTNOTE) {
            $this->closeNote($start, $i);
        }
        $lastBrace = count($this->openBraces) - 1;
        while ($lastBrace >= 0 && $this->openBraces[$lastBrace][1] > $start) {
            array_pop($this->openBraces);
            $lastBrace--;
        }
        if ($kind === self::F_FOOTNOTE || $kind === self::F_EXTENSION) {
            $type = $kind === self::F_FOOTNOTE ? NodeType::InlineFootnote : NodeType::InlineExtension;
            $node = $this->node($type, $start, $i + 1);
            if ($kind === self::F_EXTENSION) {
                $node->name = $frame->name;
            }

            $end = $this->form($frame, $node, $i, $i + 1);
            if ($kind === self::F_FOOTNOTE && $this->notes?->mayClose($start) === false) {
                $this->referencesToText($this->tok, count($this->tok) - 1);
            }

            return $kind === self::F_EXTENSION ? $this->emptyBlocks($node, $end) : $end;
        }

        return $this->closePair($frame, $i);
    }

    /**
     * C2-I-089: in the content of a note, at any depth, a footnote reference is text. Only a note that first forms in a
     * pass has read one, and that pass stands where it was the last one within the bound.
     *
     * @param array<int, array<mixed>> $tokens
     * @param int $from The first token to look at.
     */
    private function referencesToText(array &$tokens, int $from): void
    {
        $count = count($tokens);
        for ($number = $from; $number < $count; $number++) {
            [$type, $node, $start, $end] = $tokens[$number];
            if ($type !== self::NODE || !$node instanceof InlineBuilder || !is_int($start) || !is_int($end)) {
                continue;
            }
            $content = $tokens[$number][5] ?? null;
            if ($node->kind === NodeType::FootnoteRef) {
                $tokens[$number] = [self::TEXT, substr($this->t, $start, $end - $start), $start, $end, true];
            } elseif ($content instanceof TokenList) {
                $this->referencesToText($content->list, 0);
            }
        }
    }

    /**
     * Closes an ordinary pair or an image. C2-I-077: the image's own label stands behind its alt text.
     */
    private function closePair(BracketFrame $frame, int $close): int
    {
        if ($this->capTracking) {
            $this->pairCloses[] = $close;
        }
        if ($frame->kind === self::F_IMAGE) {
            $this->altImages?->closeImage($frame->start);
        }
        $end = $this->pair($frame, $close);
        $this->altImages?->closed();

        return $end;
    }

    /**
     * C2-I-040: the end of an inline extension behind the empty attribute blocks glued to it.
     */
    private function emptyBlocks(InlineBuilder $node, int $end): int
    {
        while (($this->t[$end] ?? '') === '{') {
            $after = AttributeParser::read($this->t, $end, $this->lineEnd($end), new Attrs(), true, $this->attributeMemo());
            if ($after <= $end || strspn($this->t, ' ', $end + 1, $after - $end - 2) !== $after - $end - 2) {
                break;
            }
            $node->end = $this->c->src($after);
            $this->tok[count($this->tok) - 1][3] = $after;
            $this->textStart = $after;
            $end = $after;
        }

        return $end;
    }

    /**
     * Forms a bracket construct: the tokens of its content move into it.
     *
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param int $close Offset of the closing bracket.
     * @param int $end
     * @param bool $bang C2-I-074: the `!` of the opener stays as text before the node.
     *
     * @return int
     */
    private function form(BracketFrame $frame, InlineBuilder $node, int $close, int $end, bool $bang = false): int
    {
        $this->capDelims = $frame->capDelims;
        $this->capPoison = $frame->capPoison;
        $this->flush($close);
        $inner = array_slice($this->tok, $frame->tokenIndex + 1);
        for ($k = count($this->tok) - 1; $k >= $frame->tokenIndex; $k--) {
            array_pop($this->tok);
        }
        $start = $frame->start;
        if ($bang) {
            $this->tok[] = [self::TEXT, '!', $start, $start + 1, false];
            $start++;
        }
        if ($node->kind === NodeType::Image) {
            $this->images = true;
            $this->formed[$frame->start] = $close;
            $this->altImages?->formImage($frame->start, $close);
        }
        $this->tok[] = [
            self::NODE, $node, $start, $end, true,
            new TokenList($node->kind === NodeType::Image ? [] : $inner, $frame->contentStart, $close),
        ];
        $this->textStart = $end;

        return $end;
    }

    /**
     * C2-I-064 to C2-I-074, C2-I-125: what is glued to the closing bracket decides the construct.
     *
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param int $i
     *
     * @return int
     */
    private function pair(BracketFrame $frame, int $i): int
    {
        $t = $this->t;
        $image = $frame->kind === self::F_IMAGE;
        $text = substr($t, $frame->contentStart, $i - $frame->contentStart);
        $next = $t[$i + 1] ?? '';
        if ($next === '(') {
            $memo = $this->memo ??= new ScanMemo();
            $memo->tails ??= new LinkTail($t, $this->n);
            $tail = $memo->tails->read($i + 1);
            if ($tail === null) {
                // C2-I-069: the pair and the parenthesis are text.
                return $i + 2;
            }
            $node = $this->node($image ? NodeType::Image : NodeType::Link, $frame->start, $tail[2]);
            $node->href = $this->cellPipes($tail[0]);
            if ($tail[1] !== null) {
                $node->tooltip = $tail[1];
            }
            if ($image) {
                $node->alt = $this->altText($text);
            }

            return $this->form($frame, $node, $i, $tail[2]);
        }
        if ($next === '[') {
            $r = $this->reference($frame, $i, $text, $image);
            if ($r !== -2) {
                return $r;
            }
        }
        if ($next === '{') {
            $attrs = new Attrs();
            $end = AttributeParser::readRun($t, $i + 1, $this->lineEnd($i + 1), $attrs, true, $this->attributeMemo());
            if ($end > 0) {
                $this->sourceIdRange($attrs);

                return $this->span($frame, $i, $end, $attrs);
            }
        }

        return $this->shortcut($frame, $i, $text, $image);
    }

    private function sourceIdRange(Attrs $attrs): void
    {
        if ($attrs->idRange !== null) {
            [$start, $end] = $attrs->idRange;
            $attrs->idRange = [$this->c->src($start), $this->c->src($end - 1) + 1];
        }
    }

    /**
     * C2-I-040, C2-I-064: a span; before it a `!` is text (C2-I-074).
     *
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param int $i
     * @param int $end
     * @param \MarkupCarve\Carve\Attrs $attrs
     *
     * @return int
     */
    private function span(BracketFrame $frame, int $i, int $end, Attrs $attrs): int
    {
        $bang = $frame->kind === self::F_IMAGE;
        $node = $this->node(NodeType::Span, $frame->start + ($bang ? 1 : 0), $end);
        $attrs->applyToBuilder($node);

        return $this->form($frame, $node, $i, $end, $bang);
    }

    /**
     * C2-I-072, C2-I-078: a full or collapsed reference; -2 when the glued bracket is no label.
     *
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param int $i
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function reference(BracketFrame $frame, int $i, string $text, bool $image): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 2] === ']') {
            $key = Chars::fold($this->cellPipes($text));
            if ($key === '') {
                return $i + 1;
            }

            return $this->refNode($frame, $i, $i + 3, $key, 'collapsed', $text, $image);
        }
        $first = $t[$i + 2] ?? '';
        if ($first === '^' || $first === '@') {
            // C2-I-078: the pair stays text, the bracket behind it is read on its own.
            return $i + 1;
        }
        $close = $this->label($i + 2);
        if ($close < 0) {
            return -2;
        }
        $key = Chars::fold($this->cellPipes(substr($t, $i + 2, $close - $i - 2)));
        if ($key === '') {
            return -2;
        }

        return $this->refNode($frame, $i, $close + 1, $key, 'full', $text, $image);
    }

    /**
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param int $i
     * @param int $end
     * @param string $key
     * @param string $form
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function refNode(BracketFrame $frame, int $i, int $end, string $key, string $form, string $text, bool $image): int
    {
        $node = $this->node($image ? NodeType::Image : NodeType::Link, $frame->start, $end);
        $node->key = $key;
        $node->namespace = 'link';
        $node->refForm = $form;
        // C2-L-049: the bracket that closes the reference.
        $node->refEnd = $this->c->src($end - 1) + 1;
        if ($image) {
            $node->alt = $this->altText($text);
        }

        return $this->form($frame, $node, $i, $end);
    }

    private function altText(string $source): string
    {
        $out = '';
        $length = strlen($source);
        for ($i = 0; $i < $length; $i++) {
            if ($source[$i] === '\\' && $i + 1 < $length) {
                $ch = ord($source[$i + 1]);
                if (($ch >= 33 && $ch <= 47) || ($ch >= 58 && $ch <= 64) || ($ch >= 91 && $ch <= 96) || ($ch >= 123 && $ch <= 126)) {
                    $i++;
                }
            }
            $out .= $source[$i];
        }

        return $out;
    }

    /**
     * C2-I-072, C2-I-101, C2-I-125: a shortcut forms only for a defined key; otherwise the pair is text. In a cell its key
     * reads an escaped pipe as a pipe (C2-B-224).
     *
     * @param \MarkupCarve\Carve\Inline\BracketFrame $frame
     * @param int $i
     * @param string $text
     * @param bool $image
     *
     * @return int
     */
    private function shortcut(BracketFrame $frame, int $i, string $text, bool $image): int
    {
        $key = Chars::fold($this->cellPipes($text));
        if ($key === '' || $key[0] === '@' || !isset($this->ctx->linkKeys[$key])) {
            return -1;
        }

        return $this->refNode($frame, $i, $i + 1, $key, 'shortcut', $text, $image);
    }
}
