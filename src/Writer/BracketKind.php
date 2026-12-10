<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088, C2-W-125 (carve#6656): a `]` in the text of a bracketed node takes its case-five backslash only after the
 * round that reads the bare form, where it can pair with a bracket before the node, so that round still reports the
 * kind `[` and escapes every potential opener of it in the leaf. Kept out of `RepairPlanner` so that it is loaded only
 * where a round reports a `[`.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class BracketKind
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BRACKETED = [NodeType::Link, NodeType::Image, NodeType::Span, NodeType::InlineFootnote];

    /**
     * Whether the reported `[` at `$at` of the text at `$path` gives the inline kind: not inside a bracketed node
     * (C2-W-094), and not a definition label at the start of a line, which is a line kind.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     * @param string $value
     * @param int $at
     *
     * @return bool
     */
    public static function expands(NodeRead $read, Node $tree, string $path, string $value, int $at): bool
    {
        $node = $tree;
        $siblings = [];
        $part = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($node instanceof Node && $read->isAny($node, self::BRACKETED)) {
                return false;
            }
            $siblings = $node;
            $node = $read->step($node, $part) ?? [];
        }
        $index = (int)$part;
        $previous = NodeType::SoftBreak;
        if ($at === 0 && $index > 0) {
            $sibling = $read->step($siblings, (string)($index - 1));
            $previous = $sibling instanceof Node ? $read->kind($sibling) : null;
        }
        $lineStart = $at > 0 ? $value[$at - 1] === "\n" : $previous === NodeType::SoftBreak || $previous === NodeType::HardBreak;

        return !$lineStart || preg_match('/\G\[[^\]\n]*\]:/', $value, $m, 0, $at) !== 1;
    }
}
