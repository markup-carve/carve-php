<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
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
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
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
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function inlines(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                if ($node->attrs !== null) {
                    throw new UnsupportedNode();
                }
                $value = $node->value;
                $out .= strcspn($value, Escape::TEXT_SPECIAL) === strlen($value) ? $value : Escape::text($value);
            } elseif ($node instanceof SoftBreak) {
                $out .= $this->softBreak;
            } else {
                $out .= $this->other($node);
            }
        }

        return $out;
    }

    private function other(InlineContent $node): string
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline
        ) {
            $this->plain($node->attrs, $node->lang, $node->dir);
            $tag = self::DELIMITERS[$node::class];

            return '<' . $tag . '>' . $this->inlines($node->children) . '</' . $tag . '>';
        }
        if ($node instanceof Code) {
            $this->plain($node->attrs, $node->lang, $node->dir);

            return '<code>' . Escape::text($node->value) . '</code>';
        }
        if ($node instanceof Link) {
            $this->plain($node->attrs, $node->lang, $node->dir);

            return $this->link($node);
        }
        if ($node instanceof HardBreak) {
            return $this->hardBreak;
        }
        if ($node instanceof SmartPunctuation && $this->o->quotes === null) {
            $this->plain($node->attrs, $node->lang, $node->dir);

            return Escape::text($this->o->smartTypography ? $node->glyph : $node->source);
        }

        throw new UnsupportedNode();
    }

    /**
     * Authored attributes, a language or a direction take the engine path, which merges them.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function plain(?Attributes $attrs, ?string $lang, ?string $dir): void
    {
        if ($attrs !== null || $lang !== null || $dir !== null) {
            throw new UnsupportedNode();
        }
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
        $def = $node->key === null ? null : $this->linkDefs[$node->key] ?? null;
        if ($def !== null) {
            // The engine merges the definition's attributes and language into the link.
            $this->plain($def->attrs, $def->lang, null);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children);
        }
        if (!UrlPolicy::passes($href, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }
        $structural = [['href', $href]];
        $tooltip = $def === null ? $node->tooltip : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        $this->linkDepth++;
        try {
            $inner = $this->inlines($node->children);
        } finally {
            $this->linkDepth--;
        }

        return '<a' . $this->aw->build($structural, null, null, element: 'a') . '>' . $inner . '</a>';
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
        $out = '[' . $this->inlines($node->children) . ']';

        return match ($node->refForm) {
            'full' => $out . '[' . Escape::text($node->key) . ']',
            'collapsed' => $out . '[]',
            default => $out,
        };
    }
}
