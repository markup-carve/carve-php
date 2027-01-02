<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Resolve\GfmAnchors;

/**
 * The GFM slugs of a readonly document's headings (Markdown::headingSlugs()) and the plain text they are made of
 * (Exporter::plainInlineText()).
 *
 * @internal
 */
final class TypedMarkdownSlugs
{
    /**
     * Every heading in source order.
     *
     * @var array<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $source = [];

    /**
     * The headings the export writes as headings, by the object id of their note, and under 0 those of the body.
     *
     * @var array<int, array<\MarkupCarve\Carve\Ast\Node\Heading>>
     */
    private array $written = [];

    /**
     * The object ids of the footnotes the document uses, by their first reference.
     *
     * @var array<int, true>
     */
    private array $used = [];

    /**
     * The object ids of the footnotes that a reference reaches, also one in a part that Markdown does not write. Their
     * headings keep their ids.
     *
     * @var array<int, true>
     */
    private array $owning = [];

    /**
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownLeaves $leaves
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownNodes $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownListTable $listTables
     * @param \MarkupCarve\Carve\Export\Typed\TypedExporters $exporters
     * @param \MarkupCarve\Carve\Export\Typed\TypedExportProfile|null $profile
     */
    public function __construct(
        private TypedMarkdownLeaves $leaves,
        private TypedMarkdownNodes $nodes,
        private TypedMarkdownListTable $listTables,
        private TypedExporters $exporters,
        private ?TypedExportProfile $profile,
    ) {
    }

    /**
     * The GFM slug of each heading with an id, with GFM's numbering of repeats in the order of a GFM page: the notes
     * stand behind the body, by their first reference (C2-H-087). An id used twice belongs to the first heading of the
     * source (C2-H-024).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownScan $scan
     * @param \MarkupCarve\Carve\Export\Typed\TypedNoteLabels|null $labels
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles
     * @param array<int, true> $replaced The object ids of the extensions whose fallback an exporter does not write.
     */
    public function collect(
        Document $doc,
        TypedMarkdownScan $scan,
        ?TypedNoteLabels $labels,
        ?TypedCopyFiles $copyFiles,
        array $replaced,
    ): void {
        $this->used = $labels->referenced ?? [];
        if ($scan->headingInNote) {
            // GFM numbers by the order on the page, which is not the order of the labels (C2-H-087).
            $this->used = $this->pageOrder($doc, $copyFiles, $replaced);
            $this->owning = ($labels ?? new TypedNoteLabels($doc, $this->nodes, $this->listTables, $copyFiles))->referenced;
        }
        $this->headings($doc->children, 0);
        $anchors = $this->anchors();
        $claimed = [];
        foreach ($this->source as $heading) {
            $id = $heading->attrs->id ?? $heading->generatedId;
            if ($id === null || isset($claimed[$id])) {
                continue;
            }
            $claimed[$id] = true;
            $anchor = $anchors[spl_object_id($heading)] ?? null;
            if ($anchor !== null) {
                $this->leaves->slugs[$id] = $anchor;
            }
        }
    }

