<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Ruby;
use MarkupCarve\Carve\Ast\Generated\RubyPair;
use MarkupCarve\Carve\Ast\Generated\Section;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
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
     * @var array<string, int>
     */
    private array $counts = [];

    public function __construct(private TypedMarkdownLeaves $leaves, private TypedMarkdownNodes $nodes)
    {
    }

    /**
     * The GFM slug of each heading with an id, in document order, with GFM's numbering of repeats. Footnotes are
     * skipped; their headings follow, see notes().
     *
     * @param array<object> $children
     */
    public function collect(array $children): void
    {
        foreach ($children as $child) {
            if ($child instanceof Heading) {
                $id = $child->attrs->id ?? $child->generatedId;
                $base = $this->slug($child->children);
                $seen = $this->counts[$base] ?? 0;
                $this->counts[$base] = $seen + 1;
                if ($id !== null && !isset($this->leaves->slugs[$id])) {
                    $this->leaves->slugs[$id] = $seen === 0 ? $base : $base . '-' . $seen;
                }
            } elseif (
                $child instanceof BlockQuote || $child instanceof Div || $child instanceof Admonition || $child instanceof Directive
                || $child instanceof ListNode || $child instanceof ListItem || $child instanceof Section
            ) {
                $this->collect($child->children);
            } elseif ($child instanceof IncludeNode) {
                $this->collect($child->children ?? []);
            }
        }
    }

    /**
     * Markdown::headingSlugs(): the headings of the notes, in number order, after those of the body.
     */
    public function notes(Document $doc): void
    {
        foreach ((new TypedNotes($doc))->notes as $note) {
            if ($note instanceof Footnote) {
                $this->collect($note->children);
            }
        }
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
     * The text of inline content with no styling. A GFM slug drops a hard break and an emoji shortcode and keeps a
     * no-break space, as 0.1 slugged them.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $gfm
     */
    public function plain(array $nodes, bool $gfm): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= $gfm && ($node instanceof HardBreak || $node instanceof Symbol) ? ''
                : ($gfm && $node instanceof NonBreakingSpace ? "\u{00A0}" : $this->plainNode($node, $gfm));
        }

        return $out;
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
