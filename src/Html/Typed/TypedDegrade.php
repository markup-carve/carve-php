<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Html\Escape;

/**
 * C2-H-165: the degraded form of a block a profile does not admit, Profile::degradeBlock() over readonly nodes: its
 * plain text in paragraphs, each block behind the mark of its kind.
 *
 * @internal
 */
final class TypedDegrade
{
    public function __construct(
        private readonly TypedHtmlRenderer $r,
        private readonly TypedProfile $profile,
        private readonly TypedPlainText $plain,
        private readonly string $lineBreak,
    ) {
    }

    /**
     * The paragraphs of a degraded block at `$depth`, or null when it leaves no text.
     */
    public function block(BlockContent $node, int $depth): ?string
    {
        if (!$this->r->visible($node)) {
            return null;
        }
        $out = [];
        foreach ($this->texts($node) as $text) {
            if ($text !== '') {
                $out[] = $this->r->pad($depth) . '<p>' . $text . '</p>';
            }
        }

        return $out === [] ? null : implode("\n", $out);
    }

    /**
     * Profile::degradedTexts(): the escaped contents of the paragraphs of a block, then of its caption.
     *
     * @return array<string>
     */
    private function texts(object $node): array
    {
        $out = match (true) {
            $node instanceof Table => [implode($this->lineBreak, array_map(Escape::text(...), $this->rows($node)))],
            $node instanceof DefinitionList => $this->definitionTexts($node),
            $node instanceof ListItem, $node instanceof DefinitionDescription, $node instanceof FigureGroup,
            $node instanceof Caption, $node instanceof TableCell => $this->blockList($node->children),
            default => [Escape::text($this->plainOf($node))],
        };
        $caption = $node instanceof DefinitionList ? null : $this->captionOf($node);
        if ($caption === null) {
            return $out;
        }
        foreach ($caption->children as $block) {
            $out[] = Escape::text($this->plain->of($this->inlinesOf($block)));
        }

        return $out;
    }

    /**
     * @return array<string>
     */
    private function definitionTexts(DefinitionList $node): array
    {
        $out = [];
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $out[] = Escape::text($this->inlineText($child->children));
            } elseif ($child instanceof DefinitionDescription) {
                array_push($out, ...$this->blockList($child->children));
            }
        }

        return $out;
    }

    /**
     * @param array<object> $blocks
     *
     * @return array<string>
     */
    private function blockList(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!$block instanceof BlockContent || $this->r->visible($block)) {
                array_push($out, ...$this->texts($block));
            }
        }

        return $out;
    }

    /**
     * Profile::plainOf(): the plain text of a block behind the mark of its kind.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function plainOf(object $node): string
    {
        return match (true) {
            $node instanceof Paragraph, $node instanceof DefinitionTerm, $node instanceof CellParagraph,
            $node instanceof Line => $this->inlineText($node->children),
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive => implode(' ', array_filter(
                [$this->plain->of($node->title ?? []), $this->joined($node->children)],
                static fn (string $part): bool => $part !== '',
            )),
            $node instanceof Heading => str_repeat('#', $this->r->level($node)) . ' ' . $this->inlineText($node->children),
            $node instanceof BlockQuote => $this->quoteText($node->children),
            $node instanceof ListNode => $this->listText($node),
            $node instanceof Table => implode(' ', $this->rows($node)),
            $node instanceof ThematicBreak => '---',
            $node instanceof CodeBlock, $node instanceof RawBlock => rtrim($node->value, "\n"),
            $node instanceof LineBlock, $node instanceof ListItem, $node instanceof DefinitionDescription,
            $node instanceof FigureGroup, $node instanceof Caption, $node instanceof TableCell => $this->joined($node->children),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * @param array<object> $blocks
     */
    private function quoteText(array $blocks): string
    {
        $text = $this->joined($blocks);

        return $text === '' ? '' : '> ' . $text;
    }

    private function listText(ListNode $list): string
    {
        $items = [];
        foreach ($list->children as $item) {
            $text = $item instanceof ListItem ? $this->joined($item->children) : '';
            if ($text !== '') {
                $items[] = '- ' . $text;
            }
        }

        return implode(' ', $items);
    }

    /**
     * Profile::joined(): the texts of the visible blocks and their captions, joined by single spaces.
     *
     * @param array<object> $blocks
     */
    private function joined(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if ($block instanceof BlockContent && !$this->r->visible($block)) {
                continue;
            }
            $text = $this->plainOf($block);
            if ($text !== '') {
                $parts[] = $text;
            }
            $caption = $block instanceof DefinitionList ? null : $this->captionOf($block);
            foreach ($caption === null ? [] : $caption->children as $para) {
                $text = $this->plain->of($this->inlinesOf($para));
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode(' ', $parts);
    }

    /**
     * The plain text of each row, ` | ` between the cells a span does not cover.
     *
     * @return array<string>
     */
    private function rows(Table $table): array
    {
        $rows = [];
        foreach ($table->children as $group) {
            if (!$group instanceof TableHead && !$group instanceof TableBody && !$group instanceof TableFoot) {
                continue;
            }
            foreach ($group->children as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $cells = [];
                foreach ($row->children as $cell) {
                    if ($cell instanceof TableCell && $cell->span === null) {
                        $cells[] = $this->joined($cell->children);
                    }
                }
                $rows[] = implode(' | ', $cells);
            }
        }

        return $rows;
    }

    /**
     * Profile::blockInlineText(): C2-H-143 for each inline node, an image as its alt text in brackets.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function inlineText(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= match (true) {
                $node instanceof Image => '[img: ' . ($node->alt ?? '') . ']',
                $node instanceof RawInline, $node instanceof Symbol => $this->profile->text($node, $this->plain),
                $node instanceof Xref, $node instanceof InlineExtension => throw new UnsupportedNode(),
                $node instanceof Emphasis, $node instanceof Strong, $node instanceof Delete, $node instanceof Insert,
                $node instanceof Highlight, $node instanceof Strike, $node instanceof Subscript,
                $node instanceof Superscript, $node instanceof Underline, $node instanceof SmallCaps,
                $node instanceof Span, $node instanceof Link => $this->inlineText($node->children),
                default => $this->plain->of([$node]),
            };
        }

        return $out;
    }

    private function captionOf(object $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote
            || $node instanceof Table || $node instanceof FigureGroup ? $node->caption : null;
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function inlinesOf(object $block): array
    {
        return $block instanceof Paragraph ? $block->children : throw new UnsupportedNode();
    }
}
