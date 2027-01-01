<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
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
use MarkupCarve\Carve\Ast\Node\Ruby;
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
     * @var string
     */
    private const TEXT = ' as text';

    /**
     * @var array<\MarkupCarve\Carve\Writer\CaptionPlace>
     */
    private array $found = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, true> $lost The paths of the lost nodes.
     * @param bool $withText Whether the paragraphs and headings that are written count too, by a type of their own.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly array $lost = [],
        private readonly bool $withText = false,
    ) {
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
            if ($this->isHost($place->host)) {
                $places[$place->host::class][] = $place;
            }
            if ($this->isText($place->host)) {
                $places[$place->host::class . self::TEXT][] = $place;
            }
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
        if ($this->isHost($node) || ($this->isText($node) && $this->isWritten($node, $path))) {
            $caption = $this->read->node($node, 'caption');
            $caption = $caption instanceof Caption ? $caption : null;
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

    private function isText(Node $node): bool
    {
        return $this->withText && ($node instanceof Paragraph || $node instanceof Heading);
    }

    /**
     * Whether anything but blanks is left of a block without its lost nodes.
     */
    private function isWritten(Node $node, string $path): bool
    {
        foreach ($this->read->childList($node) as $at => $child) {
            $isBlank = $child instanceof SoftBreak || ($child instanceof Text && trim($child->value) === '');
            if (!$isBlank && !isset($this->lost[$path . '/children/' . $at])) {
                return true;
            }
        }

        return false;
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
     * Whether `$node` is an image above a caption mark without content, which reads as text. It is told from what is written,
     * so that a paragraph of the tree and what it reads back as give the same answer.
     */
    private function isAboveBareMark(Paragraph $node): bool
    {
        if (!($node->children[0] ?? null) instanceof Image) {
            return false;
        }
        $written = '';
        foreach (array_slice($node->children, 1) as $child) {
            $written .= match (true) {
                $child instanceof SoftBreak, $child instanceof HardBreak => "\n",
                $child instanceof Text => $child->value,
                $child instanceof Ruby && $child->pairs === [] => '',
                default => '.',
            };
            if (preg_match('/^\n\^[ \t\r]*\n/', $written) === 1) {
                return true;
            }
            if (preg_match('/^(?:\n(?:\^[ \t\r]*)?)?$/D', $written) !== 1) {
                return false;
            }
        }

        return str_starts_with($written, "\n^");
    }
}
