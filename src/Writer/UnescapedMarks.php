<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use function count;

/**
 * The marks in content that the writer places as it is, inside an emphasis or a strong.
 *
 * @internal
 */
final readonly class UnescapedMarks
{
    private NodeRead $read;

    public function __construct(private CompareSession $compare)
    {
        $this->read = new NodeRead();
    }

    /**
     * C2-W-069, C2-I-048: raw citations, abbreviation keys, ruby and fallbacks take no escape, so a mark in them can
     * close the bare pair around them. The parts join in the source, so the written content decides (carve#8524). Where the braced form
     * closes early too, the pair stays bare.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param string $inner Written content that holds `$mark`.
     * @param string $mark
     */
    public function closeEarly(Node $node, NodeType $type, string $inner, string $mark): bool
    {
        return $this->holdsUnescaped($node)
            && !$this->readsAsOnePair($type, $mark . $inner . $mark)
            && $this->readsAsOnePair($type, '{' . $mark . $inner . $mark . '}');
    }

    /**
     * Whether a node at any depth holds content that is written as it is.
     */
    private function holdsUnescaped(Node $node): bool
    {
        foreach ($this->read->childList($node) as $child) {
            $unescaped = $child instanceof Abbreviation || $child instanceof CitationGroup
                || $child instanceof Ruby || $child instanceof SmallCaps
                || ($child instanceof InlineExtension && str_contains($child->name, Position::QUALIFIED_NAME_SEPARATOR));
            if ($unescaped || $this->holdsUnescaped($child)) {
                return true;
            }
        }

        return false;
    }

    private function readsAsOnePair(NodeType $type, string $source): bool
    {
        $children = $this->compare->unpositioned($source . "\n")->children;
        $first = $children[0] ?? null;

        return count($children) === 1 && $first instanceof Paragraph && count($first->children) === 1
            && $first->children[0]->type() === $type;
    }
}
