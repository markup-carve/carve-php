<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Export\BlockRun;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Import\Hub\ByteOrderMark;
use MarkupCarve\Carve\Import\Hub\MarkdownFrontmatter;
use MarkupCarve\Carve\Json\ParseOrigin;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * The Markdown export of a readonly document, the output and the losses of Markdown for the kinds it covers. It
 * returns null for a document with a kind it does not write, and the caller exports it on the engine path.
 *
 * @internal
 */
final class TypedMarkdownExport
{
    use TypedMarkdownBlocks;

    private TypedMarkdownRun $run;

    private TypedMarkdownLeaves $leaves;

    private TypedMarkdownInlines $inline;

    private TypedMarkdownTables $tables;

    private TypedMarkdownListTable $listTables;

    private TypedExporters $exporters;

    private TypedMarkdownFlattened $flattened;

    private TypedMarkdownCarriers $carriers;

    private ?TypedExportProfile $profile = null;

    /**
     * The document the export reads: the caller's, or its copy with the snippet uses expanded.
     */
    private Document $doc;

    private TypedMarkdownListMarks $marks;

    /**
     * The extensions whose fallback the first run did not write, by object id; set for a second run.
     *
     * @var array<int, true>|null
     */
    private ?array $replaced = null;

    public function __construct(private Options $o)
    {
        $this->marks = new TypedMarkdownListMarks();
    }

