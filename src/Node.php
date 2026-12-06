<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * One node of the AST 2.0 tree (C2-A-021). The type name is the schema type; fields other than
 * `type`, `children` and `pos` live in `$f` under their schema names. Positions are byte offsets
 * into the source; lines and columns are derived when the tree is encoded (C2-A-140).
 *
 * @internal
 */
final class Node
{
    /**
     * The types whose children are inlines (carve-js `isInlineParent`).
     *
     * @var array<string, true>
     */
    public const INLINE_PARENTS = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'citation_definition' => true,
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'span' => true,
        'link' => true,
        'inline_footnote' => true,
        'inline_extension' => true,
        'leaf_extension' => true,
        'small_caps' => true,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Node>|null
     */
    public ?array $children = null;

    /**
     * @var array<string, mixed>
     */
    public array $f = [];

    /**
     * Content line spans of an inline leaf before the inline pass: flat start/end offsets.
     *
     * @var array<int>|null
     */
    public ?array $lines = null;

    public int $start = -1;

    public int $end = -1;

    public int $ownStart = -1;

    public ?string $file = null;

    /**
     * @var array<string>
     */
    public array $includeChain = [];

    public ?self $noteDefinition = null;

    /**
     * The link reference definition a reference resolved to, from its include file where it has one.
     */
    public ?self $linkDefinition = null;

    /**
     * C2-X-032: an extension node in the slots of one whose renderer is registered shows its slots too.
     */
    public bool $slotView = false;

    /**
     * C2-X-008: the name after the opener run of a div, as written; null for every other node.
     */
    public ?string $sourceName = null;

    /**
     * The source-layout facts the parser knows when it builds the node (source-layout.md); never encoded in the tree.
     *
     * @var array<string, mixed>
     */
    public array $layout = [];

    /**
     * @var array<string, string>
     */
    public array $includeSources = [];

    /**
     * The `pos` of a node read from JSON, packed by TreeDecoder when it has the six integer fields; see
     * TreeDecoder::position().
     */
    public string $treePos = '';

    /**
     * The schema kind. Null only for the scratch carriers the output side still builds by name (a writer `title`
     * holder); carve-php#6691 moves that side onto the readonly nodes, and `$type` goes with it.
     */
    public readonly ?NodeType $kind;

    /**
     * @param string $type
     * @param array<\MarkupCarve\Carve\Node>|null $children
     * @param \MarkupCarve\Carve\Ast\NodeType|null $kind
     */
    public function __construct(public string $type, ?array $children = null, ?NodeType $kind = null)
    {
        $this->kind = $kind ?? NodeType::tryFrom($type);
        $this->children = $children;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param array<\MarkupCarve\Carve\Node>|null $children
     */
    public static function of(NodeType $kind, ?array $children = null): self
    {
        return new self($kind->value, $children, $kind);
    }

    public static function span(NodeType $kind, int $start, int $end): self
    {
        $node = new self($kind->value, null, $kind);
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    public function attrs(): ?Attrs
    {
        $attrs = $this->f['attrs'] ?? null;

        return $attrs instanceof Attrs ? $attrs : null;
    }

    /**
     * @param string $type
     * @param int $start
     * @param int $end
     *
     * @return self
     */
    public static function at(string $type, int $start, int $end): self
    {
        $node = new self($type);
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    /**
     * @param string $value
     * @param int $start
     * @param int $end
     *
     * @return self
     */
    public static function text(string $value, int $start, int $end): self
    {
        $node = new self('text', null, NodeType::Text);
        $node->f = ['value' => $value];
        $node->start = $start;
        $node->end = $end;

        return $node;
    }
}
