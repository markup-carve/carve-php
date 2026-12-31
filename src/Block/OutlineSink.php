<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use function array_slice;
use function count;

/**
 * The block pass as an outline: block types, offsets and children, placed as the tree sinks place them, with no node
 * fields, no inline pass and no findings.
 *
 * @internal
 */
final class OutlineSink implements Sink
{
    /**
     * The node type of each frame kind but a div and a code fence.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const TYPES = [
        Frame::DOCUMENT => NodeType::Document,
        Frame::QUOTE => NodeType::BlockQuote,
        Frame::LIST => NodeType::ListNode,
        Frame::ITEM => NodeType::ListItem,
        Frame::DLIST => NodeType::DefinitionList,
        Frame::DESC => NodeType::DefinitionDescription,
        Frame::FOOTNOTE => NodeType::Footnote,
        Frame::HEADING => NodeType::Heading,
        Frame::TERM => NodeType::DefinitionTerm,
        Frame::TABLE => NodeType::Table,
        Frame::COMMENT_BLOCK => NodeType::Comment,
        Frame::COMMENT_LINE => NodeType::Comment,
        Frame::LINE_BLOCK => NodeType::LineBlock,
        Frame::FRONTMATTER => NodeType::Frontmatter,
        Frame::THEMATIC => NodeType::ThematicBreak,
        Frame::LINK_DEF => NodeType::LinkReferenceDefinition,
        Frame::ABBR_DEF => NodeType::AbbreviationDef,
        Frame::INCLUDE => NodeType::IncludeNode,
        Frame::SNIPPET_DEF => NodeType::SnippetDefinition,
        Frame::SNIPPET_USE => NodeType::SnippetUse,
        Frame::LEAF_EXTENSION => NodeType::LeafExtension,
    ];

    public ?BlockOutline $root = null;

    public bool $hasInclude = false;

    /**
     * The block outline of a source and the plus forms its block pass recognized.
     *
     * @param string $source
     * @param bool $fileStart
     * @param int $depth The containers around the source that count toward the depth cap (C2-B-190).
     *
     * @return array{0: \MarkupCarve\Carve\Block\BlockOutline, 1: array<int, \MarkupCarve\Carve\Block\PlusEvent>, 2: bool}
     *   The outline, the plus events and whether the source holds an include.
     */
    public static function read(string $source, bool $fileStart = true, int $depth = 0): array
    {
        $sink = new self();
        $parser = new BlockParser($sink);
        $parser->parse($source, $fileStart, $depth);
        assert($sink->root !== null);

        return [$sink->root, $parser->plusEvents, $sink->hasInclude];
    }

    /**
     * @inheritDoc
     */
    public function enter(Frame $frame, Frame $parent): void
    {
        $node = $this->outline($frame);
        $frame->handle = $node;
        if ($frame === $parent) {
            $this->root = $node;

            return;
        }
        $parentNode = $parent->handle;
        assert($parentNode instanceof BlockOutline);
        $parentNode->children[] = $node;
    }

    /**
     * @inheritDoc
     */
    public function leaf(Frame $frame, Frame $parent): void
    {
        $parentNode = $parent->handle;
        assert($parentNode instanceof BlockOutline);
        $node = $this->outline($frame);
        $frame->handle = $node;
        $children = $parentNode->children;
        $at = count($children);
        // C2-B-091: a block placed by its own start, not by the attribute lines it took across a comment line.
        $key = $frame->own >= 0 ? $frame->own : $node->start;
        if ($at === 0 || $children[$at - 1]->start <= $key) {
            $parentNode->children[] = $node;

            return;
        }
        while ($at > 0 && $children[$at - 1]->start > $key) {
            $at--;
        }
        array_splice($children, $at, 0, [$node]);
        $parentNode->children = $children;
    }

    /**
     * @inheritDoc
     */
    public function exit(Frame $frame): void
    {
        $node = $frame->handle;
        assert($node instanceof BlockOutline);
        $node->end = $frame->end;
    }

    /**
     * @inheritDoc
     */
    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        $parentNode = $parent->handle;
        $node = $target->handle;
        assert($parentNode instanceof BlockOutline && $node instanceof BlockOutline);
        $children = $parentNode->children;
        $at = count($children) - 1;
        while ($at >= 0 && $children[$at] !== $node) {
            $at--;
        }
        if ($at < 0) {
            return;
        }
        if ($target->takesCaptionComments()) {
            $comments = array_slice($children, $at + 1);
            // Popped, not sliced: a copy of the child list for every caption is quadratic.
            unset($children);
            foreach ($comments as $comment) {
                $node->children[] = $comment;
                array_pop($parentNode->children);
            }
        }
        $node->end = $caption->end;
    }

    private function outline(Frame $f): BlockOutline
    {
        $type = $this->type($f);
        if ($type === NodeType::IncludeNode) {
            $this->hasInclude = true;
        }
        if ($f->kind === Frame::DOCUMENT) {
            return new BlockOutline($type, 0, $f->end);
        }
        $lines = match ($f->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH, Frame::HEADING, Frame::TERM, Frame::SNIPPET_DEF,
            Frame::LEAF_EXTENSION => $f->spans,
            default => [],
        };
        $node = new BlockOutline($type, $f->start, $f->end, $lines);
        if ($f->kind === Frame::LINE_BLOCK) {
            $node->children = $this->lines($f);
        } elseif ($f->kind === Frame::TABLE) {
            foreach ($f->rows as $item) {
                $node->children[] = new BlockOutline($item->isRow ? NodeType::TableRow : NodeType::Comment, $item->start, $item->end);
            }
        }

        return $node;
    }

    private function type(Frame $f): NodeType
    {
        return match ($f->kind) {
            Frame::DIV => NodeType::from($f->node),
            Frame::CODE => $f->delimited !== '' ? NodeType::Table : ($f->raw !== null ? NodeType::RawBlock : NodeType::CodeBlock),
            default => self::TYPES[$f->kind] ?? NodeType::Paragraph,
        };
    }

    /**
     * The lines and comments of a line block, in source order.
     *
     * @return array<int, \MarkupCarve\Carve\Block\BlockOutline>
     */
    private function lines(Frame $f): array
    {
        $comments = $f->hiddenComments;
        if ($f->lineComment !== null) {
            $comments[] = $f->lineComment;
        }
        $out = [];
        $next = 0;
        $count = count($f->spans);
        for ($k = 0; $k < $count; $k += 2) {
            while (isset($comments[$next]) && $comments[$next]->start < $f->spans[$k]) {
                $out[] = new BlockOutline(NodeType::Comment, $comments[$next]->start, $comments[$next++]->end);
            }
            $lazy = $f->lazyLineComments[$k] ?? [];
            $end = $lazy === [] ? $f->spans[$k + 1] : $lazy[count($lazy) - 1][1];
            $out[] = new BlockOutline(NodeType::Line, $f->spans[$k], $end);
        }
        while (isset($comments[$next])) {
            $out[] = new BlockOutline(NodeType::Comment, $comments[$next]->start, $comments[$next++]->end);
        }

        return $out;
    }
}
