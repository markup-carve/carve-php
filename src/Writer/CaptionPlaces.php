<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The blocks of a tree that can have a caption, in the order of the source.
 *
 * @internal
 */
final class CaptionPlaces
{
    /**
     * @var string
     */
    private const HARD_BREAKS = 'hardbreaks';

    /**
     * @var array<\MarkupCarve\Carve\Writer\CaptionPlace>
     */
    private array $found = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, true> $lost The paths of the lost nodes.
     */
    public function __construct(private readonly NodeRead $read, private readonly array $lost = [])
    {
    }

    /**
     * @return array<string, array<\MarkupCarve\Carve\Writer\CaptionPlace>> The places by the class of their block.
     */
    public function in(Document $tree): array
    {
        $this->found = [];
        $this->blocks($this->read->childList($tree), '/children', new CaptionPlace($tree, '', null));
        $places = [];
        foreach ($this->found as $place) {
            $places[$place->host::class][] = $place;
        }

        return $places;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $around What the blocks have in common.
     */
    private function blocks(array $blocks, string $path, CaptionPlace $around): void
    {
        foreach ($blocks as $at => $block) {
            $this->block($block, $path . '/' . $at, $around);
        }
    }

    private function block(Node $node, string $path, CaptionPlace $around): void
    {
        if ($this->isHost($node)) {
            $caption = $node->caption ?? null;
            $this->found[] = new CaptionPlace($node, $path, $caption, $around->isBelowLost, $around->holder, $around->hardBreaks);
        }
        if ($node instanceof Section) {
            $this->blocks($this->read->childList($node), $path . '/children', $this->belowLost($around));

            return;
        }
        if ($node instanceof BlockExtension) {
            if (isset($this->lost[$path])) {
                $this->blocks($this->read->nodes($node, 'fallback') ?? [], $path . '/fallback', $this->belowLost($around));
            }

            return;
        }
        if (
            $node instanceof Table || $node instanceof Paragraph || $node instanceof Heading || $node instanceof LineBlock
            || $node instanceof IncludeNode
        ) {
            return;
        }
        $isHardBreaks = $node instanceof Div && in_array(self::HARD_BREAKS, $this->read->classes($node), true);
        $this->blocks($this->read->childList($node), $path . '/children', new CaptionPlace(
            $node,
            $path,
            null,
            $around->isBelowLost,
            $node,
            $isHardBreaks ? $node->attrs : $around->hardBreaks,
        ));
    }

    private function belowLost(CaptionPlace $around): CaptionPlace
    {
        return $around->isBelowLost ? $around
            : new CaptionPlace($around->host, $around->path, null, true, $around->holder, $around->hardBreaks);
    }

    /**
     * The caption of an include belongs to what it includes.
     */
    private function isHost(Node $node): bool
    {
        return $node instanceof Table || $node instanceof BlockQuote || $node instanceof CodeBlock || $node instanceof FigureGroup
            || ($node instanceof Paragraph
                && ($node->role === ParagraphRole::Image || $node->caption !== null || $this->isAboveBareMark($node)));
    }

    /**
     * Whether `$node` is an image above a caption mark without content, which reads as text.
     */
    private function isAboveBareMark(Paragraph $node): bool
    {
        [$image, $break, $mark] = array_slice($node->children, 0, 3) + [null, null, null];

        return $image instanceof Image && ($break instanceof SoftBreak || $break instanceof HardBreak)
            && $mark instanceof Text && $mark->value === '^';
    }
}
