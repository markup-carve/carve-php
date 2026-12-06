<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Export\BlockRun;
use MarkupCarve\Carve\Export\CodeFence;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\Markdown;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Options;

/**
 * The Markdown export of a readonly document, the output of Markdown for the kinds it covers. It returns null for a
 * document with a node Markdown would record a loss for, or one it does not write, and the caller exports it on the
 * engine path with the same bytes.
 *
 * @internal
 */
final class TypedMarkdownExport
{
    private TypedMarkdownRun $run;

    private TypedMarkdownLeaves $leaves;

    private TypedMarkdownInlines $inline;

    private TypedMarkdownTables $tables;

    public function __construct(private Options $o)
    {
    }

    public function export(Document $doc): ?string
    {
        $this->run = new TypedMarkdownRun();
        $this->leaves = new TypedMarkdownLeaves($this->o, $this->run, $doc);
        $this->inline = new TypedMarkdownInlines($this->run, $this->leaves);
        $this->tables = new TypedMarkdownTables($this, $this->inline);
        try {
            $scan = new TypedMarkdownScan($this->run, $this->leaves);
            $scan->document($doc);
            (new TypedMarkdownSlugs($this->leaves))->collect($doc->children);
            $written = $this->blocks($doc->children) . $this->footnoteSection($doc, $scan);
        } catch (UnsupportedNode) {
            return null;
        }
        $body = rtrim((string)preg_replace('/^\n+/', '', $written));
        $head = $this->frontmatter($doc);
        if ($body === '') {
            return $head === '' ? '' : rtrim($head) . "\n";
        }

        return Exporter::stripBidi($head . $body . "\n");
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $list
     */
    public function blocks(array $list): string
    {
        $run = new BlockRun();
        $this->writeBlocks($run, $list);

        return $run->out;
    }

    /**
     * @param \MarkupCarve\Carve\Export\BlockRun $run
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $list
     */
    private function writeBlocks(BlockRun $run, array $list): void
    {
        $this->run->enter();
        foreach ($list as $node) {
            $this->writeBlock($run, $node);
        }
        $this->run->depth--;
    }

    /**
     * Markdown::writeBlock(): a list after a list with the same marker takes the other one; a flattened container
     * writes its blocks into the run of its siblings.
     */
    private function writeBlock(BlockRun $run, BlockContent $node): void
    {
        if ($node instanceof ListNode) {
            $mark = self::listMark($node);
            $used = $run->previous === $mark ? self::alternateMark($mark) : $mark;
            self::attributesLoss($node->attrs);
            $run->out .= $this->list($node, $used);
            $run->previous = $used;

            return;
        }
        if (!$this->writeFlat($run, $node)) {
            $this->writeText($run, $this->block($node));
        }
    }

    /**
     * The containers Markdown has no form for; a div records a loss, and an unexpanded include writes its source line.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function writeFlat(BlockRun $run, BlockContent $node): bool
    {
        if ($node instanceof Admonition || $node instanceof Directive) {
            self::attributesLoss($node->attrs);
            $this->writeText($run, $this->titleLines($node->title, $node->groupLabel));
            $this->writeBlocks($run, $node->children);

            return true;
        }
        if ($node instanceof DefinitionList) {
            self::attributesLoss($node->attrs);
            $this->definitionList($run, $node);

            return true;
        }
        if ($node instanceof IncludeNode) {
            $this->include($run, $node->children ?? throw new UnsupportedNode());

            return true;
        }

        return false;
    }

    /**
     * An expanded include: its references take the definitions of the included file.
     *
     * @param \MarkupCarve\Carve\Export\BlockRun $run
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     */
    private function include(BlockRun $run, array $children): void
    {
        $outer = $this->leaves->linkDefs;
        $this->leaves->linkDefs = [];
        foreach ($children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->leaves->linkDefs[$child->key] ??= $child;
            }
        }
        $this->leaves->includeDepth++;
        try {
            $this->writeBlocks($run, $children);
        } finally {
            $this->leaves->includeDepth--;
            $this->leaves->linkDefs = $outer;
        }
    }

    private function writeText(BlockRun $run, string $written): void
    {
        if ($written === '') {
            return;
        }
        $run->out .= $written;
        $run->previous = null;
    }

