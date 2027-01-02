<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Export\MarkdownSyntax;

/**
 * What the Markdown export reads of a readonly inline whatever its context: its literal text, its children, the
 * delimiter run it is written with, and its attributes in the engine form.
 *
 * @internal
 */
final class TypedMarkdownNodes
{
    /**
     * The document holds an extension node. The extension classes are rarely loaded, and an `instanceof` against a
     * class that is not loaded looks it up every time, so the hot paths test this first.
     */
    public bool $extensions = false;

    /**
     * Markdown::inlineLiteral(): the literal text a node writes with nothing of its own around it, before escaping.
     */
    public function literal(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Text, $node instanceof LiteralInline => MarkdownSyntax::clean($node->value),
            $node instanceof Mention => MarkdownSyntax::clean($node->label ?? '@' . $node->target),
            $node instanceof Tag => MarkdownSyntax::clean('#' . $node->name),
            $node instanceof CitationGroup => MarkdownSyntax::clean($node->raw),
            $node instanceof Symbol => ':' . MarkdownSyntax::clean($node->name) . ':',
            default => null,
        };
    }

    /**
     * The text MarkdownAutolinks tests for a candidate: text and literals as written, the others as literal().
     */
    public function candidateText(InlineContent $node): ?string
    {
        return $node instanceof Text || $node instanceof LiteralInline ? $node->value : $this->literal($node);
    }

    /**
     * The inline children of a node that has them, or null for a leaf.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public function children(InlineContent $node): ?array
    {
        return match (true) {
            $node instanceof Emphasis, $node instanceof Strong, $node instanceof Strike, $node instanceof Delete,
            $node instanceof Underline, $node instanceof Subscript, $node instanceof Superscript, $node instanceof Highlight,
            $node instanceof Insert, $node instanceof SmallCaps => $node->children,
            $node instanceof Span, $node instanceof Link, $node instanceof InlineFootnote => $node->children,
            default => $this->extensions && $node instanceof InlineExtension ? $node->children : null,
        };
    }

    /**
     * Exporter::extensionContent(): what an inline extension with no exporter writes, its fallback where its name is
     * qualified, else its children.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function extensionContent(InlineExtension $node): array
    {
        return str_contains($node->name, '.') && $node->fallback !== null ? $node->fallback : $node->children;
    }

    /**
     * The content of a node that Markdown writes without markup of its own, or null.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public function flattened(InlineContent $node): ?array
    {
        return match (true) {
            $node instanceof Span => $node->children,
            $node instanceof InlineExtension => $this->extensionContent($node),
            default => null,
        };
    }

    /**
     * The key of the abbreviation that is all of `$nodes`, also inside marks and links, whose content stays in place.
     * Call it after they are written: an exporter may replace the content of its extension.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedExporters $exporters
     */
    public function soleAbbreviation(array $nodes, TypedExporters $exporters): ?string
    {
        while (isset($nodes[0]) && !isset($nodes[1])) {
            $node = $nodes[0];
            if ($node instanceof Abbreviation) {
                return $node->key;
            }
            // A note is written elsewhere, and a missing reference keeps its label as text.
            if (
                $node instanceof InlineFootnote || ($node instanceof Link && $node->key !== null && $node->href === null)
                || ($node instanceof InlineExtension && !$exporters->keepsFallback($node))
            ) {
                return null;
            }
            $nodes = $this->extensions && $node instanceof InlineExtension
                ? $this->extensionContent($node) : $this->children($node) ?? [];
        }

        return null;
    }

    /**
     * Markdown::MARK_DELIMITERS: the delimiter run of a mark the export can write with one.
     */
    public function delimiter(InlineContent $node): ?string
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
    public function htmlFallback(InlineContent $node, string $core): string
    {
        if ($node instanceof Delete) {
            return '<del class="critic-delete">' . $core . '</del>';
        }
        $tag = $node instanceof Emphasis ? 'em' : ($node instanceof Strong ? 'strong' : 'del');

        return '<' . $tag . '>' . $core . '</' . $tag . '>';
    }

    /**
     * The engine form of readonly authored attributes, which the engine's attribute helpers read.
     */
    public function attrs(?Attributes $attributes): ?Attrs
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
     * Exporter::isSkippedBreak(): the break beside a line of only comments.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $at
     * @param bool $nested
     */
    public function skippedBreak(array $nodes, int $at, bool $nested): bool
    {
        return $this->commentLine($nodes, $at - 1, -1, false, $nested) || $this->commentLine($nodes, $at + 1, 1, true, $nested);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $from
     * @param int $step
     * @param bool $atEnd
     * @param bool $nested
     */
    private function commentLine(array $nodes, int $from, int $step, bool $atEnd, bool $nested): bool
    {
        $comment = false;
        $count = count($nodes);
        for ($at = $from; $at >= 0 && $at < $count; $at += $step) {
            $node = $nodes[$at];
            if ($node instanceof Comment) {
                $comment = true;
            } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
                return $comment && !$atEnd;
            } elseif (!$node instanceof Text || preg_match('/^[ \t]*$/', $node->value) !== 1) {
                return false;
            }
        }

        return $comment && !$nested;
    }

    /**
     * Markdown::sharesRun(): both are marks whose delimiters are made of one character.
     */
    public function sharesRun(InlineContent $node, ?InlineContent $previous): bool
    {
        $mine = $this->delimiter($node);
        $theirs = $previous === null ? null : $this->delimiter($previous);

        return $mine !== null && $theirs !== null && $mine[0] === $theirs[0];
    }

    public function captionOf(object $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote
            || $node instanceof Table || $node instanceof FigureGroup || $node instanceof IncludeNode ? $node->caption : null;
    }
}
