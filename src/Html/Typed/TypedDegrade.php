<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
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
        private readonly TypedInlineRenderer $inline,
    ) {
    }

    /**
     * The paragraphs of a degraded block at `$depth`, or null when it leaves no text.
     */
    public function block(BlockContent $node, int $depth): ?string
    {
        if ($this->profile->reportedSilently($node)) {
            $this->profile->reportSilent($node, $this->r->log());

            return null;
        }
        if (!$this->r->visible($node)) {
            return null;
        }
        $this->profile->reportBlock($node, $this->r->log());
        $out = [];
        foreach ($this->texts($node) as $text) {
            if ($text !== '') {
                $out[] = $this->r->pad($depth) . '<p>' . $text . '</p>';
            }
        }

        return $out === [] ? null : implode("\n", $out);
    }

    /**
     * Profile::degradedParagraphs(): the escaped contents of the paragraphs a degraded block becomes, empty ones left
     * out.
     *
     * @return array<string>
     */
    public function paragraphs(BlockContent $node): array
    {
        $this->profile->reportBlock($node, $this->r->log());

        return array_values(array_filter($this->texts($node), static fn (string $text): bool => $text !== ''));
    }

    /**
     * C2-N-074: the paragraph lines of a caption written as that of a degraded block; one that leaves no text is dropped.
     *
     * @return array<string>
     */
    public function caption(Caption $caption, int $depth): array
    {
        $texts = [];
        foreach ($caption->children as $block) {
            $text = $this->inlineText($this->inlinesOf($block));
            if ($text !== '') {
                $texts[] = Escape::text($text);
            }
        }

        return $this->lines($texts, $depth);
    }

    public function hasText(BlockContent $node): bool
    {
        foreach ($this->texts($node) as $text) {
            if ($text !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the profile degrades `$node`.
     */
    public function degrades(object $node): bool
    {
        return $this->profile->degrades($node);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    public function degradesAny(array $blocks): bool
    {
        if (!$this->profile->degradesAny()) {
            return false;
        }
        foreach ($blocks as $block) {
            if ($this->profile->degrades($block)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-039, C2-H-165: a description whose one block is degraded writes one paragraph's text bare on its line, or
     * the paragraphs the block becomes.
     */
    public function description(string $open, BlockContent $only, int $depth): string
    {
        $texts = $this->paragraphs($only);
        if (count($texts) === 1) {
            return $this->r->pad($depth) . $open . $texts[0] . '</dd>';
        }

        return $this->r->container($open, '</dd>', $this->lines($texts, $depth + 1), $depth);
    }

    /**
     * HtmlRenderer::item() for an item with a degraded block: a degraded lead is laid out as the paragraphs it becomes,
     * the first on the `<li>` line, and one that leaves no text is dropped; a degraded block after it that leaves no
     * text takes no line.
     *
     * @param string $open
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $rest
     * @param int $depth
     * @param bool $tight
     * @param bool $plain No task box, so an empty item closes on its `<li>` line.
     */
    public function item(string $open, array $rest, int $depth, bool $tight, bool $plain): string
    {
        [$first, $tail, $rest] = $this->itemLead($rest, $tight);
        if ($first !== '' && $rest === [] && $tail === []) {
            return $open . $first . '</li>';
        }
        $kept = $tail !== [];
        $lines = $this->lines($tail, $depth + 1);
        foreach ($rest as $child) {
            $degraded = $this->profile->degrades($child);
            $kept = $kept || !$degraded;
            $html = !$degraded && $child instanceof Paragraph && $child->caption === null
                ? $this->r->paragraph($child, $depth + 1, false) : $this->r->block($child, $depth + 1);
            if ($html !== null) {
                $kept = true;
                $lines[] = $html;
            }
        }
        if ($lines !== []) {
            return $open . $first . "\n" . implode("\n", $lines) . "\n" . $this->r->pad($depth) . '</li>';
        }
        if ($kept) {
            return $open . $first . "\n" . $this->r->pad($depth) . '</li>';
        }

        return ($first === '' && $plain ? rtrim($open, ' ') : $open) . $first . '</li>';
    }

    /**
     * The first line of an item with a degraded block, the degraded paragraphs after it and the blocks after them. An
     * include as the lead takes the engine path.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $rest
     * @param bool $tight
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: string, 1: array<string>, 2: array<\MarkupCarve\Carve\Ast\BlockContent>}
     */
    private function itemLead(array $rest, bool $tight): array
    {
        while ($rest !== [] && $this->profile->degrades($rest[0])) {
            $texts = $this->paragraphs(array_shift($rest));
            if ($texts !== []) {
                $text = (string)array_shift($texts);

                return [$tight ? $text : '<p>' . $text . '</p>', $texts, $rest];
            }
        }
        $lead = $rest[0] ?? null;
        if ($lead instanceof IncludeNode) {
            throw new UnsupportedNode();
        }
        if ($lead instanceof Paragraph && $lead->caption === null && $this->r->writesParagraph($lead)) {
            $bare = $tight && $this->r->bareReadsBack($lead, $rest[1] ?? null);

            return [(string)$this->r->paragraph($lead, 0, $bare), [], array_slice($rest, 1)];
        }

        return ['', [], $rest];
    }

    /**
     * The paragraph lines of escaped contents at `$depth`.
     *
     * @param array<string> $texts
     * @param int $depth
     *
     * @return array<string>
     */
    public function lines(array $texts, int $depth): array
    {
        $pad = $this->r->pad($depth);

        return array_map(static fn (string $text): string => $pad . '<p>' . $text . '</p>', $texts);
    }

    /**
     * C2-H-165: the paragraph nodes a degraded block becomes, as the renderer writes them; null for a block that writes
     * nothing at its place, which stays in the tree.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\Paragraph>|null
     */
    public function nodes(BlockContent $node): ?array
    {
        if ($this->profile->reportedSilently($node) || !$this->r->visible($node)) {
            return null;
        }
        $out = [];
        foreach ($this->lineParts($node) as $lines) {
            $children = [];
            foreach ($lines as $line) {
                if ($children !== []) {
                    $children[] = new HardBreak();
                }
                $children[] = new Text($line);
            }
            if ($this->escaped($lines) !== '') {
                $out[] = new Paragraph($children);
            }
        }

        return $out;
    }

    /**
     * C2-H-201: the texts are read again in the order of the render, so each fits the budget where it did there.
     */
    public function readAgain(): void
    {
        $this->inline->spans->refill();
    }

    /**
     * Whether the profile writes `$node`, in inline content, as itself.
     */
    public function admits(InlineContent $node): bool
    {
        return $this->profile->allowsInline($node);
    }

    /**
     * Whether the profile writes the notes of the document.
     */
    public function writesNotes(): bool
    {
        return $this->profile->notes === true;
    }

    /**
     * C2-H-163: whether a link outside any other writes its text because its destination is denied.
     */
    public function refuses(Link|Autolink $node): bool
    {
        $href = $node instanceof Autolink ? $node->href : $this->inline->writtenDestination($node);

        return $href !== null && $this->profile->writesAsText($href, $this->r->o);
    }

    /**
     * C2-H-085: whether a reference writes its spelling and no link.
     */
    public function isUnresolved(Link $node): bool
    {
        return $this->inline->writtenDestination($node) === null;
    }

    /**
     * C2-H-165: the text that stands for an inline node.
     */
    public function textOf(InlineContent $node): string
    {
        return $this->profile->text($node, $this->plain, $this->inline);
    }

    /**
     * C2-H-019, C2-H-069: the inline nodes without the comments a profile leaves out and the breaks beside them; a list
     * of comments and breaks alone stays, as it writes nothing.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $nested
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function withoutComments(array $nodes, bool $nested): array
    {
        $comment = null;
        $written = $nested;
        $inlines = [];
        foreach ($nodes as $node) {
            if (!$node instanceof InlineContent) {
                return $nodes;
            }
            $comment = $node instanceof Comment ? $node : $comment;
            $written = $written || (!$node instanceof Comment && !$node instanceof SoftBreak && !$node instanceof HardBreak);
            $inlines[] = $node;
        }
        if ($comment === null || !$written || $this->profile->allowsInline($comment)) {
            return $nodes;
        }
        $out = [];
        foreach ($this->inline->dropCommentLineBreaks($inlines, $nested, $this->profile) as $node) {
            if ($node instanceof Node && !$node instanceof Comment) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * Profile::degradedTexts(): the escaped contents of the paragraphs of a block, then of its caption.
     *
     * @return array<string>
     */
    private function texts(object $node): array
    {
        return array_map($this->escaped(...), $this->lineParts($node));
    }

    /**
     * @param array<string> $lines
     */
    private function escaped(array $lines): string
    {
        return implode($this->lineBreak, array_map(Escape::text(...), $lines));
    }

    /**
     * The paragraphs of a degraded block as their lines of plain text: a table's rows are the lines of one paragraph.
     *
     * @return array<array<string>>
     */
    private function lineParts(object $node): array
    {
        $out = match (true) {
            $node instanceof Table => [$this->rows($node)],
            $node instanceof DefinitionList => $this->definitionParts($node),
            $node instanceof ListItem, $node instanceof DefinitionDescription, $node instanceof FigureGroup,
            $node instanceof Caption, $node instanceof TableCell => $this->blockList($node->children),
            default => [[$this->plainOf($node)]],
        };
        $caption = $node instanceof DefinitionList ? null : $this->captionOf($node);
        if ($caption === null) {
            return $out;
        }
        foreach ($caption->children as $block) {
            $out[] = [$this->inlineText($this->inlinesOf($block))];
        }

        return $out;
    }

    /**
     * @return array<array<string>>
     */
    private function definitionParts(DefinitionList $node): array
    {
        $out = [];
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $out[] = [$this->inlineText($child->children)];
            } elseif ($child instanceof DefinitionDescription) {
                array_push($out, ...$this->blockList($child->children));
            }
        }

        return $out;
    }

    /**
     * @param array<object> $blocks
     *
     * @return array<array<string>>
     */
    private function blockList(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!$block instanceof BlockContent || $this->r->visible($block)) {
                array_push($out, ...$this->lineParts($block));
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
            $node instanceof Line, $node instanceof LeafExtension => $this->inlineText($node->children),
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive => implode(' ', array_filter(
                [$this->inlineText($node->title ?? []), $this->joined($node->children)],
                static fn (string $part): bool => $part !== '',
            )),
            $node instanceof Heading => str_repeat('#', $this->r->level($node)) . ' ' . $this->inlineText($node->children),
            $node instanceof BlockQuote => $this->quoteText($node->children),
            $node instanceof ListNode => $this->listText($node),
            $node instanceof Table => implode(' ', $this->rows($node)),
            $node instanceof ThematicBreak => '---',
            $node instanceof CodeBlock, $node instanceof RawBlock => rtrim($node->value, "\n"),
            $node instanceof LineBlock, $node instanceof ListItem, $node instanceof DefinitionDescription,
            $node instanceof FigureGroup, $node instanceof Caption, $node instanceof TableCell,
            $node instanceof DefinitionList => $this->joined($node->children),
            $node instanceof IncludeNode => (new TypedIncludeText())->text($node),
            $node instanceof SnippetUse => $this->copyText($node),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * C2-H-214: a block use degrades as the paragraph its copy is.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function copyText(SnippetUse $use): string
    {
        $paragraph = ($this->inline->snippets ?? throw new UnsupportedNode())->paragraph($use);

        return $this->inline->snippets->inCopy($paragraph, fn (): string => $this->inlineText($paragraph->children))
            ?? $this->inlineText($paragraph->children);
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
                $text = $this->inlineText($this->inlinesOf($para));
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
                $node instanceof Xref => $this->inline->xrefText($node),
                // An index term degrades to nothing; a qualified extension, which degrades to its fallback, is the engine's.
                $node instanceof InlineExtension => match (true) {
                    str_contains($node->name, '.') => throw new UnsupportedNode(),
                    $node->name === 'index' => '',
                    default => $this->inlineText($node->children),
                },
                $node instanceof Emphasis, $node instanceof Strong, $node instanceof Delete, $node instanceof Insert,
                $node instanceof Highlight, $node instanceof Strike, $node instanceof Subscript,
                $node instanceof Superscript, $node instanceof Underline, $node instanceof SmallCaps,
                $node instanceof Span, $node instanceof Link => $this->inlineText($node->children),
                // The copy degrades as its nodes do, as the engine's expanded tree does.
                $node instanceof SnippetUse && $this->inline->snippets !== null
                    => $this->inline->snippets->text($node, $this->inlineText(...)),
                default => $this->plain->of([$node]),
            };
        }

        return $out;
    }

    private function captionOf(object $node): ?Caption
    {
        // C2-N-074: the caption of an expanded include is that of its child.
        if ($node instanceof IncludeNode && $node->children !== null) {
            return null;
        }

        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote
            || $node instanceof Table || $node instanceof FigureGroup || $node instanceof IncludeNode ? $node->caption : null;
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