    private function definitionList(BlockRun $run, DefinitionList $node): void
    {
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $this->writeText($run, Markdown::strongLine($this->inline->inlines($child->children)));
            } elseif ($child instanceof DefinitionDescription) {
                $this->writeBlocks($run, $child->children);
            }
        }
    }

    /**
     * Markdown::attributesLoss(): Markdown drops the attributes of a block, which records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private static function attributesLoss(?Attributes $attrs): void
    {
        if ($attrs !== null && Markdown::hasAttributes(Attrs::fromAttributes($attrs))) {
            throw new UnsupportedNode();
        }
    }

    /**
     * A flattened caption records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private static function noCaption(?Caption $caption): void
    {
        if ($caption !== null) {
            throw new UnsupportedNode();
        }
    }

    public function block(BlockContent $node): string
    {
        if ($node instanceof Admonition || $node instanceof Directive || $node instanceof DefinitionList || $node instanceof IncludeNode) {
            $run = new BlockRun();
            $this->writeBlock($run, $node);

            return $run->out;
        }

        return match (true) {
            $node instanceof Paragraph => $this->paragraph($node),
            $node instanceof Heading => $this->heading($node),
            $node instanceof CodeBlock => $this->codeBlock($node),
            $node instanceof BlockQuote => $this->quote($node),
            $node instanceof ListNode => $this->attributed($node->attrs, fn (): string => $this->list($node, self::listMark($node))),
            $node instanceof ThematicBreak => $this->attributed($node->attrs, static fn (): string => "---\n\n"),
            $node instanceof Table => $this->attributed($node->attrs, fn (): string => $this->tables->table($node)),
            default => $this->rareBlock($node),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rareBlock(BlockContent $node): string
    {
        return match (true) {
            $node instanceof LineBlock => $this->attributed($node->attrs, fn (): string => $this->lineBlock($node)),
            $node instanceof FigureGroup => $this->attributed($node->attrs, fn (): string => $this->figureGroup($node)),
            $node instanceof LinkReferenceDefinition
                => $this->leaves->linkDefinition($node, isset($this->leaves->referenced[$node->key])),
            $node instanceof AbbreviationDef
                => '*[' . Markdown::escapeHtml($node->key) . ']: ' . Markdown::escapeHtml($node->expansion) . "\n\n",
            $node instanceof Footnote, $node instanceof Comment, $node instanceof Frontmatter => '',
            // Raw blocks record a loss; divs, extensions and snippets have writers of their own.
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \Closure(): string $write
     */
    private function attributed(?Attributes $attrs, Closure $write): string
    {
        self::attributesLoss($attrs);

        return $write();
    }

    private function paragraph(Paragraph $node): string
    {
        self::noCaption($node->caption);
        self::attributesLoss($node->attrs);

        return Markdown::paragraphText($this->inline->inlines($node->children)) . "\n\n";
    }

    private function heading(Heading $node): string
    {
        self::attributesLoss($node->attrs);
        $inline = $this->oneLine($node->children);
        $text = Markdown::trimSpace((string)preg_replace('/[\r\n]+/', ' ', $inline));
        // A closing run of `#` would be read as the optional closing sequence.
        $text = (string)preg_replace('/(^|[ \t])(#+)$/D', '$1\\\\$2', $text);

        return str_repeat('#', min($node->level, 6)) . ($text === '' ? '' : ' ' . $text) . "\n\n";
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

    private function codeBlock(CodeBlock $node): string
    {
        self::noCaption($node->caption);
        self::attributesLoss($node->attrs);
        $content = Markdown::clean($node->value);
        $info = $this->fenceInfo($node);
        $delimiter = CodeFence::safe($content, str_contains($info, '`') ? '~' : '`');
        $body = $content === '' || str_ends_with($content, "\n") ? $content : $content . "\n";
        $separator = $delimiter[0] === '~' && str_starts_with($info, '~') ? ' ' : '';

        return $delimiter . $separator . $info . "\n" . $body . $delimiter . "\n\n";
    }

    /**
     * Markdown::fenceInfo(): the language, the title in quotes where there is a language, and the group label. A title
     * without a language records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function fenceInfo(CodeBlock $node): string
    {
        $token = preg_split('/[ \t\n]/', Markdown::clean($node->syntax ?? ''))[0] ?? '';
        $title = Attrs::fromAttributes($node->attrs)?->exact('title');
        if ($title === null && $node->title !== null) {
            $title = (new TypedMarkdownSlugs($this->leaves))->plain($node->title, false);
        }
        $info = $token;
        if ($title !== null) {
            $info .= $token !== '' ? ' "' . Markdown::escapeTitle($title) . '"' : throw new UnsupportedNode();
        }
        $label = $node->groupLabel ?? '';

        return $label === '' ? $info : $info . ' [' . str_replace(['[', ']'], '', Markdown::clean($label)) . ']';
    }

    private function quote(BlockQuote $node): string
    {
        self::noCaption($node->caption);
        self::attributesLoss($node->attrs);

        return Markdown::quote($this->blocks($node->children));
    }

    /**
     * Markdown::titleLines(). A title holding bold would need a copy without it, which the engine path writes.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param string|null $label
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function titleLines(?array $title, ?string $label): string
    {
        $out = '';
        if ($title !== null) {
            if (self::holdsStrong($title)) {
                throw new UnsupportedNode();
            }
            $out = Markdown::strongLine($this->oneLine($title));
        }
        if ($label !== null && $label !== '') {
            $out .= Markdown::strongLine(Markdown::escapeText($label));
        }

        return $out;
    }

    /**
     * Whether Markdown::unwrapStrong() would change `$nodes`: a strong outside an inline footnote.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private static function holdsStrong(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Strong) {
                return true;
            }
            if (!$node instanceof InlineFootnote && self::holdsStrong(TypedMarkdownNodes::children($node) ?? [])) {
                return true;
            }
        }

        return false;
    }

    private static function listMark(ListNode $node): string
    {
        $marker = $node->marker;
        if ($marker instanceof ListNodeMarkerOrdered) {
            return $marker->delimiter === ')' ? ')' : '.';
        }
        $char = $marker->char ?? null;

        return $char === '*' || $char === '+' ? $char : '-';
    }

    private static function alternateMark(string $mark): string
    {
        return match ($mark) {
            '.' => ')',
            ')' => '.',
            '-' => '*',
            default => '-',
        };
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
        if ($ordered && $marker->style !== '1') {
            throw new UnsupportedNode();
        }
        $tight = $node->spacing === 'tight';
        $counter = $ordered ? $marker->start ?? 1 : 1;
        $out = '';
        foreach ($node->children as $at => $item) {
            if (!$item instanceof ListItem) {
                throw new UnsupportedNode();
            }
            if (!$tight && $at > 0) {
                $out .= "\n";
            }
            $prefix = $ordered ? ($counter++) . $mark . ' ' : $mark . ' ';
            $pad = strlen($prefix);
            if ($item->task !== null) {
                $prefix .= $item->task->mark === 'x' || $item->task->mark === 'X' ? '[x] ' : '[ ] ';
            }
            $out .= Markdown::withMarker($prefix, $this->itemContent($item->children, $tight), $pad);
        }

        return $out . "\n";
    }

    /**
     * Markdown::itemContent(): a tight item drops the blank line between two blocks wherever the second interrupts.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     * @param bool $tight
     */
    private function itemContent(array $children, bool $tight): string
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
            $joins = ($tight || $above instanceof ListNode) && str_ends_with($out, "\n\n");
            if ($joins && self::separatorCanGo($written, $above, $aboveWritten)) {
                $out = substr($out, 0, -1);
            }
            $out .= $written;
            $above = $child;
            $aboveWritten = $written;
        }

        return $out;
    }

    private static function separatorCanGo(string $written, ?BlockContent $above, string $aboveWritten): bool
    {
        $closed = $above instanceof CodeBlock || $above instanceof ThematicBreak || $above instanceof Heading;

        return Markdown::separatorCanGo($written, $closed || $above instanceof Paragraph, $closed, $aboveWritten);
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
            $lines[] = Markdown::paragraphText($this->inline->verseLine($children));
        }

        return $lines === [] ? '' : implode("\\\n", $lines) . "\n\n";
    }

    /**
     * Markdown::figureGroup(): its panels one after another. A caption on the group or on a panel records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function figureGroup(FigureGroup $node): string
    {
        self::noCaption($node->caption);
        $out = '';
        foreach ($node->children as $child) {
            if (($child instanceof Paragraph || $child instanceof CodeBlock || $child instanceof BlockQuote) && $child->caption !== null) {
                throw new UnsupportedNode();
            }
            $out .= $this->block($child);
        }

        return $out;
    }

    /**
     * Markdown::footnoteSection(): the definitions and the inline notes in the order their nodes take in the tree.
     */
    private function footnoteSection(Document $doc, TypedMarkdownScan $scan): string
    {
        $definitions = [];
        foreach ($scan->definitions as $note) {
            $depth = $this->run->linkDepth;
            $this->run->linkDepth = 0;
            try {
                $body = $this->blocks($note->children);
            } finally {
                $this->run->linkDepth = $depth;
            }
            $definitions[spl_object_id($note)] = Markdown::withMarker('[^' . Markdown::escapeHtml($note->key) . ']: ', $body, 4);
        }
        if ($definitions === [] && $this->run->inlineNotes === []) {
            return '';
        }

        return $scan->ordered($doc, $definitions);
    }

    private function frontmatter(Document $doc): string
    {
        foreach ($doc->children as $child) {
            if ($child instanceof Frontmatter) {
                $value = str_ends_with($child->value, "\n") ? substr($child->value, 0, -1) : $child->value;

                return '---' . ($child->format === 'yaml' ? '' : $child->format) . "\n" . $value . "\n---\n\n";
            }
        }

        return '';
    }
}
