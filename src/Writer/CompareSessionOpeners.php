<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * Opener positions in writer comparisons.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait CompareSessionOpeners
{
    // The sources parsed with positions; tests hold their number.
    public int $positionedReads = 0;

    /**
     * The positioned reads of a window of a group (`Check\InlineWindows`), not of the group itself.
     */
    public int $windowReads = 0;

    /**
     * C2-W-125, case one, C2-W-088: the brace that ends the content of a braced node reads with the node's closing mark
     * as a braced opener, so the node reads on. That is a repair of the tree's own node, which reports no kind.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     * @param int $offset
     */
    private function readsIntoCloser(Node $tree, string $path, int $offset): bool
    {
        $cut = strrpos($path, '/children/');
        if ($cut === false) {
            return false;
        }
        $owner = $tree;
        foreach (explode('/', trim(substr($path, 0, $cut), '/')) as $key) {
            if ($key !== '' && $owner !== null) {
                $owner = $this->read->step($owner, $key);
            }
        }
        if (!$owner instanceof Node || !$this->read->isAny($owner, self::CLOSING_MARK_NODES)) {
            return false;
        }
        $children = $this->read->childList($owner);
        $index = (int)substr($path, $cut + 10);
        $text = $children[$index] ?? null;
        $value = $text instanceof ReadonlyText ? $this->read->value($text) : '';

        return $index === count($children) - 1 && $offset === strlen($value) - 1 && $value[$offset] === Marks::LBRACE;
    }

    /**
     * C2-W-088, C2-W-090: an ordered marker reports its delimiter, the line kind it is escaped at.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param string $source
     * @param int $start
     *
     * @return int
     */
    private function orderedShift(NodeType $type, string $source, int $start): int
    {
        if ($type !== NodeType::ListItem) {
            return 0;
        }
        $digits = strspn($source, Position::ORDERED_PREFIX, $start);

        return $digits > 0 && isset(Shape::ORDERED[$source[$start + $digits] ?? '']) ? $digits : 0;
    }

    /**
     * Where in a reported node its opener takes the backslash, counted from its first character.
     */
    private function openerShift(Node $node, NodeType $type): int
    {
        // C2-W-125 case five: an inline footnote is kept from forming by its bracket, not its caret. C2-W-090: so is
        // an image whose bracket is text; one whose bracket opens a node takes the backslash on its `!`.
        // C2-W-090, C2-W-099: a literal or a math span takes the backslash on its backtick, behind its sigils, and a
        // hyphen run before its second hyphen.
        return match ($type) {
            NodeType::InlineFootnote, NodeType::Image, NodeType::LiteralInline => 1,
            NodeType::SmartPunctuation => (int)($node instanceof SmartPunctuation
                && in_array($node->kind, [SmartPunctuationKind::EnDash, SmartPunctuationKind::EmDash], true)),
            NodeType::Math => $node instanceof Math && $node->display ? 2 : 1,
            default => 0,
        };
    }
}
