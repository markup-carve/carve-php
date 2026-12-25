<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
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
     * @var array<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $body = [];

    /**
     * @var array<\MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $noted = [];

    /**
     * The object ids of the footnotes the document uses.
     *
     * @var array<int, true>
     */
    private array $used = [];

    public function __construct(private TypedMarkdownLeaves $leaves, private TypedMarkdownNodes $nodes)
    {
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
        $this->headings($doc->children, false);
        $anchors = $this->anchors();
        foreach ($this->source as $heading) {
            $id = $heading->attrs->id ?? $heading->generatedId;
            if ($id !== null) {
                $this->leaves->slugs[$id] ??= $anchors[spl_object_id($heading)];
            }
        }
    }

    /**
     * @param array<object> $children
     * @param bool $noted Whether a footnote holds the children.
     */
    private function headings(array $children, bool $noted): void
    {
        foreach ($children as $child) {
            if ($child instanceof Heading) {
                $this->source[] = $child;
                if ($noted) {
                    $this->noted[] = $child;
                } else {
                    $this->body[] = $child;
                }
            } elseif ($child instanceof Footnote) {
                if (isset($this->used[spl_object_id($child)])) {
                    $this->headings($child->children, true);
                }
            } elseif (
                $child instanceof BlockQuote || $child instanceof Div || $child instanceof Admonition || $child instanceof Directive
                || $child instanceof ListNode || $child instanceof ListItem || $child instanceof Section
            ) {
                $this->headings($child->children, $noted);
            } elseif ($child instanceof IncludeNode) {
                $this->headings($child->children ?? [], $noted);
            }
        }
    }

    /**
     * The anchor of each heading by its object id.
     *
     * @return array<int, string>
     */
    private function anchors(): array
    {
        $anchors = [];
        $counts = [];
        foreach ([$this->body, $this->noted] as $headings) {
            foreach ($headings as $heading) {
                $base = $this->slug($heading->children);
                $seen = $counts[$base] ?? 0;
                $counts[$base] = $seen + 1;
                $anchors[spl_object_id($heading)] = $seen === 0 ? $base : $base . '-' . $seen;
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
