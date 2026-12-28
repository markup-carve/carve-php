<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-H-143: the plain text of readonly inlines, `PlainText::of()` or `PlainText::written()` under the typography of
 * one render.
 *
 * @internal
 */
final class TypedPlainText
{
    /**
     * The quote kinds, by their place in a glyph set.
     *
     * @var array<string, int>
     */
    private const QUOTE_AT = [
        'left_double_quote' => 0,
        'right_double_quote' => 1,
        'left_single_quote' => 2,
        'right_single_quote' => 3,
        'apostrophe' => 4,
    ];

    /**
     * The plain text of a snippet use: that of its copy, or its spelling (C2-N-091, C2-N-093).
     *
     * @var (\Closure(\MarkupCarve\Carve\Ast\Node\SnippetUse): string)|null
     */
    public ?Closure $useText = null;

    /**
     * @param bool $source A smart punctuation node writes its source (`written()` while smart typography is off).
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     * @param array<string, string>|null $symbols Set for a caption label: a symbol writes its text (C2-B-208).
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The caption numbers of a changed view.
     */
    public function __construct(
        private readonly bool $source,
        private readonly ?array $quotes,
        private readonly ?array $symbols = null,
        private readonly ?TypedResolution $resolution = null,
    ) {
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function of(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= $this->node($node);
        }

        return $out;
    }

    private function node(InlineContent $node): string
    {
        $kids = $this->children($node);
        if ($kids !== []) {
            return $node instanceof InlineExtension && $node->name === 'index' ? '' : $this->of($kids);
        }

        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math => $node->value,
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof Image => $node->alt ?? '',
            $node instanceof Abbreviation => $node->key,
            $node instanceof Mention => '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            default => $this->derived($node),
        };
    }

    private function derived(InlineContent $node): string
    {
        return match (true) {
            $node instanceof SmartPunctuation => $this->source ? $node->source : $this->glyph($node),
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof CaptionNumber => (string)($this->resolution === null ? $node->n : $this->resolution->captionNumber($node)),
            $node instanceof Ruby => $this->ruby($node),
            $node instanceof Symbol && $this->symbols !== null => $this->symbols[$node->name] ?? ':' . $node->name . ':',
            $node instanceof SnippetUse && $this->useText !== null => ($this->useText)($node),
            default => '',
        };
    }

    /**
     * The inline children of an inline node, or none. An inline footnote has children but no plain text.
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function children(InlineContent $node): array
    {
        return match (true) {
            $node instanceof Emphasis, $node instanceof Strong, $node instanceof Delete, $node instanceof Insert,
            $node instanceof Highlight, $node instanceof Strike, $node instanceof Subscript, $node instanceof Superscript,
            $node instanceof Underline, $node instanceof SmallCaps, $node instanceof Span, $node instanceof Link,
            $node instanceof InlineExtension => $node->children,
            default => [],
        };
    }

    /**
     * PlainText::quotedGlyph(): a quote or the apostrophe with the glyph of its kind takes that of the options.
     */
    private function glyph(SmartPunctuation $node): string
    {
        if ($this->quotes === null) {
            return $node->glyph;
        }
        $own = Tables::SMART_GLYPHS[$node->kind->value] ?? null;
        if ($node->glyph !== $own) {
            return $node->glyph;
        }
        $at = self::QUOTE_AT[$node->kind->value] ?? null;

        return $at === null ? $node->glyph : $this->quotes[$at];
    }

    private function ruby(Ruby $node): string
    {
        $out = '';
        foreach ($node->pairs as $pair) {
            $out .= $this->of($pair->base) . '(' . $this->of($pair->annotation) . ')';
        }

        return $out;
    }

    /**
     * The node count and the text bytes of inline content.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array{0: int, 1: int}
     */
    public function sizeOf(array $nodes): array
    {
        $count = 0;
        $bytes = 0;
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $count++;
            $bytes += $node instanceof Text ? strlen($node->value) : 0;
            array_push($nodes, ...$this->children($node));
        }

        return [$count, $bytes];
    }
}
