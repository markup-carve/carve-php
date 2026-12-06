<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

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
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\Section;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\Text as Sgr;
use MarkupCarve\Carve\Html\Typed\TypedChildren;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Options;

/**
 * The plain-text and ANSI exports of a readonly document, the output of Text for the kinds it covers. It returns null
 * for a document with a node Text would record a loss for, or one it does not write, and the caller exports it on
 * the engine path with the same bytes.
 *
 * @internal
 */
final class TypedTextExport
{
    use TypedChildren;

    private TypedTextInlines $inline;

    private TypedTextTables $tables;

    /**
     * The keys of resolved link and image references, whose definitions write no line.
     *
     * @var array<string, true>
     */
    private array $referenced = [];

    private int $listDepth = 0;

    private int $indentBase = 0;

    public function __construct(private Options $o, private bool $ansi)
    {
    }

    public function export(Document $doc): ?string
    {
        try {
            $footnotes = $this->scan($doc);
            $this->inline = new TypedTextInlines($this->o, $this->ansi, $doc, $footnotes);
            $this->tables = new TypedTextTables($this, $this->inline);
            $body = (string)preg_replace('/\n{3,}/', "\n\n", $this->blocks($doc->children) . $this->footnoteSection($doc));
        } catch (UnsupportedNode) {
            return null;
        }
        // The plain target keeps the indentation of its first line, which may be code; ANSI trims both ends.
        $text = $this->ansi ? Sgr::trim($body) : Sgr::trimEnd((string)preg_replace('/^\n+/', '', $body));

        return Exporter::stripBidi(str_replace(Sgr::NBSP_HOLD, ' ', $text . "\n"));
    }

    /**
     * The footnote keys, and the referenced link keys, of the whole tree; a kind with its own writer, or an
     * abbreviation definition, whose line depends on a second run, sends the document to the engine path.
     *
     * @return array<string, true>
     */
    private function scan(Document $doc): array
    {
        $footnotes = [];
        $this->scanNodes($doc->children, $footnotes);

        return $footnotes;
    }

    /**
     * @param array<object> $nodes
     * @param array<string, true> $footnotes
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function scanNodes(array $nodes, array &$footnotes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Footnote) {
                $footnotes[$node->key] = true;
            } elseif (($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null)) {
                if ($node->key !== null) {
                    $this->referenced[$node->key] = true;
                }
            } elseif ($node instanceof AbbreviationDef) {
                throw new UnsupportedNode();
            }
            // A kind the walk does not know (an extension, a snippet) sends the document to the engine path.
            $children = $this->childrenOf($node)[1];
            if ($children !== []) {
                $this->scanNodes($children, $footnotes);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $list
     */
    public function blocks(array $list): string
    {
        $this->inline->enter();
        $out = '';
        foreach ($list as $node) {
            $out .= $this->block($node);
        }
        $this->inline->depth--;

        return $out;
    }