    /**
     * Whether the notes stand in another order on the page, now that the exporters have run.
     */
    public function isStale(Document $doc, ?TypedCopyFiles $copyFiles): bool
    {
        return $this->owning !== [] && $this->exporters->replaced !== []
            && $this->used !== $this->pageOrder($doc, $copyFiles, $this->exporters->replaced);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles
     * @param array<int, true> $replaced
     *
     * @return array<int, true>
     */
    private function pageOrder(Document $doc, ?TypedCopyFiles $copyFiles, array $replaced): array
    {
        return (new TypedNoteLabels($doc, $this->nodes, $this->listTables, $copyFiles, pageOrder: $replaced))->referenced;
    }

    /**
     * @param array<object> $children
     * @param int|null $place The key in `$written`; null in a cell and a caption, whose headings get no anchor: each is one line.
     * @param bool $resolves Whether a reference resolves to the headings.
     */
    private function headings(array $children, ?int $place, bool $resolves = true): void
    {
        foreach ($children as $child) {
            if ($child instanceof Heading) {
                $this->heading($child, $place, $resolves);
            } elseif ($child instanceof Footnote) {
                $id = spl_object_id($child);
                if (isset($this->used[$id]) || isset($this->owning[$id])) {
                    $this->headings($child->children, isset($this->used[$id]) ? $id : null);
                }
            } elseif ($child instanceof Paragraph) {
                $this->captionHeadings($child->caption, $resolves);
            } else {
                $this->contents($child, $place, $resolves);
                // An expanded include writes the caption of its content.
                $expanded = $child instanceof IncludeNode && $child->children !== null;
                $this->captionHeadings($expanded ? null : $this->nodes->captionOf($child), $resolves);
            }
        }
    }

    private function heading(Heading $heading, ?int $place, bool $resolves): void
    {
        // A heading that the profile takes out is written as text.
        if ($this->profile?->allowsBlock($heading) === false) {
            return;
        }
        if ($resolves) {
            $this->source[] = $heading;
        }
        if ($place !== null) {
            $this->written[$place][] = $heading;
        }
    }

    private function captionHeadings(?Caption $caption, bool $resolves): void
    {
        if ($caption !== null) {
            $this->headings($caption->children, null, $resolves);
        }
    }

    private function contents(object $node, ?int $place, bool $resolves): void
    {
        if ($node instanceof Table) {
            $this->table($node, $resolves);
        } elseif ($node instanceof Div) {
            $this->headings($node->children, $this->listTables->rows($node) !== null ? null : $place, $resolves);
        } elseif (
            $node instanceof BlockQuote || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof ListNode || $node instanceof ListItem || $node instanceof Section || $node instanceof FigureGroup
            || $node instanceof DefinitionList || $node instanceof DefinitionDescription
        ) {
            $this->headings($node->children, $place, $resolves);
        } elseif ($node instanceof IncludeNode) {
            $this->headings($node->children ?? [], $place, $resolves);
        } elseif ($node instanceof BlockExtension) {
            $this->extension($node, $place, $resolves);
        }
    }

    private function table(Table $table, bool $resolves): void
    {
        foreach ($table->children as $group) {
            $isGroup = $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot;
            foreach ($isGroup ? $group->children : [] as $row) {
                foreach ($row instanceof TableRow ? $row->children : [] as $cell) {
                    if ($cell instanceof TableCell && !($cell->children[0] ?? null) instanceof CellParagraph) {
                        $this->headings($cell->children, null, $resolves);
                    }
                }
            }
        }
    }

    /**
     * The part of a block extension that the export writes. What a registered exporter writes is unknown, so the headings
     * keep their ids and get no anchor.
     */
    private function extension(BlockExtension $node, ?int $place, bool $resolves): void
    {
        if ($this->profile?->allowsBlock($node) === false) {
            return;
        }
        $rows = $this->listTables->rows($node);
        if ($rows !== null) {
            // A reference resolves in the fallback, not in the slots.
            $this->headings([$rows], null, $resolves && $node->fallback !== []);

            return;
        }
        // A reference resolves in the fallback, also where the export writes the children (C2-X-032).
        $written = $node->fallback !== [] ? $node->fallback : $node->children;
        $this->headings($written, $this->exporters->has($node) ? null : $place, $resolves && $node->fallback !== []);
    }

    /**
     * The anchor of each heading by its object id.
     *
     * @return array<int, string>
     */
    private function anchors(): array
    {
        $anchors = [];
        $given = new GfmAnchors();
        foreach ([0, ...array_keys($this->used)] as $place) {
            foreach ($this->written[$place] ?? [] as $heading) {
                $anchor = $given->next($this->slug($heading->children));
                $anchors[spl_object_id($heading)] ??= $anchor;
            }
        }

        return $anchors;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private function slug(array $children): string
    {
        return (new GfmAnchors())->of((string)preg_replace('/^[ \t\n]+|[ \t\n]+$/u', '', $this->plain($children, true)));
    }

    /**
     * The text of inline content with no styling. A GFM slug drops a hard break, an emoji shortcode and a footnote
     * and keeps a no-break space, as 0.1 slugged them.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $gfm
     */
    public function plain(array $nodes, bool $gfm): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= ($gfm ? $this->headingNode($node) : null) ?? $this->plainNode($node, $gfm);
        }

        return $out;
    }

    /**
     * The slug text of a node that differs from its plain text, or null.
     */
    private function headingNode(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof HardBreak, $node instanceof Symbol, $node instanceof FootnoteRef, $node instanceof InlineFootnote => '',
            $node instanceof NonBreakingSpace => "\u{00A0}",
            default => null,
        };
    }

    private function plainNode(InlineContent $node, bool $gfm): string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math,
            $node instanceof CriticComment => $node->value,
            $node instanceof SoftBreak, $node instanceof HardBreak, $node instanceof NonBreakingSpace => ' ',
            $node instanceof Image => $node->alt ?? '',
            $node instanceof Abbreviation => $node->key,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof CitationGroup => $node->raw,
            default => $this->derived($node, $gfm),
        };
    }

    private function derived(InlineContent $node, bool $gfm): string
    {
        return match (true) {
            $node instanceof SmartPunctuation => $this->leaves->smartText($node),
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof Symbol => ':' . $node->name . ':',
            $node instanceof Mention => $node->label ?? '@' . $node->target,
            $node instanceof Xref => ($node->href === null ? null : $this->leaves->xrefText($node->key)) ?? '</#' . $node->key . '>',
            $node instanceof CaptionNumber => $node->n === null ? '#' : (string)$node->n,
            $node instanceof Ruby => implode('', array_map(fn (RubyPair $pair): string => $this->plain($pair->base, false), $node->pairs)),
            default => $this->plain($this->nodes->children($node) ?? [], $gfm),
        };
    }
}
