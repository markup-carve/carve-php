<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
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
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Html\Typed\TypedNotes;
use Normalizer;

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
     * The headings the export writes as headings, those of the notes behind those of the body.
     *
     * @var array<string, array<\MarkupCarve\Carve\Ast\Node\Heading>>
     */
    private array $written = ['body' => [], 'notes' => []];

    /**
     * The object ids of the footnotes the document uses.
     *
     * @var array<int, true>
     */
    private array $used = [];

    public function __construct(
        private TypedMarkdownLeaves $leaves,
        private TypedMarkdownNodes $nodes,
        private TypedMarkdownListTable $listTables,
        private TypedExporters $exporters,
    ) {
    }

    /**
     * The GFM slug of each heading with an id, with GFM's numbering of repeats in written order: the notes stand behind
     * the body. An id used twice belongs to the first heading of the source (C2-H-024).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param bool $inNotes Whether a footnote holds a heading.
     */
    public function collect(Document $doc, bool $inNotes): void
    {
        foreach ($inNotes ? (new TypedNotes($doc))->notes : [] as $note) {
            $this->used[spl_object_id($note)] = true;
        }
        $this->headings($doc->children, 'body');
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
     * @param array<object> $children
     * @param string|null $place Null in a cell and a caption, whose headings get no anchor: each is one line.
     */
    private function headings(array $children, ?string $place): void
    {
        foreach ($children as $child) {
            if ($child instanceof Heading) {
                $this->source[] = $child;
                if ($place !== null) {
                    $this->written[$place][] = $child;
                }
            } elseif ($child instanceof Footnote) {
                if (isset($this->used[spl_object_id($child)])) {
                    $this->headings($child->children, 'notes');
                }
            } else {
                $this->contents($child, $place);
                $this->headings(TypedExportProfile::captionOf($child)->children ?? [], null);
            }
        }
    }

    private function contents(object $node, ?string $place): void
    {
        if ($node instanceof Table || ($node instanceof Div && $this->listTables->rows($node) !== null)) {
            $this->headings($node->children, null);
        } elseif (
            $node instanceof BlockQuote || $node instanceof Div || $node instanceof Admonition || $node instanceof Directive
            || $node instanceof ListNode || $node instanceof ListItem || $node instanceof Section || $node instanceof FigureGroup
            || $node instanceof DefinitionList || $node instanceof DefinitionDescription
            || $node instanceof TableBody || $node instanceof TableRow || $node instanceof TableCell
        ) {
            $this->headings($node->children, $place);
        } elseif ($node instanceof IncludeNode) {
            $this->headings($node->children ?? [], $place);
        } elseif ($node instanceof BlockExtension) {
            $this->extension($node, $place);
        }
    }

    /**
     * The part of a block extension that the export writes. What a registered exporter writes is unknown, so the headings
     * keep their ids and get no anchor.
     */
    private function extension(BlockExtension $node, ?string $place): void
    {
        $rows = $this->listTables->rows($node);
        if ($rows !== null) {
            $this->headings([$rows], null);

            return;
        }
        $this->headings($node->fallback !== [] ? $node->fallback : $node->children, $this->exporters->has($node) ? null : $place);
    }

    /**
     * The anchor of each heading by its object id. A repeat counts up until the anchor is free, as in 0.1.
     *
     * @return array<int, string>
     */
    private function anchors(): array
    {
        $anchors = [];
        $taken = [];
        $counts = [];
        foreach ($this->written as $headings) {
            foreach ($headings as $heading) {
                $base = $this->slug($heading->children);
                $anchor = $base;
                while (isset($taken[$anchor])) {
                    $counts[$base] = ($counts[$base] ?? 0) + 1;
                    $anchor = $base . '-' . $counts[$base];
                }
                $taken[$anchor] = true;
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
        $text = $this->plain($children, true);
        $normal = Normalizer::normalize($text, Normalizer::FORM_C);
        $text = (string)preg_replace('/^[ \t\n]+|[ \t\n]+$/u', '', is_string($normal) && $normal !== '' ? $normal : $text);

        return str_replace(' ', '-', (string)preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} -]/u', '', mb_strtolower($text, 'UTF-8')));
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
