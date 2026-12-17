<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * C2-W-138: locate the authored field inside its positioned owner, before canonicalization changes its bytes.
 *
 * @internal
 */
final readonly class FormatLossFields
{
    public function __construct(private string $source)
    {
    }

    /**
     * Follow the label and the raw token as LineShapes::linkDef() does. Escapes can shorten the decoded
     * destination, and a label can itself contain a closing bracket.
     */
    public function destination(ByteRange $range): ?ByteRange
    {
        $at = $range->startOffset;
        $end = $range->endOffset;
        while ($at < $end && $this->source[$at] !== '[') {
            $at += strcspn($this->source, "\n", $at, $end - $at) + 1;
        }
        $close = LineShapes::labelEnd($this->source, $at + 1, $end);
        if ($close < 0 || $close + 2 >= $end) {
            return null;
        }
        $start = $close + 2;
        $start += strspn($this->source, ' ', $start, $end - $start);

        return new ByteRange($start, $start + strcspn($this->source, " \t\n", $start, $end - $start));
    }

    public function content(Node $node, ByteRange $range): ?ByteRange
    {
        if ($node instanceof CodeBlock || $node instanceof RawBlock) {
            // The parser supplies the final LF even when source ends inside the fence.
            return $this->body($range, str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value);
        }
        if ($node instanceof Comment && $node->form === CommentForm::Block) {
            return $this->body($range, $node->value);
        }
        $value = match (true) {
            $node instanceof AbbreviationDef => $node->expansion,
            $node instanceof Comment, $node instanceof Code => $node->value,
            default => '',
        };
        if ($value === '') {
            return null;
        }
        $start = $range->startOffset;
        $at = strrpos(substr($this->source, $start, $range->endOffset - $start), $value);

        return $at === false ? null : new ByteRange($start + $at, $start + $at + strlen($value));
    }

    /**
     * The first and last content lines bound the body. Physical lines can include quote and list prefixes,
     * and a CRLF occupies two bytes where the parsed value has a single LF.
     */
    private function body(ByteRange $range, string $value): ?ByteRange
    {
        if ($value === '') {
            return null;
        }
        $lines = explode("\n", $value);
        $authored = substr($this->source, $range->startOffset, $range->endOffset - $range->startOffset);
        $end = strrpos($authored, $lines[count($lines) - 1]);
        if ($end === false) {
            return null;
        }
        $end += strlen($lines[count($lines) - 1]);
        $before = substr($authored, 0, $end);
        $physical = explode("\n", $before);
        $first = count($physical) - count($lines);
        if ($first < 1) {
            return null;
        }
        $line = $physical[$first];
        if (count($lines) > 1 && str_ends_with($line, "\r")) {
            $line = substr($line, 0, -1);
        }
        if (!str_ends_with($line, $lines[0])) {
            return null;
        }
        $offset = $range->startOffset + strlen($line) - strlen($lines[0]);
        for ($i = 0; $i < $first; $i++) {
            $offset += strlen($physical[$i]) + 1;
        }

        return new ByteRange($offset, $range->startOffset + $end);
    }
}
