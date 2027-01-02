<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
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
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\TypedIncludeText;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * One run of the plain-text or ANSI export of a readonly document: the output and the losses of Text.
 *
 * @internal
 */
final class TypedTextExport
{
    private TypedTextInlines $inline;

    private TypedTextTables $tables;

    private TypedExporters $exporters;

    private ?TypedExportProfile $profile = null;

    private bool $abbreviations = false;

    /**
     * The node slots of each node class the scan met.
     *
     * @var array<class-string, array<string>>
     */
    private array $slots = [];

    /**
     * The document the run writes: the caller's, or its copy with the snippet uses expanded.
     */
    private Document $doc;

    /**
     * The keys of resolved link and image references, whose definitions write no line.
     *
     * @var array<string, true>
     */
    private array $referenced = [];

    /**
     * Set where the document holds an included file, whose keys are its own.
     */
    private ?TypedUsedDefinitions $usedDefinitions = null;

    private int $listDepth = 0;

    private int $indentBase = 0;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Export\ExportTarget $target
     * @param array<string, true> $expandedBefore The (term, expansion) pairs the first run wrote, whose definitions
     *   write no line.
     */
    public function __construct(private Options $o, private ExportTarget $target, private array $expandedBefore = [])
    {
    }

    /**
     * The text of `$doc`; the losses of the run are in losses(), the abbreviation pairs it wrote in expanded().
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Export\Typed\TypedStandIns|null $standIns Set for a
     *   tree whose snippet uses are expanded: the authored node each placed node stands for.
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $parsed The value the tree's parse resolved it with.
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles The file of each reference in a snippet copy.
     */
    public function export(
        Document $doc,
        ?TypedStandIns $standIns = null,
        ?HeadingIds $parsed = null,
        ?TypedCopyFiles $copyFiles = null,
    ): string {
        $nodes = new TypedMarkdownNodes();
        $scan = $this->scan($doc, $nodes);
        $losses = new TypedExportLosses(writesFallback: true);
        $uses = $scan->snippetUses;
        if ($standIns !== null) {
            $losses->standIns($standIns);
        } elseif ($scan->snippetUses) {
            // C2-N-091: the export reads the tree its snippet uses expanded in.
            $refs = new TypedMarkdownCopyRefs($doc, $this->o);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $expanded = $snippets->expand($doc);
            if ($snippets->headingCopies) {
                // The headings take new ids, and every reference to them resolves again (ExportHeadingIds).
                $resolved = new TypedResolvedView($doc, $this->o, $parsed, target: $this->target);
                [$doc, $copies, $copyFiles] = [$resolved->document, $resolved->standIns, $resolved->copyFiles];
            } else {
                [$doc, $copies, $copyFiles] = [$expanded, $snippets->standIns(), $snippets->copyFiles()];
            }
            $losses->standIns($copies);
            $scan = $this->scan($doc, $nodes);
        }
        $this->exporters = new TypedExporters($this->o, $this->target);
        $this->inline = new TypedTextInlines($this->o, $this->target, $doc, $scan->footnotes, $losses, $nodes, $this->exporters);
        $this->inline->abbreviationDefs = $scan->abbreviationDefs;
        $this->inline->notes = $scan->includes ? new TypedNoteLabels($doc, $nodes, null, $copyFiles) : null;
        $this->usedDefinitions = $this->inline->notes === null
            ? null : new TypedUsedDefinitions($doc, $this->inline->notes, $copyFiles);
        if ($uses || $scan->snippetDefinitions || $nodes->extensions) {
            $refs = new TypedMarkdownCopyRefs($doc, $this->o);
            $this->inline->targets = new TypedMarkdownTargets(new TypedMarkdownSnippets($doc, $refs), $doc);
        }
        if ($this->o->profile !== RenderProfile::Full) {
            $this->profile = new TypedExportProfile($this->o->profile, $this->o, $doc, $this->inline, $nodes, $losses);
            $this->inline->profile = $this->profile;
        }
        $this->tables = new TypedTextTables($this, $this->inline);
        $this->doc = $doc;
        $this->abbreviations = $scan->abbreviations;
        $body = (string)preg_replace('/\n{3,}/', "\n\n", $this->blocks($doc->children) . $this->footnoteSection($doc));
        // The plain target keeps the indentation of its first line, which may be code; ANSI trims both ends.
        $ansi = $this->inline->ansi;
        $text = $ansi ? AnsiText::trim($body) : AnsiText::trimEnd((string)preg_replace('/^\n+/', '', $body));

        return ExportText::stripBidi(str_replace([AnsiText::BLANK_HOLD, AnsiText::NBSP_HOLD], ['', ' '], $text . "\n"));
    }

