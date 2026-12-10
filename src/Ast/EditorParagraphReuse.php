<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Layout\Layout;
use function count;
use function strlen;

/**
 * Reparses only the edited paragraph of a document of plain single-line paragraphs and shifts the ones behind it.
 *
 * @internal
 */
final readonly class EditorParagraphReuse
{
    /**
     * @var string
     */
    private const PLAIN = '/\A[\pL\pN\pM .,!?]*\z/u';

    /**
     * @var string
     */
    private const PLAIN_LINES = '/\A[\pL\pN\pM .,!?\n]*\z/u';

    public function __construct(private ?Options $options)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\EditorSnapshot $current The snapshot the change applies to.
     * @param string $source The source with the change applied.
     * @param \MarkupCarve\Carve\Ast\EditorChange $change
     */
    public function reparse(EditorSnapshot $current, string $source, EditorChange $change): ?EditorReparse
    {
        if (preg_match(self::PLAIN_LINES, $current->source) !== 1 || preg_match(self::PLAIN, $change->insert) !== 1) {
            return null;
        }
        $blocks = self::reusableBlocks($current->tree);
        if ($blocks === null) {
            return null;
        }
        foreach ($blocks as $index => $block) {
            $pos = $block->pos;
            if ($pos === null || $change->from < $pos->startOffset || $change->to > $pos->endOffset) {
                continue;
            }

            return $this->replace($current, $blocks, $index, $source, $change);
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\EditorSnapshot $current
     * @param list<\MarkupCarve\Carve\Ast\Generated\Paragraph> $blocks
     * @param int $index
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\EditorChange $change
     */
    private function replace(EditorSnapshot $current, array $blocks, int $index, string $source, EditorChange $change): ?EditorReparse
    {
        $pos = $blocks[$index]->pos;
        if ($pos === null) {
            return null;
        }
        $start = $pos->startOffset;
        $end = $pos->endOffset;
        $length = $end - $start + strlen($change->insert) - ($change->to - $change->from);
        $fragment = substr($source, $start, $length);
        if (
            $fragment === '' || str_starts_with($fragment, ' ') || str_ends_with($fragment, ' ')
            || preg_match(self::PLAIN, $fragment) !== 1
        ) {
            return null;
        }
        $replacement = $this->singleParagraph($fragment);
        if ($replacement === null) {
            return null;
        }
        $delta = strlen($fragment) - ($end - $start);
        $children = $blocks;
        $children[$index] = self::shift($replacement, $start, $pos->startLine - 1);
        foreach ($children as $following => $node) {
            if ($following > $index) {
                $children[$following] = self::shift($node, $delta, 0);
            }
        }
        $tree = $current->tree->withChildren($children)->withSrcByteLength(strlen($source));

        return new EditorReparse($tree, self::shiftLayout($current->layout, $source, $index, $end, $delta), strlen($fragment));
    }

    /**
     * The document's children when every one is a paragraph of text on one line, starting a line.
     *
     * @return list<\MarkupCarve\Carve\Ast\Generated\Paragraph>|null
     */
    private static function reusableBlocks(Document $tree): ?array
    {
        if (count($tree->children) < 2) {
            return null;
        }
        $blocks = [];
        foreach ($tree->children as $node) {
            if (!self::reusable($node)) {
                return null;
            }
            $blocks[] = $node;
        }

        return $blocks;
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\Paragraph $node
     */
    private static function reusable(BlockContent $node): bool
    {
        if (!$node instanceof Paragraph || EditorTreeMap::hasAttributes($node)) {
            return false;
        }
        $pos = $node->pos;
        if ($pos === null || $pos->startLine !== $pos->endLine || $pos->startColumn !== 1) {
            return false;
        }
        foreach ($node->children as $inline) {
            if (!$inline instanceof Text) {
                return false;
            }
        }

        return true;
    }

    private function singleParagraph(string $source): ?Paragraph
    {
        $tree = Carve::parse($source, $this->options);
        $node = count($tree->children) === 1 ? $tree->children[0] : null;

        return $node instanceof Paragraph ? $node : null;
    }

    private static function shiftLayout(Layout $layout, string $source, int $index, int $oldEnd, int $delta): Layout
    {
        $path = '/children/' . $index;
        $nodes = [];
        foreach ($layout->nodes as $node) {
            if ($node->startByte === null || $node->endByte === null) {
                $nodes[] = $node;
            } elseif ($node->path === $path) {
                $nodes[] = $node->withByteRange($node->startByte, $node->endByte + $delta);
            } elseif ($node->startByte >= $oldEnd) {
                $nodes[] = $node->withByteRange($node->startByte + $delta, $node->endByte + $delta);
            } else {
                $nodes[] = $node;
            }
        }

        return new Layout($nodes, $layout->encoding, $source, $layout->lineEndings, $layout->bom);
    }

    private static function shift(Paragraph $node, int $bytes, int $lines): Paragraph
    {
        $children = [];
        foreach ($node->children as $child) {
            $children[] = $child instanceof Text && $child->pos !== null
                ? $child->withPos(self::shifted($child->pos, $bytes, $lines))
                : $child;
        }
        $node = $node->withChildren($children);

        return $node->pos === null ? $node : $node->withPos(self::shifted($node->pos, $bytes, $lines));
    }

    private static function shifted(Position $pos, int $bytes, int $lines): Position
    {
        return new Position(
            startLine: $pos->startLine + $lines,
            endLine: $pos->endLine + $lines,
            startColumn: $pos->startColumn,
            endColumn: $pos->endColumn,
            startOffset: $pos->startOffset + $bytes,
            endOffset: $pos->endOffset + $bytes,
            file: $pos->file,
        );
    }
}
