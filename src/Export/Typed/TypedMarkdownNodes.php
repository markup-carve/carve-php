<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Export\Markdown;

/**
 * What the Markdown export reads of a readonly inline whatever its context: its literal text, its children and the
 * delimiter run it is written with.
 *
 * @internal
 */
final class TypedMarkdownNodes
{
    /**
     * Markdown::inlineLiteral(): the literal text a node writes with nothing of its own around it, before escaping.
     */
    public static function literal(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Text, $node instanceof LiteralInline => Markdown::clean($node->value),
            $node instanceof Mention => Markdown::clean($node->label ?? '@' . $node->target),
            $node instanceof Tag => Markdown::clean('#' . $node->name),
            $node instanceof CitationGroup => Markdown::clean($node->raw),
            $node instanceof Symbol => ':' . Markdown::clean($node->name) . ':',
            default => null,
        };
    }

    /**
     * The text MarkdownAutolinks tests for a candidate: text and literals as written, the others as literal().
     */
    public static function candidateText(InlineContent $node): ?string
    {
        return $node instanceof Text || $node instanceof LiteralInline ? $node->value : self::literal($node);
    }

    /**
     * The inline children of a node that has them, or null for a leaf.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public static function children(InlineContent $node): ?array
    {
        return match (true) {
            $node instanceof Emphasis, $node instanceof Strong, $node instanceof Strike, $node instanceof Delete,
            $node instanceof Underline, $node instanceof Subscript, $node instanceof Superscript, $node instanceof Highlight,
            $node instanceof Insert, $node instanceof SmallCaps => $node->children,
            $node instanceof Span, $node instanceof Link, $node instanceof InlineFootnote => $node->children,
            default => null,
        };
    }

    /**
     * Markdown::MARK_DELIMITERS: the delimiter run of a mark the export can write with one.
     */
    public static function delimiter(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Emphasis => '*',
            $node instanceof Strong => '**',
            $node instanceof Strike, $node instanceof Delete => '~~',
            default => null,
        };
    }

    /**
     * Markdown::flankingFallback(): a mark whose run would not flank, as its HTML element.
     */
    public static function htmlFallback(InlineContent $node, string $core): string
    {
        if ($node instanceof Delete) {
            return '<del class="critic-delete">' . $core . '</del>';
        }
        $tag = $node instanceof Emphasis ? 'em' : ($node instanceof Strong ? 'strong' : 'del');

        return '<' . $tag . '>' . $core . '</' . $tag . '>';
    }

    /**
     * Markdown::sharesRun(): both are marks whose delimiters are made of one character.
     */
    public static function sharesRun(InlineContent $node, ?InlineContent $previous): bool
    {
        $mine = self::delimiter($node);
        $theirs = $previous === null ? null : self::delimiter($previous);

        return $mine !== null && $theirs !== null && $mine[0] === $theirs[0];
    }
}
