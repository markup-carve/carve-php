<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;

/**
 * What a matcher receives for the core node it claims (C2-X-007, C2-X-009, C2-X-011).
 */
final class Claim
{
    private ?TypedNodeMap $map = null;

    /**
     * @internal
     *
     * @param string $form `div`, `fence`, `inline` or `leaf`.
     * @param string $name The source name.
     * @param \MarkupCarve\Carve\Node $engineNode The claimed core node. @internal Hosts read `typedNode()`.
     * @param array<string, string> $source The source record (C2-X-024).
     * @param \Closure(\MarkupCarve\Carve\Node): ?string $sourceName The source name of a div in the body. @internal
     * @param \Closure(\MarkupCarve\Carve\Node, string): array<string, string> $divSource The source record of a div.
     * @param array<string, string> $texts The source texts by file, for the positions of `typedNode()`.
     * @param \MarkupCarve\Carve\Json\TreeEncoder|null $encoder Shared by the claims of one pass, so each text's line
     *   starts are read once.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs smart punctuation
     *   is written with in plain text, as the render that runs the claim writes them; null writes each node's glyph.
     */
    public function __construct(
        public readonly string $form,
        public readonly string $name,
        public readonly Node $engineNode,
        public readonly array $source,
        public readonly Closure $sourceName,
        public readonly Closure $divSource,
        private readonly array $texts = [],
        private readonly ?TreeEncoder $encoder = null,
        public readonly ?array $quotes = null,
    ) {
    }

    /**
     * The claimed core node.
     */
    public function typedNode(): TypedNode
    {
        $this->map ??= new TypedNodeMap($this->texts, true, $this->encoder);

        return $this->map->typed($this->engineNode);
    }

    /**
     * The source name of a div inside the claimed node (`::: tab` is `tab`), or null for one written without a name.
     */
    public function divName(TypedNode $div): ?string
    {
        $this->map ??= new TypedNodeMap($this->texts, true, $this->encoder);

        return ($this->sourceName)($this->map->engineNode($div));
    }

    /**
     * C2-X-024: the source record of a div inside the claimed node, as an extension node it becomes carries it.
     *
     * @return array<string, string>
     */
    public function divSourceOf(TypedNode $div, string $name): array
    {
        $this->map ??= new TypedNodeMap($this->texts, true, $this->encoder);

        return ($this->divSource)($this->map->engineNode($div), $name);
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

    /**
     * A deep copy of the claimed node, for the fallback of the extension node the transform returns (C2-X-016).
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @return \MarkupCarve\Carve\Node
     */
    public function copyNode(): Node
    {
        return Extensions::copy($this->engineNode);
    }

    /**
     * @internal The engine form of what a transform returns for this claim; the claimed nodes it keeps are copies.
     */
    public function apply(ClaimTransform $transform): ?Node
    {
        $node = $transform->transform($this);
        if ($node === null) {
            return null;
        }
        $this->map ??= new TypedNodeMap($this->texts, true, $this->encoder);

        return $this->map->engineOf($node);
    }

    private function lowered(InlineContent $node, bool $bare): InlineContent
    {
        if ($node instanceof InlineExtension && !str_contains($node->name, '.')) {
            $children = $this->loweredAll($node->children, $bare);

            return $bare ? new Span($children, new Attributes(classes: ['ext-' . $node->name])) : new Span(
                children: $children,
                attrs: new Attributes($node->attrs?->id, ['ext-' . $node->name, ...$node->attrs->classes ?? []], $node->attrs?->keyValues),
                pos: $node->pos,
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