    /**
     * The document the run wrote: the caller's, or its copy with the snippet uses expanded.
     */
    public function document(): Document
    {
        return $this->doc;
    }

    /**
     * Whether the tree holds an abbreviation definition, whose line depends on what a first run wrote.
     */
    public function abbreviations(): bool
    {
        return $this->abbreviations;
    }

    public function losses(): TypedExportLosses
    {
        return $this->inline->losses;
    }

    /**
     * @return array<string, true>
     */
    public function expanded(): array
    {
        return $this->inline->expanded;
    }

    /**
     * Text::export(): the footnote keys, the referenced link keys and the abbreviation definitions of the whole tree.
     */
    private function scan(Document $doc, TypedMarkdownNodes $nodes): TypedTextScan
    {
        $scan = new TypedTextScan();
        foreach ($doc->children as $child) {
            if ($child instanceof AbbreviationDef) {
                $scan->abbreviationDefs[$child->key] ??= $child;
            }
        }
        $this->scanNodes($doc, $scan, $nodes);

        return $scan;
    }

    /**
     * Exporter::eachNode(): every node below the document, the nodes in fields included, of the named
     * slots of an extension only the caption of a list table.
     */
    private function scanNodes(Document $doc, TypedTextScan $scan, TypedMarkdownNodes $nodes): void
    {
        /** @var array<\MarkupCarve\Carve\Ast\Node> $stack */
        $stack = $doc->children;
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node instanceof Text || $node instanceof SoftBreak) {
                continue;
            }
            // The type, not instanceof: a test against a class not loaded yet looks it up on every node.
            match ($node->type()) {
                NodeType::Footnote, NodeType::Link, NodeType::Image, NodeType::IncludeNode => $this->keyed($node, $scan),
                NodeType::AbbreviationDef => $scan->abbreviations = true,
                NodeType::SnippetUse => $scan->snippetUses = true,
                NodeType::SnippetDefinition => $scan->snippetDefinitions = true,
                NodeType::BlockExtension, NodeType::InlineExtension, NodeType::LeafExtension
                    => array_push($stack, ...$this->claimed($node, $nodes)),
                default => null,
            };
            foreach ($this->slots[$node::class] ??= $this->nodeSlots($node) as $slot) {
                $value = $node->{$slot};
                if ($value instanceof Node) {
                    $stack[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $kid) {
                        if ($kid instanceof Node) {
                            $stack[] = $kid;
                        }
                    }
                }
            }
        }
    }

    /**
     * The nodes of an extension that its fallback does not hold and the export writes.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function claimed(Node $node, TypedMarkdownNodes $nodes): array
    {
        $nodes->extensions = true;

        $caption = $node instanceof BlockExtension ? (new TypedListTableTitle())->caption($node) : [];

        return array_values(array_filter($caption, static fn (InlineContent $inline): bool => $inline instanceof Node));
    }

    /**
     * An expanded include, a footnote definition, or a resolved link or image reference, whose definition writes no line.
     */
    private function keyed(Node $node, TypedTextScan $scan): void
    {
        if ($node instanceof Footnote) {
            $scan->footnotes[$node->key] = true;

            return;
        }
        if ($node instanceof IncludeNode) {
            $scan->includes = $scan->includes || $node->children !== null;

            return;
        }
        $resolved = ($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null);
        if ($resolved && $node->key !== null) {
            $this->referenced[$node->key] = true;
        }
    }

    /**
     * The slots of a kind that can hold nodes, a kind's named extension slots aside.
     *
     * @return array<string>
     */
    private function nodeSlots(Node $node): array
    {
        $slots = [];
        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $slot) {
            if (!str_contains($slot, '.') && property_exists($node, $slot)) {
                $slots[] = $slot;
            }
        }

        return $slots;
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
        if ($this->profile !== null && $node instanceof Node) {
            $degraded = $this->profile->block($node);
            if ($degraded !== null) {
                return $this->degraded($degraded);
            }
        }

        return match (true) {
            $node instanceof Paragraph => $this->captioned($this->inline->inlines($node->children) . "\n\n", $node->caption),
            $node instanceof Heading => $this->heading($node->level, $this->inline->inlines($node->children)),
            $node instanceof ListNode => $this->list($node),
            $node instanceof CodeBlock => $this->captioned($this->codeBlock($node), $node->caption),
            $node instanceof BlockQuote => $this->captioned($this->quote($node->children), $node->caption, true),
            $node instanceof ThematicBreak => $this->inline->ansi
                ? $this->inline->style(str_repeat('─', 40), AnsiText::DIM) . "\n\n" : "---\n\n",
            default => $this->rareBlock($node),
        };
    }

    /**
     * The paragraphs of a block the profile degrades, each line of one on a line of its own.
     *
     * @param array<array<string>> $paragraphs
     */
    private function degraded(array $paragraphs): string
    {
        $out = [];
        foreach ($paragraphs as $lines) {
            $out[] = $this->inline->clean(implode("\n", array_map($this->inline->htmlText(...), $lines)));
        }

        return $out === [] ? '' : implode("\n\n", $out) . "\n\n";
    }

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
            $node instanceof IncludeNode => $this->includeBlock($node),
            $node instanceof RawBlock => $this->rawBlock($node),
            // Extension and abbreviation classes are rarely loaded, and a test against one not loaded looks it up.
            $this->inline->nodes->extensions || $this->abbreviations => $this->extensionBlock($node),
            default => $this->tables->block($node),
        };
    }

    private function extensionBlock(BlockContent $node): string
    {
        return match (true) {
            $node instanceof BlockExtension => $this->blockExtension($node),
            $node instanceof LeafExtension => $node->children === [] ? '' : $this->inline->inlines($node->children) . "\n\n",
            $node instanceof AbbreviationDef => $this->abbreviationDefinition($node),
            default => $this->tables->block($node),
        };
    }

    /**
     * An exporter reads its fallback with real empty code lines. Where its output holds that text, the lines are marked
     * again, so that the join of blank lines keeps them.
     */
    private function blockExtension(BlockExtension $node): string
    {
        $title = new TypedListTableTitle();
        $write = fn (): string => $this->titleLine($title->caption($node), $title->label($node))
            . $this->blocks($node->fallback !== [] ? $node->fallback : $node->children);
        if (!$this->exporters->has($node)) {
            return $write();
        }
        $marked = [];
        $output = $this->exporters->output($node, static function () use ($write, &$marked): string {
            $held = $write();
            if (!str_contains($held, AnsiText::BLANK_HOLD)) {
                return $held;
            }
            $text = str_replace(AnsiText::BLANK_HOLD, '', $held);
            $marked[$text] = $held;
            $marked[AnsiText::trim($text)] = trim($held, " \t\n\r" . AnsiText::BLANK_HOLD);

            return $text;
        });

        return strtr($output, $marked);
    }

    /**
     * C2-H-133: an include that was not expanded is written as its source line, and recorded.
     */
    private function includeBlock(IncludeNode $node): string
    {
        if ($node->children !== null) {
            return $this->blocks($node->children);
        }
        $text = new TypedIncludeText();
        $this->inline->losses->record(
            $node,
            'include-unresolved',
            Message::fill('include-unresolved', ['path' => $text->shownPath($node)]),
        );

        return $this->captioned($this->inline->clean($text->text($node)) . "\n\n", $node->caption);
    }

    /**
     * A definition whose expansion the run writes beside its occurrences loses its line.
     */
    private function abbreviationDefinition(AbbreviationDef $node): string
    {
        if (isset($this->expandedBefore[$node->key . "\0" . $node->expansion])) {
            return '';
        }

        return $this->inline->style('*[' . $this->inline->clean($node->key) . ']: ' . $this->inline->clean($node->expansion), AnsiText::DIM)
            . "\n\n";
    }

    public function captionLine(Caption $caption): string
    {
        return $this->inline->oneLine($this->blocks($caption->children));
    }

    public function captionBlock(Caption $caption): string
    {
        $line = $this->captionLine($caption);

        return $this->inline->ansi ? $this->inline->style($line, AnsiText::ITALIC . AnsiText::DIM) . "\n\n" : $line . "\n\n";
    }

    private function captioned(string $host, ?Caption $caption, bool $quote = false): string
    {
        if ($caption === null) {
            return $host;
        }

        return AnsiText::trimEnd($host) . ($quote ? "\n\n" : "\n") . $this->captionBlock($caption);
    }

    /**
     * Text::titleLine().
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param string|null $label
     */
    private function titleLine(?array $title, ?string $label): string
    {
        $out = '';
        if ($title !== null && $title !== []) {
            $text = $this->inline->inlines($this->inline->ansi ? $this->inline->withoutStrong($title) : $title);
            if ($text !== '') {
                $out .= $this->inline->style($text, AnsiText::BOLD) . "\n\n";
            }
        }
        if ($label !== null && $label !== '') {
            $out .= $this->inline->style($this->inline->clean($label), AnsiText::BOLD) . "\n\n";
        }

        return $out;
    }

    private function heading(int $level, string $content): string
    {
        if (!$this->inline->ansi) {
            return $content . "\n\n";
        }
        $color = AnsiText::HEADING_COLORS[min($level, 6) - 1] ?? AnsiText::FG_BRIGHT_WHITE;
        $out = $this->inline->style($content, AnsiText::BOLD . $color);
        if ($level <= 2) {
            $rule = str_repeat($level === 1 ? '═' : '─', AnsiText::displayWidth(AnsiText::stripAnsi($content)));
            $out .= "\n" . $this->inline->style($rule, $color);
        }

        return $out . "\n\n";
    }

    private function codeBlock(CodeBlock $node): string
    {
        $content = $this->inline->clean($node->value);
        $out = '';
        if ($node->title !== null && $node->title !== []) {
            $out .= $this->inline->style($this->inline->inlines($node->title), AnsiText::BOLD) . "\n\n";
        }
        if ($node->groupLabel !== null && $node->groupLabel !== '') {
            $out .= $this->inline->style($this->inline->clean($node->groupLabel), AnsiText::BOLD) . "\n\n";
        }
        if (!$this->inline->ansi) {
            // The first pass takes every second empty line of a run, the second pass the ones between.
            $held = str_replace(["\n\n", "\n\n"], "\n" . AnsiText::BLANK_HOLD . "\n", $content);

            return $out . (strspn($held, " \t\n", 0, 1) === 1 ? AnsiText::BLANK_HOLD : '') . $held . "\n";
        }
        if ($node->syntax !== null && $node->syntax !== '') {
            $out .= $this->inline->style('┌── ' . $this->inline->clean($node->syntax) . ' ', AnsiText::DIM) . "\n";
        }
        $ends = str_ends_with($content, "\n");
        $lines = $content === '' ? [] : explode("\n", $ends ? substr($content, 0, -1) : $content);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            $out .= $this->inline->style('  ' . $line, AnsiText::FG_BRIGHT_WHITE) . ($index < $last || $ends ? "\n" : '');
        }

        return $out . "\n";
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     */
    private function quote(array $children): string
    {
        $body = $this->blocks($children);
        if (!$this->inline->ansi) {
            return '"' . AnsiText::trim($body) . "\"\n\n";
        }

        // The bar marks every line the quote contains, and none of the blank lines between its blocks.
        return AnsiText::prefixLines($body, $this->inline->style('│', AnsiText::FG_CYAN . AnsiText::DIM) . ' ');
    }

    private function list(ListNode $node): string
    {
        $this->listDepth++;
        $out = '';
        $ordered = $node->marker instanceof ListNodeMarkerOrdered;
        $counter = $node->marker instanceof ListNodeMarkerOrdered ? $node->marker->start ?? 1 : 1;
        $tight = $node->spacing === ListSpacing::Tight;
        foreach ($node->children as $item) {
            if (!$item instanceof ListItem) {
                continue;
            }
            $indent = str_repeat('  ', max(0, $this->listDepth - 1 - $this->indentBase));
            $mark = $this->itemMarker($ordered, $counter++, $item->task?->mark->value);
            // A comment writes nothing, so it does not take the marker line from the first visible block.
            $children = array_values(array_filter($item->children, static fn (BlockContent $child): bool => !$child instanceof Comment));
            $first = $children === [] ? '' : $this->blocks([$children[0]]);
            $content = $this->itemRest(array_slice($children, 1), $tight, $first);
            $out .= $indent . $mark . ' ' . AnsiText::trim($content) . "\n";
        }
        $this->listDepth--;

        return $this->inline->ansi && $this->listDepth > 0 ? $out : $out . "\n";
    }

    private function taskBox(string $task): string
    {
        return $task === 'x' || $task === 'X'
            ? $this->inline->style('☑', AnsiText::FG_GREEN) : $this->inline->style('☐', AnsiText::FG_BRIGHT_BLACK);
    }

    private function itemMarker(bool $ordered, int $counter, ?string $task): string
    {
        if ($ordered) {
            if (!$this->inline->ansi) {
                return $counter . '.';
            }
            $number = $this->inline->style($counter . '.', AnsiText::FG_YELLOW);

            return $task === null ? $number : $number . ' ' . $this->taskBox($task);
        }
        if (!$this->inline->ansi) {
            return '-';
        }

        return $task === null ? $this->inline->style('•', AnsiText::FG_CYAN) : $this->taskBox($task);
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
                if (!$this->inline->ansi && $tight && str_ends_with($content, "\n\n")) {
                    $content = substr($content, 0, -1);
                }
                $content .= $this->blocks([$child]);

                continue;
            }
            $base = $this->indentBase;
            $this->indentBase = $this->listDepth;
            $content .= AnsiText::prefixLines($this->blocks([$child]), str_repeat('  ', $this->listDepth - $base));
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
                $out .= $this->inline->style($this->inline->inlines($child->children), AnsiText::BOLD . AnsiText::FG_YELLOW) . "\n";
            } elseif ($child instanceof DefinitionDescription) {
                $out .= '  ' . AnsiText::trim($this->blocks($child->children)) . "\n";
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
        $host = AnsiText::trim($this->block($node->withCaption(null)));

        return ($this->inline->ansi ? $this->inline->style($line, AnsiText::ITALIC . AnsiText::DIM) : $line) . "\n" . $host . "\n\n";
    }

    /**
     * The plain target drops a raw block, which it records; ANSI shows it dimmed.
     */
    private function rawBlock(RawBlock $node): string
    {
        if (!$this->inline->ansi) {
            $this->inline->rawDropped($node, $node->format, true);

            return '';
        }
        $value = str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value;

        $text = '[raw:' . $this->inline->clean($node->format) . '] ' . $this->inline->clean($value);

        return $this->inline->style($text, AnsiText::DIM) . "\n\n";
    }

    private function linkDefinition(LinkReferenceDefinition $node): string
    {
        if ($this->usedDefinitions?->has($node) ?? isset($this->referenced[$node->key])) {
            return '';
        }
        $href = $this->inline->destination(ExportText::stripBidi($this->inline->clean($node->href)), $node);
        $title = $node->tooltip === null ? '' : ' "' . $this->inline->clean($node->tooltip) . '"';

        $text = '[' . $this->inline->clean($node->key) . ']:' . ($href === '' ? '' : ' ' . $href) . $title;

        return $this->inline->style($text, AnsiText::DIM)
            . "\n\n";
    }

    /**
     * The first definition of each key in its file.
     */
    private function footnoteSection(Document $doc): string
    {
        if ($this->profile !== null && !$this->profile->allowsBlockType(NodeType::Footnote->value)) {
            return '';
        }
        $out = '';
        $keys = [];
        $labels = $this->inline->notes;
        foreach ($labels === null ? $doc->children : $labels->definitions as $note) {
            if (!$note instanceof Footnote || ($labels === null && isset($keys[$note->key]))) {
                continue;
            }
            $keys[$note->key] = true;
            $links = $this->inline->linkDepth;
            $this->inline->linkDepth = 0;
            $body = AnsiText::trim($this->blocks($note->children));
            $this->inline->linkDepth = $links;
            $key = $this->inline->clean($labels?->of($note) ?? $note->key);
            $label = $this->inline->ansi ? $this->inline->style('[^' . $key . ']', AnsiText::FG_CYAN . AnsiText::DIM) : '[^' . $key . ']:';
            $out .= $label . ' ' . $body . "\n";
        }

        return $out;
    }
}
