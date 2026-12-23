<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use function array_slice;

/**
 * What a matcher receives for the core node it claims (C2-X-007, C2-X-009, C2-X-011).
 */
final readonly class Claim
{
    /**
     * C2-X-075: the quote glyphs smart punctuation is written with in plain text, as the render that runs the claim
     * writes them; null writes each node's glyph.
     */
    public ?QuoteGlyphs $quotes;

    /**
     * C2-I-105: the apostrophe glyph written with `$quotes`; null when `$quotes` is null.
     */
    public ?string $apostrophe;

    /**
     * @internal
     *
     * @param \MarkupCarve\Carve\Ast\Enum\BlockExtensionForm|\MarkupCarve\Carve\Ast\Enum\InlineExtensionForm $form
     * @param string $name The source name.
     * @param \MarkupCarve\Carve\Ast\Value\BlockExtensionSource|\MarkupCarve\Carve\Ast\Value\InlineExtensionSource $source The
     *   source record (C2-X-024), as the extension node the claim becomes carries it.
     * @param \MarkupCarve\Carve\Extension\ClaimSite $site The claimed node and the divs inside it.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $glyphs The engine's quote glyphs and
     *   apostrophe, in that order.
     */
    public function __construct(
        public BlockExtensionForm|InlineExtensionForm $form,
        public string $name,
        public BlockExtensionSource|InlineExtensionSource $source,
        private ClaimSite $site,
        ?array $glyphs = null,
    ) {
        $this->quotes = $glyphs === null ? null : new QuoteGlyphs($glyphs[0], $glyphs[1], $glyphs[2], $glyphs[3]);
        $this->apostrophe = $glyphs[4] ?? null;
    }

    /**
     * The claimed core node.
     */
    public function typedNode(): TypedNode
    {
        return $this->site->node();
    }

    /**
     * The source name of a div inside the claimed node (`::: tab` is `tab`), or null for one written without a name.
     */
    public function divName(TypedNode $div): ?string
    {
        return $this->site->divName($div);
    }

    /**
     * C2-X-024: the source record of a div inside the claimed node, as an extension node it becomes carries it.
     */
    public function divSourceOf(TypedNode $div, string $name): BlockExtensionSource
    {
        return $this->site->divSource($div, $name);
    }

    /**
     * C2-X-024: the attributes of a named div without its name class.
     */
    public function divAttrs(?Attributes $attrs): ?Attributes
    {
        if ($attrs === null) {
            return null;
        }
        $classes = array_slice($attrs->classes ?? [], 1);

        return $attrs->id === null && $classes === [] && $attrs->keyValues === null
            ? null : new Attributes($attrs->id, $classes === [] ? null : $classes, $attrs->keyValues);
    }

    /**
     * The claimed inline content as a fallback can hold it: each core inline extension in it, at any depth, becomes the
     * span the renderer writes for it (C2-X-022, C2-A-124). Empty for a claim of another form. `$bare` writes the span
     * with only its `ext-NAME` class, as the glossary term of 0.1 does.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    public function fallbackInlines(bool $bare = false): array
    {
        $core = $this->typedNode();

        return $core instanceof InlineExtension ? $this->loweredAll($core->children, $bare) : [];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $bare
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function loweredAll(array $nodes, bool $bare): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($bare && $node instanceof InlineExtension && str_contains($node->name, '.')) {
                // A qualified extension stands as its fallback, as 0.1 `Apparatus::coreInlines()` wrote it.
                array_push($out, ...$node->fallback ?? []);
            } else {
                $out[] = $this->lowered($node, $bare);
            }
        }

        return $out;
    }

    private function lowered(InlineContent $node, bool $bare): InlineContent
    {
        if ($node instanceof InlineExtension && !str_contains($node->name, '.')) {
            $children = $this->loweredAll($node->children, $bare);

            return $bare ? new Span($children, new Attributes(classes: ['ext-' . $node->name])) : new Span(
                children: $children,
                attrs: new Attributes($node->attrs?->id, ['ext-' . $node->name, ...$node->attrs->classes ?? []], $node->attrs?->keyValues),
                pos: $node->pos,
                dir: $node->dir,
                lang: $node->lang,
            );
        }
        if (
            !$node instanceof Emphasis && !$node instanceof Strong && !$node instanceof Link && !$node instanceof Span
            && !$node instanceof Delete && !$node instanceof Insert && !$node instanceof Highlight && !$node instanceof Strike
            && !$node instanceof Subscript && !$node instanceof Superscript && !$node instanceof Underline
            && !$node instanceof SmallCaps && !$node instanceof InlineFootnote
        ) {
            return $node;
        }
        $children = $this->loweredAll($node->children, $bare);

        // An unchanged node stays the claimed one, which keeps its engine facts.
        return $children === $node->children ? $node : $node->withChildren($children);
    }
}
