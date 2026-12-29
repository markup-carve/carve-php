<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;

/**
 * The blocks that write nothing, and the bodies that hold only those or start with them (C2-W-057, C2-W-117).
 *
 * @internal
 */
final readonly class BlankBlocks
{
    private LineStarts $bodyStarts;

    /**
     * The rules for a heading that opens a body.
     */
    private LineStarts $openerStarts;

    public function __construct(NodeRead $read)
    {
        $this->bodyStarts = new LineStarts($read, false, true);
        $this->openerStarts = new LineStarts($read, true, true);
    }

    /**
     * Whether `$node` is an item, a description or a footnote whose first paragraph opens with content. Most do, and none of
     * them is empty or opens with a blank, so this spares them the full look.
     */
    public function opensWithContent(Node $node): bool
    {
        if (!$node instanceof ListItem && !$node instanceof DefinitionDescription && !$node instanceof Footnote) {
            return false;
        }
        $first = $node->children[0] ?? null;

        return $first instanceof Paragraph && $first->children !== [] && !$this->bodyStarts->mayOpenBlank($first->children);
    }

    public function isEmptyNote(Node $node): bool
    {
        return $node instanceof Footnote && $this->areBare($node->children, $this->crLinesIn($node));
    }

    /**
     * Whether `$node` is an item, a description or a term that is left with no content.
     */
    public function isEmpty(Node $node): bool
    {
        return match (true) {
            $node instanceof DefinitionTerm => $this->bodyStarts->areBlank($node->children),
            $node instanceof ListItem, $node instanceof DefinitionDescription => $this->areBare($node->children),
            default => false,
        };
    }

    /**
     * Whether each of the blocks writes nothing.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param \MarkupCarve\Carve\Writer\CrLines $crLines
     */
    private function areBare(array $blocks, CrLines $crLines = CrLines::Blank): bool
    {
        foreach ($blocks as $block) {
            if (!$this->isBare($block, $crLines)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Which lines of one CR stay in the body `$node`. No comment stands in for the content of a note (C2-W-057), so the marker
     * of a heading stays there, and an attribute line where nothing else keeps the note.
     */
    private function crLinesIn(Node $node): CrLines
    {
        if (!$node instanceof Footnote) {
            return CrLines::Blank;
        }

        return $this->areBare($node->children, CrLines::StayInHeading) ? CrLines::StayUnderAttributes : CrLines::StayInHeading;
    }

    /**
     * Whether the attribute line of the blank `$node` is written.
     */
    private function keepsAttributes(Paragraph $node): bool
    {
        return ($node->attrs !== null || $node->lang !== null)
            && ($this->bodyStarts->holdsCr($node->children) || $this->bodyStarts->holdsOmitted($node->children));
    }

    /**
     * Whether `$block` writes nothing.
     */
    private function isBare(BlockContent $block, CrLines $crLines): bool
    {
        return match (true) {
            $block instanceof Paragraph => $block->caption === null && $this->bodyStarts->areBlank($block->children)
                && !($crLines->staysUnderAttributes() && $this->keepsAttributes($block)),
            $block instanceof Heading => $this->openerStarts->areBlank($block->children)
                && !($crLines->staysInHeading() && $this->openerStarts->holdsCr($block->children)),
            $block instanceof ListNode, $block instanceof DefinitionList => $block->children === [],
            default => ($inner = $this->unwrapped($block)) !== null && $this->areBare($inner, $crLines),
        };
    }

    /**
     * The blocks that the writer writes in the place of `$block`, null where it has a form of its own.
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>|null
     */
    private function unwrapped(?BlockContent $block): ?array
    {
        return match (true) {
            $block instanceof Section => $block->children,
            $block instanceof BlockExtension && $block->source === null => $block->fallback,
            default => null,
        };
    }

    /**
     * Whether `$node` holds only blank lines, so that no text stands below its attribute line.
     */
    public function isBlankText(Paragraph $node): bool
    {
        return $this->bodyStarts->areBlank($node->children);
    }

    /**
     * What opens the item, description or footnote `$node`, null for any other node and where the body is empty.
     */
    public function opening(Node $node): ?BodyOpening
    {
        if (!$node instanceof ListItem && !$node instanceof DefinitionDescription && !$node instanceof Footnote) {
            return null;
        }
        $counts = [];
        $crLines = $this->crLinesIn($node);
        $blocks = $node->children;
        do {
            $count = 0;
            while (isset($blocks[$count]) && $this->isBare($blocks[$count], $crLines)) {
                $count++;
            }
            $first = $blocks[$count] ?? null;
            $counts[] = $count;
            $blocks = $this->unwrapped($first);
        } while ($blocks !== null);

        return $first === null ? null : new BodyOpening($counts, $first, $this->startsWithBreak($first));
    }

    private function startsWithBreak(BlockContent $block): bool
    {
        return match (true) {
            $block instanceof Heading => $this->openerStarts->opensWithBreak($block->children),
            $block instanceof Paragraph => $this->bodyStarts->opensWithBreak($block->children),
            default => false,
        };
    }
}