    /**
     * The export and its losses. Without the parse `$doc` came from, or with a view its parse left
     * unresolved, the export resolves the tree again.
     */
    public function export(Document $doc, ?ParseOrigin $origin): ExportResult
    {
        $view = null;
        $parsed = $origin === null ? null : (new TypedParsedView())->of($doc);
        if ($parsed === null) {
            $ids = $origin->headingIds ?? TypedSources::resolvedHeadingIds($doc);
            $view = new TypedResolvedView($doc, $this->o, $ids, target: ExportTarget::Markdown);
        }
        $output = $view === null
            ? $this->write($parsed, $origin) : $this->write($view->document, null, $view->standIns, $view->copyFiles);

        return $this->run->losses->finish($this->doc, $output, $this->o, $doc);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Json\ParseOrigin|null $origin
     * @param \MarkupCarve\Carve\Export\Typed\TypedStandIns|null $standIns Set where `$doc` has its uses expanded.
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles The file of each reference in a snippet copy.
     */
    private function write(
        Document $doc,
        ?ParseOrigin $origin,
        ?TypedStandIns $standIns = null,
        ?TypedCopyFiles $copyFiles = null,
    ): string {
        $expanded = $standIns !== null;
        $this->start($doc, $standIns);
        $scan = new TypedMarkdownScan($this->run, $this->leaves);
        $scan->stopAtSnippetUse = !$expanded;
        $scan->document($doc, $this->o->headingShift);
        if (!$expanded && $scan->snippetUses) {
            // C2-N-091: the export reads the tree its snippet uses expanded in.
            $refs = new TypedMarkdownCopyRefs($doc, $this->o);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $view = $snippets->expand($doc);
            if ($snippets->headingCopies) {
                // The headings take new ids, and every reference to them resolves again (ExportHeadingIds).
                $resolved = new TypedResolvedView($doc, $this->o, $origin?->headingIds, target: ExportTarget::Markdown);

                return $this->write($resolved->document, null, $resolved->standIns, $resolved->copyFiles);
            }

            return $this->write($view, $origin, $snippets->standIns(), $snippets->copyFiles());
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
        if ($scan->numbered && $scan->slotted !== []) {
            $this->run->rowCaptionNumbers = $this->listTables->rowCaptionNumbers($doc, $scan->slotted);
        }
        if ($scan->includes) {
            $this->run->notes = new TypedNoteLabels($doc, $this->run->nodes, $this->listTables, $copyFiles);
            $this->leaves->usedDefinitions = new TypedUsedDefinitions($doc, $this->run->notes, $copyFiles);
            foreach ($this->run->notes->definitions as $note) {
                $this->run->reservedNoteKeys[$note->key] = true;
            }
        }
        $this->run->gfmNoteLabels = $this->gfmNoteLabels($doc, $scan, $copyFiles);
        $slugs = new TypedMarkdownSlugs($this->leaves, $this->run->nodes, $this->listTables, $this->exporters, $this->profile);
        $slugs->collect($doc, $scan, $this->run->notes, $copyFiles, $this->replaced ?? []);
        $written = $this->blocks($doc->children) . $this->footnoteSection($doc, $scan);
        if ($this->replaced === null && $slugs->isStale($doc, $copyFiles)) {
            // Only the run of an exporter tells whether it writes its fallback, and the anchors depend on that.
            $this->replaced = $this->exporters->replaced;

            return $this->write($doc, $origin, $standIns, $copyFiles);
        }
        $this->unwrittenNoteMetadata($doc);
        $this->run->losses->settleAbbreviations($this->run->expansions);
        $body = AnsiText::trimEnd((string)preg_replace('/^\n+/', '', $written));
        $head = $this->frontmatter($doc);
        if ($body === '') {
            return $head === '' ? '' : rtrim($head) . "\n";
        }

        $text = ExportText::stripBidi($head . $body . "\n");

        return $head === '' ? $this->guardStart($text) : $text;
    }

    /**
     * C2-T-084, C2-T-086: a file without frontmatter keeps its first block where an import would read its start as
     * frontmatter: a thematic break is written as `***`, any other line behind a backslash.
     */
    private function guardStart(string $text): string
    {
        $mark = new ByteOrderMark($text);
        if ((new MarkdownFrontmatter($mark->text))->format === null) {
            return $text;
        }
        if (str_starts_with($text, "---\n")) {
            return '***' . substr($text, 3);
        }

        // A reader takes the mark off, so the backslash stands behind it.
        return substr($text, 0, strlen($text) - strlen($mark->text)) . '\\' . $mark->text;
    }

    /**
     * C2-N-098: the labels GFM does not read as those of their own note, with the ones the export writes for them.
     *
     * @return array<string>
     */
    private function gfmNoteLabels(Document $doc, TypedMarkdownScan $scan, ?TypedCopyFiles $copyFiles): array
    {
        $notes = $this->run->notes;
        $labelOf = static fn (Footnote $note): string => $notes?->of($note) ?? $note->key;
        $labels = new TypedGfmNoteLabels(array_map($labelOf, array_values($notes->definitions ?? $scan->definitions)));
        if ($labels->replaced === []) {
            return [];
        }
        // The order of first reference takes a walk of its own, and only a replaced label depends on it.
        $ordered = ($notes ?? new TypedNoteLabels($doc, $this->run->nodes, $this->listTables, $copyFiles))->ordered;

        return (new TypedGfmNoteLabels(array_map($labelOf, $ordered)))->replaced;
    }

    private function start(Document $doc, ?TypedStandIns $standIns): void
    {
        $this->doc = $doc;
        $this->run = new TypedMarkdownRun();
        if ($standIns !== null) {
            $this->run->losses->standIns($standIns);
        }
        $this->leaves = new TypedMarkdownLeaves($this->o, $this->run, $doc);
        $this->exporters = new TypedExporters($this->o, ExportTarget::Markdown);
        $this->inline = new TypedMarkdownInlines($this->run, $this->leaves, $this->exporters);
        $this->carriers = new TypedMarkdownCarriers($this->o->roundtrip);
        $this->flattened = new TypedMarkdownFlattened($this, $this->inline, $this->run, $this->carriers);
        $this->listTables = new TypedMarkdownListTable($this->run->losses, $this->run->nodes);
        $this->tables = new TypedMarkdownTables($this, $this->inline, $this->flattened, $this->run, $this->listTables);
    }

    /**
     * The profile of the export, unless it is `full`, which admits everything.
     */
    private function profile(Document $doc): void
    {
        if ($this->o->profile === RenderProfile::Full) {
            return;
        }
        $this->profile = new TypedExportProfile($this->o->profile, $this->o, $doc, $this->leaves, $this->run->nodes, $this->run->losses);
        $this->run->profile = $this->profile;
        // The scan reads what the document holds, not the text of a degraded node.
        $this->run->autolinkCandidates = true;
        $this->leaves->links = $this->profile->allowsType(NodeType::Link->value);
    }

    /**
     * The profile's output for a block it does not admit or that is silent, or null for a block the export writes.
     */
    private function profiled(BlockContent $node): ?string
    {
        $degraded = $this->profile !== null && $node instanceof Node ? $this->profile->block($node) : null;
        if ($degraded === null) {
            return null;
        }
        $autolinks = new TypedMarkdownAutolinks($this->run);
        $paragraphs = [];
        foreach ($degraded as $lines) {
            $paragraphs[] = implode("\\\n", array_map(
                static fn (string $line): string => MarkdownSyntax::paragraphText(
                    MarkdownSyntax::escapeText($line, autolinks: $autolinks->ofText($line)),
                ),
                $lines,
            ));
        }

        return $paragraphs === [] ? '' : implode("\n\n", $paragraphs) . "\n\n";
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
            || $node instanceof DefinitionList || $node instanceof IncludeNode || $node instanceof Section
            || ($this->run->nodes->extensions && $node instanceof BlockExtension);
        $degraded = $flat ? $this->profiled($node) : null;
        if ($degraded !== null) {
            $this->writeText($run, $degraded);

            return;
        }
        if ($node instanceof ListNode) {
            $mark = $this->marks->of($node);
            $used = $run->previous === $mark ? $this->marks->alternate($mark) : $mark;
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
        if ($node instanceof Section) {
            $this->attributesLoss($node, $node->attrs);
            $this->writeBlocks($run, $node->children);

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
            $label = $node->groupLabel === null ? '' : MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($node->groupLabel));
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
            $label = (new TypedListTableTitle())->label($node);
            $line = $label === null ? '' : MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($label));
            $this->writeText($run, $line . $this->tables->table($table));

            return;
        }
        $this->writeBlocks($run, $node->fallback !== [] ? $node->fallback : $node->children);
    }

    /**
     * C2-A-222: a leaf extension with no handler is its label, as an inline extension is its content.
     */
    private function leafExtension(LeafExtension $node): string
    {
        $text = MarkdownSyntax::paragraphText($this->inline->inlines($node->children));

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
        $links = [];
        $abbreviations = [];
        foreach ($children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $links[$child->key] ??= $child;
            } elseif ($child instanceof AbbreviationDef) {
                $abbreviations[$child->key] ??= $child;
            }
        }
        // Resolver::definition(): the include's own definitions, then those of the files around it.
        $this->leaves->linkDefs = $links + $outer;
        $this->leaves->abbreviationDefs = $abbreviations + $outerAbbreviations;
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
                $this->writeText($run, MarkdownSyntax::strongLine($this->inline->inlines($child->children)));
            } elseif ($child instanceof DefinitionDescription) {
                $this->writeBlocks($run, $child->children);
            }
        }
    }
}
