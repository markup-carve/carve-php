<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Enum\TaskMark;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Export\BlockRun;
use MarkupCarve\Carve\Export\CodeFence;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * A cohesive part of the typed Markdown export.
 *
 * @internal
 */
trait TypedMarkdownBlocks
{
    /**
     * The width of the quote and item markers in front of the block being written.
     */
    private int $column = 0;

    /**
     * Markdown::attributesLoss(): Markdown drops the attributes of a block.
     */
    private function attributesLoss(Node $node, ?Attributes $attrs): void
    {
        if ($attrs !== null && MarkdownSyntax::hasAttributes($this->run->nodes->attrs($attrs))) {
            $this->run->losses->record($node, 'markdown-attributes-dropped', 'Dropped block attributes in Markdown');
        }
    }

    public function block(BlockContent $node): string
    {
        if (
            $node instanceof Admonition || $node instanceof Directive || $node instanceof Div || $node instanceof DefinitionList
            || $node instanceof IncludeNode || $node instanceof Section
            || ($this->run->nodes->extensions && $node instanceof BlockExtension)
        ) {
            $run = new BlockRun();
            $this->writeBlock($run, $node);

            return $run->out;
        }
        $degraded = $this->profiled($node);
        if ($degraded !== null) {
            return $degraded;
        }

        return match (true) {
            $node instanceof Paragraph => $this->paragraph($node),
            $node instanceof Heading => $this->heading($node),
            $node instanceof CodeBlock => $this->codeBlock($node),
            $node instanceof BlockQuote => $this->quote($node),
            $node instanceof ListNode
                => $this->attributed($node, $node->attrs, fn (): string => $this->list($node, $this->marks->of($node))),
            $node instanceof ThematicBreak => $this->attributed($node, $node->attrs, static fn (): string => "---\n\n"),
            $node instanceof Table => $this->attributed($node, $node->attrs, fn (): string => $this->tables->table($node)),
            default => $this->rareBlock($node),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rareBlock(BlockContent $node): string
    {
        return match (true) {
            $node instanceof LineBlock => $this->attributed($node, $node->attrs, fn (): string => $this->carriedLineBlock($node)),
            $node instanceof FigureGroup
                => $this->attributed($node, $node->attrs, fn (): string => $this->flattened->carriedFigure($node)),
            $node instanceof RawBlock => $this->flattened->rawBlock($node),
            $node instanceof LinkReferenceDefinition
                => $this->leaves->linkDefinition($node, isset($this->leaves->referenced[$node->key])),
            $node instanceof AbbreviationDef => $this->abbreviationDefinition($node),
            $node instanceof LeafExtension => $this->leafExtension($node),
            $node instanceof Frontmatter => $this->metadataBlock($node),
            $node instanceof Footnote, $node instanceof Comment, $node instanceof SnippetDefinition => '',
            $node instanceof CitationDefinition => $this->attributed($node, $node->attrs, static fn (): string => ''),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * C2-T-084: Markdown has no abbreviation definitions, so one writes nothing. Its loss is recorded at its place,
     * before its uses are known; the end of the export takes back those of the used definitions.
     */
    private function abbreviationDefinition(AbbreviationDef $node): string
    {
        $this->run->losses->record(
            $node,
            ExportLossCode::MarkdownAbbreviationDropped->value,
            'Dropped an abbreviation definition that nothing uses in Markdown',
        );

        return '';
    }

    /**
     * C2-T-086: a metadata block writes nothing at its place. Only the first child of the document is the frontmatter
     * of the file, which the end of the export writes; every other block is a loss.
     */
    private function metadataBlock(Frontmatter $node): string
    {
        if ($node !== ($this->doc->children[0] ?? null)) {
            $this->run->losses->record(
                $node,
                ExportLossCode::MarkdownMetadataDropped->value,
                'Dropped a metadata block that is not the leading frontmatter in Markdown',
            );
        }

        return '';
    }

    /**
     * Only an expanded include brings metadata into a note, and `notes` is set where the document holds one.
     */
    private function unwrittenNoteMetadata(Document $doc): void
    {
        if ($this->run->notes === null || $this->profile?->allowsBlockType(NodeType::Frontmatter->value) === false) {
            return;
        }
        foreach ($this->run->notes->unwrittenMetadata($doc) as $node) {
            $this->metadataBlock($node);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \Closure(): string $write
     */
    private function attributed(Node $node, ?Attributes $attrs, Closure $write): string
    {
        $this->attributesLoss($node, $attrs);

        return $write();
    }

    private function paragraph(Paragraph $node): string
    {
        $this->attributesLoss($node, $node->attrs);

        $text = MarkdownSyntax::paragraphText($this->inline->inlines($node->children));
        if ($text === '' && $node->caption === null) {
            return '';
        }

        return $this->flattened->captioned($node, $text . "\n\n", $node->caption, "\n");
    }

    private function heading(Heading $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $inline = $this->oneLine($node->children);
        $text = MarkdownSyntax::trimSpace((string)preg_replace('/[\r\n]+/', ' ', $inline));
        // A closing run of `#` would be read as the optional closing sequence.
        $text = (string)preg_replace('/(^|[ \t])(#+)$/D', '$1\\\\$2', $text);

        return str_repeat('#', min($node->level + $this->o->headingShift, 6)) . ($text === '' ? '' : ' ' . $text) . "\n\n";
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    public function oneLine(array $list): string
    {
        $this->inline->singleLine++;
        try {
            return $this->inline->inlines($list);
        } finally {
            $this->inline->singleLine--;
        }
    }

    /**
     * `$content` with the tab that leads a line as the spaces it is wide behind the markers of the quotes and items around
     * the block: a narrow one leaves a line of backticks close enough to close the fence.
     */
    private function expandedTabs(string $content): string
    {
        if ($this->column % 4 === 0 || !str_contains($content, "\t")) {
            return $content;
        }

        for ($lead = 0; $lead <= 2; $lead++) {
            $width = $lead + 4 - ($this->column + $lead) % 4;
            $content = preg_replace('/^ {' . $lead . '}\t/m', str_repeat(' ', $width), $content) ?? $content;
        }

        return $content;
    }

    private function codeBlock(CodeBlock $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $content = MarkdownSyntax::clean($node->value);
        $info = $this->fenceInfo($node);
        $delimiter = CodeFence::safe($this->expandedTabs($content), str_contains($info, '`') ? '~' : '`', ' {0,3}');
        $body = $content === '' || str_ends_with($content, "\n") ? $content : $content . "\n";
        $separator = $delimiter[0] === '~' && str_starts_with($info, '~') ? ' ' : '';

        $written = $delimiter . $separator . $info . "\n" . $body . $delimiter . "\n\n";

        return $this->flattened->captioned($node, $written, $node->caption, "\n");
    }

    /**
     * Markdown::fenceInfo(): the language, the title in quotes where there is a language, and the group label. A title
     * without a language records a loss.
     */
    private function fenceInfo(CodeBlock $node): string
    {
        $token = preg_split('/[ \t\n]/', MarkdownSyntax::clean($node->syntax ?? ''))[0] ?? '';
        $title = $this->run->nodes->attrs($node->attrs)?->exact('title');
        if ($title === null && $node->title !== null) {
            $slugs = new TypedMarkdownSlugs($this->leaves, $this->run->nodes, $this->listTables, $this->exporters, $this->profile);
            $title = $slugs->plain($node->title, false);
        }
        $info = $token;
        if ($title !== null) {
            if ($token !== '') {
                $info .= ' "' . MarkdownSyntax::escapeTitle($title) . '"';
            } else {
                $this->run->losses->record($node, 'fence-title-dropped', 'Dropped a code fence title without a language in Markdown');
            }
        }
        $label = $node->groupLabel ?? '';

        return $label === '' ? $info : $info . ' [' . str_replace(['[', ']'], '', MarkdownSyntax::clean($label)) . ']';
    }

    private function quote(BlockQuote $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $this->flattened->quoteDepth++;
        $this->column += 2;
        try {
            $quoted = MarkdownSyntax::quote($this->blocks($node->children));
        } finally {
            $this->flattened->quoteDepth--;
            $this->column -= 2;
        }

        return $this->flattened->captioned($node, $quoted, $node->caption, "\n\n");
    }

    /**
     * Markdown::titleLines(). A title holding bold would need a copy without it, which the engine path writes.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param string|null $label
     */
    private function titleLines(?array $title, ?string $label): string
    {
        $out = '';
        if ($title !== null) {
            $out = MarkdownSyntax::strongLine($this->oneLine($this->unwrapStrong($title)));
        }
        if ($label !== null && $label !== '') {
            $out .= MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($label));
        }

        return $out;
    }

    /**
     * Markdown::unwrapStrong(): bold in a bold title line would close the run early, so a strong without attributes
     * gives its children in its place. A node whose children change is copied, and its losses stay with the original.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function unwrapStrong(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $children = $node instanceof InlineFootnote ? null : $this->run->nodes->children($node);
            if ($node instanceof Strong && !MarkdownSyntax::hasAttributes($this->run->nodes->attrs($node->attrs))) {
                array_push($out, ...$this->unwrapStrong($node->children));
            } elseif ($children !== null) {
                $out[] = $this->withChildren($node, $this->unwrapStrong($children));
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function withChildren(InlineContent $node, array $children): InlineContent
    {
        if ($children === $this->run->nodes->children($node)) {
            return $node;
        }
        $copy = match (true) {
            $node instanceof Emphasis, $node instanceof Strong, $node instanceof Strike, $node instanceof Delete,
            $node instanceof Underline, $node instanceof Subscript, $node instanceof Superscript, $node instanceof Highlight,
            $node instanceof Insert, $node instanceof SmallCaps => $node->withChildren($children),
            $node instanceof Span, $node instanceof Link, $node instanceof InlineExtension => $node->withChildren($children),
            default => throw new UnsupportedNode(),
        };
        $this->run->losses->copied($copy, $node);

        return $copy;
    }

    /**
     * Markdown::list(). An ordered list style other than `1` records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function list(ListNode $node, string $mark): string
    {
        $marker = $node->marker;
        $ordered = $marker instanceof ListNodeMarkerOrdered;
        if ($ordered && $marker->style !== OrderedStyle::Decimal) {
            $message = 'Dropped the ordered list style "' . $marker->style->value . '" in Markdown';
            $this->run->losses->record($node, 'list-style-dropped', $message);
        }
        // A tight list writes a paragraph bare only as the first block of its item (C2-H-034). Where no item starts
        // with one, every paragraph has `<p>`, which Markdown gives only a loose list.
        $tight = $node->spacing === ListSpacing::Tight && !$this->paragraphsAllWrapped($node);
        $start = $ordered ? $marker->start ?? 1 : 1;
        $out = '';
        foreach ($node->children as $at => $item) {
            if (!$item instanceof ListItem) {
                throw new UnsupportedNode();
            }
            if (!$tight && $at > 0) {
                $out .= "\n";
            }
            // CommonMark reads at most nine digits in a marker, and takes the number of the first item alone.
            $number = $start + $at > 999_999_999 ? 1 : $start + $at;
            $prefix = $ordered ? $number . $mark . ' ' : $mark . ' ';
            $pad = strlen($prefix);
            if ($item->task !== null) {
                $prefix .= $item->task->mark === TaskMark::X ? '[x] ' : '[ ] ';
            }
            $this->column += $pad;
            try {
                $content = $this->itemContent($item->children, $tight, $mark);
            } finally {
                $this->column -= $pad;
            }
            $out .= MarkdownSyntax::withMarker($prefix, $content, $pad);
        }

        return $out . "\n";
    }

    /**
     * Markdown::itemContent(): a tight item drops the blank line between two blocks wherever the second interrupts.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     * @param bool $tight
     * @param string $mark
     */
    private function itemContent(array $children, bool $tight, string $mark): string
    {
        $out = '';
        $above = null;
        $aboveWritten = '';
        $run = new BlockRun();
        foreach ($children as $child) {
            $run->out = '';
            $this->writeBlock($run, $child);
            $written = $run->out;
            if ($written === '') {
                continue;
            }
            if ($tight && $child instanceof ThematicBreak && ($above instanceof Paragraph || $above instanceof BlockQuote)) {
                $written = "***\n\n";
            }
            // `- ---` is a thematic break on its own, which would end the list.
            if ($above === null && $mark === '-' && $child instanceof ThematicBreak) {
                $written = "***\n\n";
            }
            $joins = ($tight || $above instanceof ListNode) && str_ends_with($out, "\n\n");
            if ($joins && $this->separatorCanGo($written, $above, $aboveWritten)) {
                $out = substr($out, 0, -1);
            }
            $out .= $written;
            $above = $child;
            $aboveWritten = $written;
        }

        return $out;
    }

    private function paragraphsAllWrapped(ListNode $node): bool
    {
        $paragraph = false;
        foreach ($node->children as $item) {
            if (!$item instanceof ListItem) {
                return false;
            }
            $first = null;
            foreach ($item->children as $block) {
                $first ??= $block instanceof Comment ? null : $block;
            }
            // An unresolved include renders bare like a tight paragraph.
            if ($first instanceof Paragraph || $first instanceof IncludeNode) {
                return false;
            }
            foreach ($item->children as $block) {
                $paragraph = $paragraph || ($block instanceof Paragraph && $this->visible($block->children));
            }
        }

        return $paragraph;
    }

    /**
     * A paragraph of comments alone writes nothing.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $inlines
     */
    private function visible(array $inlines): bool
    {
        foreach ($inlines as $inline) {
            if (!$inline instanceof Comment) {
                return true;
            }
        }

        return false;
    }

    private function separatorCanGo(string $written, ?BlockContent $above, string $aboveWritten): bool
    {
        $closed = $above instanceof CodeBlock || $above instanceof ThematicBreak || $above instanceof Heading;

        return MarkdownSyntax::separatorCanGo($written, $closed || $above instanceof Paragraph, $closed, $aboveWritten);
    }

    private function carriedLineBlock(LineBlock $node): string
    {
        return $this->flattened->carriedLineBlock($node, $this->lineBlock($node));
    }

    private function lineBlock(LineBlock $node): string
    {
        $lines = [];
        foreach ($node->children as $line) {
            if (!$line instanceof Line) {
                continue;
            }
            $children = $line->children;
            if ($children !== [] && $children[count($children) - 1] instanceof HardBreak) {
                array_pop($children);
            }
            $lines[] = MarkdownSyntax::paragraphText($this->inline->verseLine($children));
        }

        return $lines === [] ? '' : implode($this->inline->singleLine > 0 ? '<br>' : "\\\n", $lines) . "\n\n";
    }

    /**
     * Markdown::footnoteSection(): the definitions and the inline notes in the order their nodes take in the tree.
     */
    private function footnoteSection(Document $doc, TypedMarkdownScan $scan): string
    {
        if ($this->profile !== null && !$this->profile->allowsBlockType(NodeType::Footnote->value)) {
            return '';
        }
        $definitions = [];
        $labels = $this->run->notes;
        foreach ($labels === null ? $scan->definitions : $labels->definitions as $note) {
            $depth = $this->run->linkDepth;
            $this->run->linkDepth = 0;
            try {
                $body = $this->blocks($note->children);
            } finally {
                $this->run->linkDepth = $depth;
            }
            $label = $labels?->of($note) ?? $note->key;
            $marker = '[^' . MarkdownSyntax::escapeHtml($this->run->gfmNoteLabels[$label] ?? $label) . ']: ';
            $definitions[spl_object_id($note)] = MarkdownSyntax::withMarker($marker, $body, 4);
        }
        if ($definitions === [] && $this->run->inlineNotes === []) {
            return '';
        }

        return $scan->ordered($doc, $definitions, $this->listTables);
    }

    private function frontmatter(Document $doc): string
    {
        if ($this->profile !== null && !$this->profile->allowsBlockType(NodeType::Frontmatter->value)) {
            return '';
        }
        $first = $doc->children[0] ?? null;
        if (!$first instanceof Frontmatter) {
            return '';
        }
        $value = str_ends_with($first->value, "\n") ? substr($first->value, 0, -1) : $first->value;

        return '---' . ($first->format === 'yaml' ? '' : $first->format) . "\n" . $value . "\n---\n\n";
    }
}
