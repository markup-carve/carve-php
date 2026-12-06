<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\InlineRenderer;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Options;

/**
 * Inline readonly nodes to HTML, the output of InlineRenderer for the node kinds it covers (C2-H-072 to C2-H-101).
 *
 * @internal
 */
final class TypedInlineRenderer
{
    /**
     * The element of each delimiter span (Tables::DELIMITER_HTML by node class).
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\InlineContent>, string>
     */
    private const DELIMITERS = [
        Delete::class => 'del',
        Emphasis::class => 'em',
        Highlight::class => 'mark',
        Insert::class => 'ins',
        Strike::class => 's',
        Strong::class => 'strong',
        Subscript::class => 'sub',
        Superscript::class => 'sup',
        Underline::class => 'u',
    ];

    private int $linkDepth = 0;

    /**
     * The first link definition of each key among the document's blocks (C2-B-085).
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    public array $linkDefs = [];

    private string $softBreak;

    private string $hardBreak;

    public function __construct(private Options $o, private AttrWriter $aw)
    {
        $this->hardBreak = $o->xhtml ? "<br />\n" : "<br>\n";
        $this->softBreak = match ($o->softBreak) {
            'br' => $this->hardBreak,
            'space' => ' ',
            default => "\n",
        };
    }

    /**
     * The HTML of an inline list. A comment writes nothing; the first one in a list of several starts the list again
     * without the line breaks C2-H-069 drops.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested The list is the content of an inline element, not of a block.
     * @param bool $dropped The C2-H-069 breaks are already left out.
     */
    public function inlines(array $nodes, bool $nested = false, bool $dropped = false): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                $value = $node->value;
                $out .= strcspn($value, Escape::TEXT_SPECIAL) === strlen($value) ? $value : Escape::text($value);
            } elseif ($node instanceof SoftBreak) {
                $out .= $this->softBreak;
            } elseif ($node instanceof Comment) {
                if (!$dropped && count($nodes) > 1) {
                    return $this->inlines($this->dropCommentLineBreaks($nodes, $nested), $nested, true);
                }
            } else {
                $out .= $this->other($node);
            }
        }

        return $out;
    }

    /**
     * C2-H-069: one line break beside each line that holds only comments is not written, judged in this list alone.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function dropCommentLineBreaks(array $nodes, bool $nested): array
    {
        $drop = [];
        $count = count($nodes);
        $lineStart = 0;
        for ($i = 0; $i <= $count; $i++) {
            if ($i < $count && !$nodes[$i] instanceof SoftBreak && !$nodes[$i] instanceof HardBreak) {
                continue;
            }
            if ($this->commentOnly($nodes, $lineStart, $i)) {
                if ($i < $count && ($lineStart > 0 || !$nested)) {
                    $drop[$i] = true;
                } elseif ($i === $count && $lineStart > 0 && !$nested) {
                    $drop[$lineStart - 1] = true;
                }
            }
            $lineStart = $i + 1;
        }

        return $drop === [] ? $nodes : array_values(array_diff_key($nodes, $drop));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $from
     * @param int $to
     *
     * @return bool
     */
    private function commentOnly(array $nodes, int $from, int $to): bool
    {
        $comment = false;
        for ($i = $from; $i < $to; $i++) {
            $node = $nodes[$i];
            if ($node instanceof Comment) {
                $comment = true;
            } elseif (!$node instanceof Text || trim($node->value, " \t") !== '') {
                return false;
            }
        }

        return $comment;
    }

    private function other(InlineContent $node): string
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline
        ) {
            $tag = self::DELIMITERS[$node::class];
            $attrs = $node->attrs === null && $node->lang === null && $node->dir === null ? '' : $this->aw->build(
                [],
                null,
                AttrWriter::revision($node->type()->value, $this->attrsOf($node->attrs)),
                $node->lang,
                dir: $node->dir,
            );

            return '<' . $tag . $attrs . '>' . $this->inlines($node->children, true) . '</' . $tag . '>';
        }
        if ($node instanceof Code) {
            $attrs = $node->attrs === null && $node->lang === null && $node->dir === null
                ? '' : $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir);

            return '<code' . $attrs . '>' . Escape::text($node->value) . '</code>';
        }
        if ($node instanceof Link) {
            return $this->link($node);
        }
        if ($node instanceof HardBreak) {
            return $this->hardBreak;
        }
        if ($node instanceof SmartPunctuation && $this->o->quotes === null) {
            return Escape::text($this->o->smartTypography ? $node->glyph : $node->source);
        }

        throw new UnsupportedNode();
    }

    /**
     * The engine form of authored attributes, the value AttrWriter merges; null stays null.
     */
    public function attrsOf(?Attributes $attributes): ?Attrs
    {
        if ($attributes === null) {
            return null;
        }
        $attrs = new Attrs();
        $attrs->id = $attributes->id;
        $attrs->classes = $attributes->classes ?? [];
        foreach ($attributes->keyValues ?? [] as [$key, $value]) {
            $attrs->pairs[] = [$key, $value];
        }

        return $attrs;
    }

    /**
     * C2-H-010: an inline link with its destination and title; a link inside a link writes its text.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function link(Link $node): string
    {
        $href = $node->href;
        if ($href === null) {
            return $this->unresolved($node);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children, true);
        }
        if (!UrlPolicy::passes($href, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }
        $attributes = $this->linkAttributes($node, $href, $node->key === null ? null : $this->linkDefs[$node->key] ?? null);
        $this->linkDepth++;
        try {
            $inner = $this->inlines($node->children, true);
        } finally {
            $this->linkDepth--;
        }

        return '<a' . $attributes . '>' . $inner . '</a>';
    }

    /**
     * C2-H-010: `href`, `title` and `rel`, then the reference's attributes over its definition's.
     */
    private function linkAttributes(Link $node, string $href, ?LinkReferenceDefinition $def): string
    {
        $attrs = $node->attrs === null ? null : $this->attrsOf($node->attrs);
        $merged = $def?->attrs === null ? $attrs : $this->mergeDefinition($attrs, $def);
        $structural = [['href', $href]];
        $tooltip = $def === null ? $node->tooltip : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        $rel = $merged === null ? null : $this->rel($merged);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        $lang = $node->lang ?? ($def?->lang === null ? null : $this->definitionLanguage($def, $attrs));

        return $this->aw->build($structural, null, $merged, $lang, dir: $node->dir, element: 'a');
    }

    /**
     * The definition's attributes with the reference's keys in their place (oracle order).
     */
    private function mergeDefinition(?Attrs $attrs, ?LinkReferenceDefinition $def): ?Attrs
    {
        $merged = $this->attrsOf($def?->attrs);
        if ($merged === null) {
            return $attrs;
        }
        if ($attrs !== null) {
            foreach ($attrs->pairs as [$key]) {
                $merged->remove($key);
            }
            $merged->merge($attrs);
        }

        return $merged;
    }

    /**
     * A reference without its own language takes the definition's, unless it names a `lang` key.
     */
    private function definitionLanguage(?LinkReferenceDefinition $def, ?Attrs $attrs): ?string
    {
        foreach ($attrs->pairs ?? [] as [$key]) {
            if (strcasecmp($key, 'lang') === 0) {
                return null;
            }
        }

        return $def?->lang;
    }

    /**
     * C2-H-167: an authored `rel` becomes structural, its value filtered as an authored URL list.
     */
    private function rel(?Attrs &$attrs): ?string
    {
        $authored = $attrs?->get('rel');
        if ($authored === null) {
            return null;
        }
        $attrs = clone $attrs;
        $attrs->remove('rel');
        $words = preg_split('/[ \t\n\f\r]+/', $this->aw->filterValue('rel', $authored), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $words === [] ? null : implode(' ', $words);
    }

    /**
     * C2-H-085: an unresolved reference is its brackets and label as text.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function unresolved(Link $node): string
    {
        if ($node->key === null) {
            throw new UnsupportedNode();
        }
        $out = '[' . $this->inlines($node->children, true) . ']';
        $out .= match ($node->refForm) {
            'full' => '[' . Escape::text($node->key) . ']',
            'collapsed' => '[]',
            default => '',
        };

        return $out . Escape::text(InlineRenderer::attributeText($this->attrsOf($node->attrs), $node->lang));
    }
}
