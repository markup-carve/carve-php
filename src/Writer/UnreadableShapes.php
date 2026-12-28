<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: shapes that no source reads back as. A tree that holds one loses something on every path, so no recovery
 * write is tried for it (carve-js write-unreadable.ts).
 *
 * @internal
 */
final readonly class UnreadableShapes
{
    /**
     * @var array<string, true> The blocks that hold blocks, whose children are always written in their place.
     */
    private const BLOCKS = [
        NodeType::ListNode->value => true,
        NodeType::ListItem->value => true,
        NodeType::BlockQuote->value => true,
        NodeType::Div->value => true,
        NodeType::DefinitionList->value => true,
        NodeType::DefinitionDescription->value => true,
        NodeType::Table->value => true,
        NodeType::TableHead->value => true,
        NodeType::TableBody->value => true,
        NodeType::TableRow->value => true,
        NodeType::TableCell->value => true,
        NodeType::LineBlock->value => true,
    ];

    /**
     * @var array<string, true> The holders of inline content whose first and last line the parser trims.
     */
    private const TRIMMED = [
        NodeType::Paragraph->value => true,
        NodeType::Heading->value => true,
        NodeType::Line->value => true,
        NodeType::CellParagraph->value => true,
        NodeType::DefinitionTerm->value => true,
    ];

    /**
     * @var array<string, true>
     */
    private const INLINES = [
        NodeType::Emphasis->value => true,
        NodeType::Strong->value => true,
        NodeType::Highlight->value => true,
        NodeType::Subscript->value => true,
        NodeType::Superscript->value => true,
        NodeType::Strike->value => true,
        NodeType::Insert->value => true,
        NodeType::Delete->value => true,
        NodeType::Span->value => true,
        NodeType::Link->value => true,
        NodeType::InlineFootnote->value => true,
    ];

    /**
     * @var string A line that the parser takes as a fence also inside a code span of a line block (C2-B-123).
     */
    private const STANZA_FENCE = '/\n[ \t]*(?:%{3,}|:{3,}[ \t]*\r?\n)/';

    /**
     * Whether `$document` holds a shape that no parse gives.
     */
    public function in(Document $document): bool
    {
        $read = new NodeRead();
        $pending = [];
        foreach ($read->childList($document) as $block) {
            $pending[] = [$block, false];
        }
        while ($pending !== []) {
            [$node, $inLine] = array_pop($pending);
            if ($this->isBlankLeaf($node)) {
                return true;
            }
            $type = $node->type()->value;
            if (!isset(self::BLOCKS[$type]) && !$this->holdsInlines($type)) {
                continue;
            }
            $children = array_values($read->childList($node));
            $inLine = $inLine || $node instanceof Line;
            if ($this->holdsUnreadable($node, $children, $inLine)) {
                return true;
            }
            foreach ($children as $child) {
                $pending[] = [$child, $inLine];
            }
        }

        return false;
    }

    private function holdsInlines(string $type): bool
    {
        return isset(self::TRIMMED[$type]) || isset(self::INLINES[$type]);
    }

    /**
     * An inline value holds no blank line, which ends the paragraph around it.
     */
    private function isBlankLeaf(Node $node): bool
    {
        return ($node instanceof Code || $node instanceof LiteralInline || $node instanceof Math)
            && preg_match('/\n[ \t]*\r?\n/', $node->value) === 1;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     * @param bool $inLine Whether `$node` stands in a line of a line block or is one.
     */
    private function holdsUnreadable(Node $node, array $children, bool $inLine): bool
    {
        $type = $node->type()->value;
        if (!$this->holdsInlines($type)) {
            // A description needs a term above it.
            return $node instanceof DefinitionList && ($children[0] ?? null) instanceof DefinitionDescription;
        }
        if (isset(self::TRIMMED[$type]) && $this->trimsEdge($node, $children)) {
            return true;
        }
        $last = count($children) - 1;
        $end = $last;
        while ($node instanceof Line && $end > 0 && $this->isBlankText($children[$end])) {
            $end--;
        }
        foreach ($children as $at => $child) {
            if (
                ($at < $last && $this->neverFollows($node, $child, $children[$at + 1]))
                || ($inLine && $this->breaksLine($child, $node instanceof Line && $at >= $end))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parser drops a line end at either edge and the blanks in front, and a comment line that starts a paragraph is
     * a block.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     */
    private function trimsEdge(Node $node, array $children): bool
    {
        $first = $children[0] ?? null;
        if ($first instanceof SoftBreak || ($children[count($children) - 1] ?? null) instanceof SoftBreak) {
            return true;
        }
        if ($first instanceof Text) {
            // A line keeps its blanks, and so does a cell of a delimited table.
            return !$node instanceof Line && !$node instanceof CellParagraph && !$this->isBlankText($first)
                && (str_starts_with($first->value, ' ') || str_starts_with($first->value, "\t"));
        }

        return $node instanceof Paragraph && $this->isLineComment($first);
    }

    /**
     * Two soft breaks make a blank line, two bare code spans join, and a line comment runs to the end of its line. The
     * next line of a table cell can follow its comment at once.
     */
    private function neverFollows(Node $parent, Node $node, Node $next): bool
    {
        if ($this->isLineComment($node)) {
            return isset(self::TRIMMED[$parent->type()->value]) && !$parent instanceof CellParagraph
                && !$next instanceof SoftBreak && !$next instanceof HardBreak && !$this->isBlankText($next);
        }
        if ($node instanceof Code) {
            return $next instanceof Code && $node->attrs === null;
        }

        return $node instanceof SoftBreak && $next instanceof SoftBreak;
    }

    /**
     * A line of a line block holds no line end, and a hard break only at its end.
     */
    private function breaksLine(Node $node, bool $last): bool
    {
        if ($node instanceof Code || $node instanceof Math) {
            return str_contains($node->value, "\n") && preg_match(self::STANZA_FENCE, $node->value) !== 1;
        }

        return $node instanceof SoftBreak || ($node instanceof HardBreak && !$last);
    }

    /**
     * A text that a trimmed line end can leave out, so what stands beside it can meet.
     */
    private function isBlankText(Node $node): bool
    {
        return $node instanceof Text && trim($node->value, " \t\r") === '';
    }

    private function isLineComment(?Node $node): bool
    {
        return $node instanceof Comment && $node->form === CommentForm::Line;
    }
}