    private function block(BlockContent $node): string
    {
        return match (true) {
            $node instanceof Paragraph => $this->captioned($this->inline->inlines($node->children) . "\n\n", $node->caption),
            $node instanceof Heading => $this->heading($node->level, $this->inline->inlines($node->children)),
            $node instanceof ListNode => $this->list($node),
            $node instanceof CodeBlock => $this->captioned($this->codeBlock($node), $node->caption),
            $node instanceof BlockQuote => $this->captioned($this->quote($node->children), $node->caption, true),
            $node instanceof ThematicBreak => $this->ansi ? $this->inline->style(str_repeat('─', 40), Sgr::DIM) . "\n\n" : "---\n\n",
            default => $this->rareBlock($node),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rareBlock(BlockContent $node): string
    {
        return match (true) {
            $node instanceof Admonition, $node instanceof Directive, $node instanceof Div
                => $this->titleLine($node->title, $node->groupLabel) . $this->blocks($node->children),
            $node instanceof LineBlock => $this->lineBlock($node),
            $node instanceof DefinitionList => $this->definitionList($node),
            $node instanceof FigureGroup => $this->figureGroup($node),
            $node instanceof LinkReferenceDefinition => $this->linkDefinition($node),
            $node instanceof Section => $this->blocks($node->children),
            // An unexpanded include records a loss.
            $node instanceof IncludeNode => $this->blocks($node->children ?? throw new UnsupportedNode()),
            $node instanceof RawBlock => $this->rawBlock($node),
            default => $this->tables->block($node),
        };
    }

    public function captionLine(Caption $caption): string
    {
        return (string)preg_replace('/[ \t\r]*(?:\n[ \t\r]*)+/', ' ', Sgr::trim($this->blocks($caption->children)));
    }

    public function captionBlock(Caption $caption): string
    {
        $line = $this->captionLine($caption);

        return $this->ansi ? $this->inline->style($line, Sgr::ITALIC . Sgr::DIM) . "\n\n" : $line . "\n\n";
    }

    private function captioned(string $host, ?Caption $caption, bool $quote = false): string
    {
        if ($caption === null) {
            return $host;
        }

        return Sgr::trimEnd($host) . ($quote ? "\n\n" : "\n") . $this->captionBlock($caption);
    }

    /**
     * Text::titleLine(). ANSI writes a strong title without its strong, which a readonly title would need copied.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param string|null $label
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function titleLine(?array $title, ?string $label): string
    {
        $out = '';
        if ($title !== null && $title !== []) {
            if ($this->ansi && $this->holdsStrong($title)) {
                throw new UnsupportedNode();
            }
            $text = $this->inline->inlines($title);
            if ($text !== '') {
                $out .= $this->inline->style($text, Sgr::BOLD) . "\n\n";
            }
        }
        if ($label !== null && $label !== '') {
            $out .= $this->inline->style($this->inline->clean($label), Sgr::BOLD) . "\n\n";
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function holdsStrong(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node && (new NodeWalker($node))->filter(Strong::class)->valid()) {
                return true;
            }
        }

        return false;
    }

    private function heading(int $level, string $content): string
    {
        if (!$this->ansi) {
            return $content . "\n\n";
        }
        $color = Sgr::HEADING_COLORS[min($level, 6) - 1] ?? Sgr::FG_BRIGHT_WHITE;
        $out = $this->inline->style($content, Sgr::BOLD . $color);
        if ($level <= 2) {
            $rule = str_repeat($level === 1 ? '═' : '─', Sgr::displayWidth(Sgr::stripAnsi($content)));
            $out .= "\n" . $this->inline->style($rule, $color);
        }

        return $out . "\n\n";
    }

    private function codeBlock(CodeBlock $node): string
    {
        $content = $this->inline->clean($node->value);
        $out = '';
        if ($node->title !== null && $node->title !== []) {
            $out .= $this->inline->style($this->inline->inlines($node->title), Sgr::BOLD) . "\n\n";
        }
        if ($node->groupLabel !== null && $node->groupLabel !== '') {
            $out .= $this->inline->style($this->inline->clean($node->groupLabel), Sgr::BOLD) . "\n\n";
        }
        if (!$this->ansi) {
            return $out . $content . "\n";
        }
        if ($node->syntax !== null && $node->syntax !== '') {
            $out .= $this->inline->style('┌── ' . $this->inline->clean($node->syntax) . ' ', Sgr::DIM) . "\n";
        }
        $ends = str_ends_with($content, "\n");
        $lines = $content === '' ? [] : explode("\n", $ends ? substr($content, 0, -1) : $content);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            $out .= $this->inline->style('  ' . $line, Sgr::FG_BRIGHT_WHITE) . ($index < $last || $ends ? "\n" : '');
        }

        return $out . "\n";
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     */
    private function quote(array $children): string
    {
        $body = $this->blocks($children);
        if (!$this->ansi) {
            return '"' . Sgr::trim($body) . "\"\n\n";
        }

        // The bar marks every line the quote contains, and none of the blank lines between its blocks.
        return Sgr::prefixLines($body, $this->inline->style('│', Sgr::FG_CYAN . Sgr::DIM) . ' ');
    }

    private function list(ListNode $node): string
    {
        $this->listDepth++;
        $out = '';
        $ordered = $node->marker instanceof ListNodeMarkerOrdered;
        $counter = $node->marker instanceof ListNodeMarkerOrdered ? $node->marker->start ?? 1 : 1;
        $tight = $node->spacing === 'tight';
        foreach ($node->children as $item) {
            if (!$item instanceof ListItem) {
                continue;
            }
            $indent = str_repeat('  ', max(0, $this->listDepth - 1 - $this->indentBase));
            $mark = $this->itemMarker($ordered, $counter++, $item->task?->mark);
            // A comment writes nothing, so it does not take the marker line from the first visible block.
            $children = array_values(array_filter($item->children, static fn (BlockContent $child): bool => !$child instanceof Comment));
            $first = $children === [] ? '' : $this->blocks([$children[0]]);
            $content = $this->itemRest(array_slice($children, 1), $tight, $first);
            $out .= $indent . $mark . ' ' . Sgr::trim($content) . "\n";
        }
        $this->listDepth--;

        return $this->ansi && $this->listDepth > 0 ? $out : $out . "\n";
    }

    private function taskBox(string $task): string
    {
        return $task === 'x' || $task === 'X'
            ? $this->inline->style('☑', Sgr::FG_GREEN) : $this->inline->style('☐', Sgr::FG_BRIGHT_BLACK);
    }

    private function itemMarker(bool $ordered, int $counter, ?string $task): string
    {
        if ($ordered) {
            if (!$this->ansi) {
                return $counter . '.';
            }
            $number = $this->inline->style($counter . '.', Sgr::FG_YELLOW);

            return $task === null ? $number : $number . ' ' . $this->taskBox($task);
        }
        if (!$this->ansi) {
            return '-';
        }

        return $task === null ? $this->inline->style('•', Sgr::FG_CYAN) : $this->taskBox($task);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $rest
     * @param bool $tight
     * @param string $first
     */
    private function itemRest(array $rest, bool $tight, string $first): string
    {
        $content = $first;
        foreach ($rest as $child) {
            if ($child instanceof ListNode) {
                if (!$this->ansi && $tight && str_ends_with($content, "\n\n")) {
                    $content = substr($content, 0, -1);
                }
                $content .= $this->blocks([$child]);

                continue;
            }
            $base = $this->indentBase;
            $this->indentBase = $this->listDepth;
            $content .= Sgr::prefixLines($this->blocks([$child]), str_repeat('  ', $this->listDepth - $base));
            $this->indentBase = $base;
        }

        return $content;
    }

    private function lineBlock(LineBlock $node): string
    {
        $out = '';
        foreach ($node->children as $line) {
            if (!$line instanceof Line) {
                continue;
            }
            $children = $line->children;
            if ($children !== [] && $children[count($children) - 1] instanceof HardBreak) {
                array_pop($children);
            }
            $out .= $this->inline->inlines($children) . "\n";
        }

        return $out . "\n";
    }

    private function definitionList(DefinitionList $node): string
    {
        $out = '';
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $out .= $this->inline->style($this->inline->inlines($child->children), Sgr::BOLD . Sgr::FG_YELLOW) . "\n";
            } elseif ($child instanceof DefinitionDescription) {
                $out .= '  ' . Sgr::trim($this->blocks($child->children)) . "\n";
            }
        }

        return $out . "\n";
    }

    private function figureGroup(FigureGroup $node): string
    {
        $out = $node->caption === null ? '' : $this->captionBlock($node->caption);
        foreach ($node->children as $child) {
            $out .= $this->panel($child);
        }

        return $out;
    }

    /**
     * Text::panel(): a captioned panel writes its caption line above it.
     */
    private function panel(BlockContent $node): string
    {
        $caption = $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote ? $node->caption : null;
        if ($caption === null) {
            return $this->block($node);
        }
        $line = $this->captionLine($caption);
        $host = Sgr::trim($this->block($node->withCaption(null)));

        return ($this->ansi ? $this->inline->style($line, Sgr::ITALIC . Sgr::DIM) : $line) . "\n" . $host . "\n\n";
    }

    /**
     * The plain target drops a raw block, which records a loss; ANSI shows it dimmed.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rawBlock(RawBlock $node): string
    {
        if (!$this->ansi) {
            throw new UnsupportedNode();
        }
        $value = str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value;

        return $this->inline->style('[raw:' . $this->inline->clean($node->format) . '] ' . $this->inline->clean($value), Sgr::DIM) . "\n\n";
    }

    private function linkDefinition(LinkReferenceDefinition $node): string
    {
        if (isset($this->referenced[$node->key])) {
            return '';
        }
        $href = $this->inline->destination(Exporter::stripBidi($this->inline->clean($node->href)));
        $title = $node->tooltip === null ? '' : ' "' . $this->inline->clean($node->tooltip) . '"';

        return $this->inline->style('[' . $this->inline->clean($node->key) . ']:' . ($href === '' ? '' : ' ' . $href) . $title, Sgr::DIM)
            . "\n\n";
    }

    /**
     * The first definition of each key, among the document's blocks and those of its expanded includes.
     */
    private function footnoteSection(Document $doc): string
    {
        $out = '';
        $keys = [];
        foreach ($this->definitions($doc->children) as $note) {
            if (isset($keys[$note->key])) {
                continue;
            }
            $keys[$note->key] = true;
            $links = $this->inline->linkDepth;
            $this->inline->linkDepth = 0;
            $body = Sgr::trim($this->blocks($note->children));
            $this->inline->linkDepth = $links;
            $key = $this->inline->clean($note->key);
            $label = $this->ansi ? $this->inline->style('[^' . $key . ']', Sgr::FG_CYAN . Sgr::DIM) : '[^' . $key . ']:';
            $out .= $label . ' ' . $body . "\n";
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private function definitions(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof IncludeNode) {
                array_push($out, ...$this->definitions($node->children ?? []));
            } elseif ($node instanceof Footnote) {
                $out[] = $node;
            }
        }

        return $out;
    }
}
