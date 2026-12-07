<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Export\BlockRun;
use MarkupCarve\Carve\Export\CodeFence;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Export\Markdown;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Options;

/**
 * The Markdown export of a readonly document, the output and the losses of Markdown for the kinds it covers. It
 * returns null for a document with a kind it does not write, and the caller exports it on the engine path.
 *
 * @internal
 */
final class TypedMarkdownExport
{
    private TypedMarkdownRun $run;

    private TypedMarkdownLeaves $leaves;

    private TypedMarkdownInlines $inline;

    private TypedMarkdownTables $tables;

    private TypedMarkdownListTable $listTables;

    private TypedMarkdownExporters $exporters;

    private TypedMarkdownFlattened $flattened;

    private TypedMarkdownCarriers $carriers;

    private ?TypedMarkdownProfile $profile = null;

    /**
     * The document the export reads: the caller's, or its copy with the snippet uses expanded.
     */
    private Document $doc;

    public function __construct(private Options $o)
    {
    }

    /**
     * The export and its losses, or null for the engine path.
     */
    public function export(Document $doc): ?ExportResult
    {
        $output = $this->write($doc);

        return $output === null ? null : $this->run->losses->finish($this->doc, $output, $this->o);
    }

    private function write(Document $doc, bool $expanded = false): ?string
    {
        $this->doc = $doc;
        $this->run = new TypedMarkdownRun();
        $this->leaves = new TypedMarkdownLeaves($this->o, $this->run, $doc);
        $this->exporters = new TypedMarkdownExporters($this->o);
        $this->inline = new TypedMarkdownInlines($this->run, $this->leaves, $this->exporters);
        $this->carriers = new TypedMarkdownCarriers($this->o->roundtrip);
        $this->flattened = new TypedMarkdownFlattened($this, $this->inline, $this->run, $this->carriers);
        $this->listTables = new TypedMarkdownListTable($this->run->losses);
        $this->tables = new TypedMarkdownTables($this, $this->inline, $this->flattened, $this->run, $this->listTables);
        try {
            $scan = new TypedMarkdownScan($this->run, $this->leaves);
            $scan->document($doc, $this->o->headingShift);
            if (!$expanded && $scan->snippetUses) {
                // C2-N-091: the export reads the tree its snippet uses expanded in.
                $refs = new TypedMarkdownCopyRefs($doc, $this->o);
                $snippets = new TypedMarkdownSnippets($doc, $refs);
                $refs->targets = new TypedMarkdownTargets($snippets, $doc);

                return $this->write($snippets->expand($doc), true);
            }
            if ($expanded || $this->run->nodes->extensions) {
                $refs = new TypedMarkdownCopyRefs($doc, $this->o);
                $this->leaves->targets = new TypedMarkdownTargets(new TypedMarkdownSnippets($doc, $refs), $doc);
            }
            $this->profile($doc);
            if ($scan->aboveSix !== null) {
                $this->run->losses->record(
                    $scan->aboveSix,
                    HeadingShift::CODE,
                    Message::fill(HeadingShift::CODE, ['shift' => $this->o->headingShift]),
                );
            }
            $slugs = new TypedMarkdownSlugs($this->leaves, $this->run->nodes);
            $slugs->collect($doc->children);
            if ($scan->headingInNote) {
                $slugs->notes($doc);
            }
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
     * The profile of the export, unless it is `full`, which admits everything.
     */
    private function profile(Document $doc): void
    {
        if ($this->o->profile === RenderProfile::Full->value) {
            return;
        }
        $this->profile = new TypedMarkdownProfile($this->o->profile, $this->o, $doc, $this->leaves, $this->run->nodes);
        $this->inline->profile = $this->profile;
        $this->leaves->links = $this->profile->allowsType(NodeType::Link->value);
    }

    /**
     * Markdown::block() under a profile: the degraded paragraphs of a block it does not admit, nothing for a silent
     * block, or null for a block the export writes.
     */
    private function profiled(BlockContent $node): ?string
    {
        $profile = $this->profile;
        if ($profile === null || !$node instanceof Node) {
            return null;
        }
        if (!$profile->allowsBlock($node)) {
            if (!TypedMarkdownProfile::visible($node)) {
                $this->reportSilent($node, $profile);

                return '';
            }
            $this->degradedLoss($node, $profile);
            $paragraphs = [];
            foreach ($profile->degradedParagraphs($node) as $lines) {
                $paragraphs[] = implode("\\\n", array_map(
                    static fn (string $line): string => Markdown::paragraphText(Markdown::escapeText($line)),
                    $lines,
                ));
            }

            return $paragraphs === [] ? '' : implode("\n\n", $paragraphs) . "\n\n";
        }
        if ($node instanceof Paragraph && !TypedMarkdownProfile::visible($node)) {
            $this->reportSilent($node, $profile);

            return '';
        }

        return null;
    }

    /**
     * Exporter::reportSilentProfile(): a comment the profile does not admit, and a silent block it does not admit.
     */
    private function reportSilent(Node $node, TypedMarkdownProfile $profile): void
    {
        foreach ($node instanceof Paragraph ? $node->children : [] as $child) {
            if ($child instanceof Comment && !$profile->allowsInline($child)) {
                $this->degradedLoss($child, $profile);
            }
        }
        if (TypedMarkdownProfile::reportsSilent($node) && !$profile->allowsBlock($node)) {
            $this->degradedLoss($node, $profile);
        }
    }

    private function degradedLoss(Node $node, TypedMarkdownProfile $profile): void
    {
        $this->run->losses->record($node, 'profile-construct-degraded', 'Degraded a construct the profile "' . $profile->name
            . '" does not allow: ' . $node->type()->value . '.');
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
        $flat = $node instanceof ListNode || $node instanceof Admonition || $node instanceof Directive || $node instanceof Div
            || $node instanceof DefinitionList || $node instanceof IncludeNode
            || ($this->run->nodes->extensions && $node instanceof BlockExtension);
        $degraded = $flat ? $this->profiled($node) : null;
        if ($degraded !== null) {
            $this->writeText($run, $degraded);

            return;
        }
        if ($node instanceof ListNode) {
            $mark = $this->listMark($node);
            $used = $run->previous === $mark ? $this->alternateMark($mark) : $mark;
            $this->attributesLoss($node, $node->attrs);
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
     */
    private function writeFlat(BlockRun $run, BlockContent $node): bool
    {
        if ($node instanceof Admonition || $node instanceof Directive || $node instanceof Div) {
            $this->container($run, $node);

            return true;
        }
        if ($this->run->nodes->extensions && $node instanceof BlockExtension) {
            $this->blockExtension($run, $node);

            return true;
        }
        if ($node instanceof DefinitionList) {
            $this->attributesLoss($node, $node->attrs);
            $this->definitionList($run, $node);

            return true;
        }
        if ($node instanceof IncludeNode) {
            if ($node->children === null) {
                $this->writeText($run, $this->flattened->unexpandedInclude($node));
            } else {
                $this->include($run, $node->children);
            }

            return true;
        }

        return false;
    }

    /**
     * Markdown::writeFlat() for a titled container: its title lines and blocks in the run of its siblings, between the
     * carrier comments of `roundtrip`. A div records a loss; one named `list-table` is written as the table it stands
     * for, on the engine path.
     */
    private function container(BlockRun $run, Admonition|Directive|Div $node): void
    {
        $table = $node instanceof Div ? $this->listTables->divTable($node) : null;
        if ($table !== null) {
            $label = $node->groupLabel === null ? '' : Markdown::strongLine(Markdown::escapeText($node->groupLabel));
            $this->writeText($run, $label . $this->tables->table($table));

            return;
        }
        $markers = $this->carriers->markers($node);
        $admonition = $markers !== null && $node instanceof Admonition;
        if (!$admonition) {
            $this->attributesLoss($node, $node instanceof Div ? null : $node->attrs);
        }
        if ($markers !== null) {
            $run->out .= $markers[0];
            $this->carriers->depth++;
        }
        $this->carriers->admonitionDepth += $admonition ? 1 : 0;
        try {
            if ($node instanceof Div) {
                $this->run->losses->record($node, 'markdown-container-flattened', 'Flattened a container in Markdown');
            }
            $this->writeText($run, $this->titleLines($node->title, $node->groupLabel));
            $this->writeBlocks($run, $node->children);
        } finally {
            $this->carriers->depth -= $markers !== null ? 1 : 0;
            $this->carriers->admonitionDepth -= $admonition ? 1 : 0;
        }
        if ($markers !== null) {
            $run->out .= $markers[1];
            $run->previous = null;
        }
    }

    /**
     * Markdown::flatExtensionFallback(): with no exporter registered, a block extension writes its fallback, or its
     * children, in the run of its siblings. The list-table extension is written as a table, on the engine path.
     */
    private function blockExtension(BlockRun $run, BlockExtension $node): void
    {
        if ($this->exporters->has($node)) {
            $this->writeText($run, $this->exporters->output($node, function () use ($node): string {
                $fallback = new BlockRun();
                $this->extensionFallback($fallback, $node);

                return $fallback->out;
            }));

            return;
        }
        $this->extensionFallback($run, $node);
    }

    private function extensionFallback(BlockRun $run, BlockExtension $node): void
    {
        $table = $this->listTables->extensionTable($node);
        if ($table !== null) {
            $props = $node->props === null ? null : json_decode($node->props->json, true);
            $label = is_array($props) && is_string($props['label'] ?? null)
                ? Markdown::strongLine(Markdown::escapeText($props['label'])) : '';
            $this->writeText($run, $label . $this->tables->table($table));

            return;
        }
        $this->writeBlocks($run, $node->fallback !== [] ? $node->fallback : $node->children);
    }

    /**
     * C2-A-222: a leaf extension with no handler is its label, as an inline extension is its content.
     */
    private function leafExtension(LeafExtension $node): string
    {
        $text = Markdown::paragraphText($this->inline->inlines($node->children));

        return $text === '' ? '' : $text . "\n\n";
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
        $outerAbbreviations = $this->leaves->abbreviationDefs;
        $this->leaves->linkDefs = [];
        $own = [];
        foreach ($children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->leaves->linkDefs[$child->key] ??= $child;
            } elseif ($child instanceof AbbreviationDef) {
                $own[$child->key] ??= $child;
            }
        }
        $this->leaves->abbreviationDefs = $own + $outerAbbreviations;
        $this->leaves->includeDepth++;
        try {
            $this->writeBlocks($run, $children);
        } finally {
            $this->leaves->includeDepth--;
            $this->leaves->linkDefs = $outer;
            $this->leaves->abbreviationDefs = $outerAbbreviations;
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
     * Markdown::attributesLoss(): Markdown drops the attributes of a block.
     */
    private function attributesLoss(Node $node, ?Attributes $attrs): void
    {
        if ($attrs !== null && Markdown::hasAttributes($this->run->nodes->attrs($attrs))) {
            $this->run->losses->record($node, 'markdown-attributes-dropped', 'Dropped block attributes in Markdown');
        }
    }

    public function block(BlockContent $node): string
    {
        if (
            $node instanceof Admonition || $node instanceof Directive || $node instanceof Div || $node instanceof DefinitionList
            || $node instanceof IncludeNode || ($this->run->nodes->extensions && $node instanceof BlockExtension)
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
                => $this->attributed($node, $node->attrs, fn (): string => $this->list($node, $this->listMark($node))),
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
            $node instanceof AbbreviationDef
                => '*[' . Markdown::escapeHtml($node->key) . ']: ' . Markdown::escapeHtml($node->expansion) . "\n\n",
            $node instanceof LeafExtension => $this->leafExtension($node),
            $node instanceof Footnote, $node instanceof Comment, $node instanceof Frontmatter,
            $node instanceof SnippetDefinition => '',
            default => throw new UnsupportedNode(),
        };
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

        $written = Markdown::paragraphText($this->inline->inlines($node->children)) . "\n\n";

        return $this->flattened->captioned($node, $written, $node->caption, "\n");
    }

    private function heading(Heading $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $inline = $this->oneLine($node->children);
        $text = Markdown::trimSpace((string)preg_replace('/[\r\n]+/', ' ', $inline));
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

    private function codeBlock(CodeBlock $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $content = Markdown::clean($node->value);
        $info = $this->fenceInfo($node);
        $delimiter = CodeFence::safe($content, str_contains($info, '`') ? '~' : '`');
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
        $token = preg_split('/[ \t\n]/', Markdown::clean($node->syntax ?? ''))[0] ?? '';
        $title = $this->run->nodes->attrs($node->attrs)?->exact('title');
        if ($title === null && $node->title !== null) {
            $title = (new TypedMarkdownSlugs($this->leaves, $this->run->nodes))->plain($node->title, false);
        }
        $info = $token;
        if ($title !== null) {
            if ($token !== '') {
                $info .= ' "' . Markdown::escapeTitle($title) . '"';
            } else {
                $this->run->losses->record($node, 'fence-title-dropped', 'Dropped a code fence title without a language in Markdown');
            }
        }
        $label = $node->groupLabel ?? '';

        return $label === '' ? $info : $info . ' [' . str_replace(['[', ']'], '', Markdown::clean($label)) . ']';
    }

    private function quote(BlockQuote $node): string
    {
        $this->attributesLoss($node, $node->attrs);
        $this->flattened->quoteDepth++;
        try {
            $quoted = Markdown::quote($this->blocks($node->children));
        } finally {
            $this->flattened->quoteDepth--;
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
            $out = Markdown::strongLine($this->oneLine($this->unwrapStrong($title)));
        }
        if ($label !== null && $label !== '') {
            $out .= Markdown::strongLine(Markdown::escapeText($label));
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
            if ($node instanceof Strong && !Markdown::hasAttributes($this->run->nodes->attrs($node->attrs))) {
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
            $node instanceof Span, $node instanceof Link => $node->withChildren($children),
            default => throw new UnsupportedNode(),
        };
        $this->run->losses->copied($copy, $node);

        return $copy;
    }

    private function listMark(ListNode $node): string
    {
        $marker = $node->marker;
        if ($marker instanceof ListNodeMarkerOrdered) {
            return $marker->delimiter === ')' ? ')' : '.';
        }
        $char = $marker->char ?? null;

        return $char === '*' || $char === '+' ? $char : '-';
    }

    private function alternateMark(string $mark): string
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
            $this->run->losses->record($node, 'list-style-dropped', 'Dropped the ordered list style "' . $marker->style . '" in Markdown');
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
            if ($joins && $this->separatorCanGo($written, $above, $aboveWritten)) {
                $out = substr($out, 0, -1);
            }
            $out .= $written;
            $above = $child;
            $aboveWritten = $written;
        }

        return $out;
    }

    private function separatorCanGo(string $written, ?BlockContent $above, string $aboveWritten): bool
    {
        $closed = $above instanceof CodeBlock || $above instanceof ThematicBreak || $above instanceof Heading;

        return Markdown::separatorCanGo($written, $closed || $above instanceof Paragraph, $closed, $aboveWritten);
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
            $lines[] = Markdown::paragraphText($this->inline->verseLine($children));
        }

        return $lines === [] ? '' : implode("\\\n", $lines) . "\n\n";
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
        if ($this->profile !== null && !$this->profile->allowsBlockType(NodeType::Frontmatter->value)) {
            return '';
        }
        foreach ($doc->children as $child) {
            if ($child instanceof Frontmatter) {
                $value = str_ends_with($child->value, "\n") ? substr($child->value, 0, -1) : $child->value;

                return '---' . ($child->format === 'yaml' ? '' : $child->format) . "\n" . $value . "\n---\n\n";
            }
        }

        return '';
    }
}
