<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Option\HeadingIds;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;
use WeakReference;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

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
     * The schema kind of `$type`. Null only for the scratch carriers that are not schema nodes (the `title` holder of
     * the block pass, a writer read-back holder). An engine-view document transform may rewrite `$type`; syncKinds()
     * brings the kinds of its result back in step.
     */
    public ?NodeType $kind;

    /**
     * @param string $type
     * @param array<\MarkupCarve\Carve\Node>|null $children
     */
    public function __construct(public string $type, ?array $children = null)
    {
        // tryFrom() costs less per node than an enum constructor argument, whose class type check runs on every call.
        $this->kind = NodeType::tryFrom($type);
        $this->children = $children;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param array<\MarkupCarve\Carve\Node>|null $children
     */
    public static function of(NodeType $kind, ?array $children = null): self
    {
        return new self($kind->value, $children);
    }

    public static function span(NodeType $kind, int $start, int $end): self
    {
        $node = new self($kind->value);
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    /**
     * Derives `$kind` from `$type` again over this subtree, fields included.
     */
    public function syncKinds(): void
    {
        $this->kind = NodeType::tryFrom($this->type);
        foreach ($this->children ?? [] as $child) {
            $child->syncKinds();
        }
        foreach ($this->f as $value) {
            if ($value instanceof self) {
                $value->syncKinds();
            } elseif (is_array($value)) {
                // By value: a by-reference walk would separate every shared field array.
                $items = new RecursiveIteratorIterator(new RecursiveArrayIterator($value, RecursiveArrayIterator::CHILD_ARRAYS_ONLY));
                foreach ($items as $item) {
                    if ($item instanceof self) {
                        $item->syncKinds();
                    }
                }
            }
        }
    }

    public function attrs(): ?Attrs
    {
        $attrs = $this->f['attrs'] ?? null;

        return $attrs instanceof Attrs ? $attrs : null;
    }

    public function caption(): ?self
    {
        $caption = $this->f['caption'] ?? null;

        return $caption instanceof self ? $caption : null;
    }

    public function titleNode(): ?self
    {
        $title = $this->f['title'] ?? null;

        return $title instanceof self ? $title : null;
    }

    /**
     * @return list<self>
     */
    public function titleNodes(): array
    {
        $title = $this->f['title'] ?? null;
        $nodes = [];
        if (is_array($title)) {
            foreach ($title as $node) {
                if ($node instanceof self) {
                    $nodes[] = $node;
                }
            }
        }

        return $nodes;
    }

    /**
     * @return list<self>
     */
    public function fallbackNodes(): array
    {
        $fallback = $this->f['fallback'] ?? null;
        $nodes = [];
        if (is_array($fallback)) {
            foreach ($fallback as $node) {
                if ($node instanceof self) {
                    $nodes[] = $node;
                }
            }
        }

        return $nodes;
    }

    /**
     * @return array<string, list<self>>
     */
    public function slots(): array
    {
        $value = $this->f['slots'] ?? null;
        if (!is_array($value)) {
            return [];
        }
        $slots = [];
        foreach ($value as $name => $nodes) {
            if (is_string($name) && is_array($nodes)) {
                $slots[$name] = [];
                foreach ($nodes as $node) {
                    if ($node instanceof self) {
                        $slots[$name][] = $node;
                    }
                }
            }
        }

        return $slots;
    }

    public function rememberHeadingIds(HeadingIds $mode): void
    {
        $this->layout['resolvedHeadingIds'] = $mode;
    }

    public function resolvedHeadingIds(): ?HeadingIds
    {
        $mode = $this->layout['resolvedHeadingIds'] ?? null;

        return $mode instanceof HeadingIds ? $mode : null;
    }

    public function rememberSource(string $source): void
    {
        $this->layout['sourceText'] = $source;
        $this->layout['sourceOwner'] = WeakReference::create($this);
    }

    public function sourceText(): ?string
    {
        $owner = $this->layout['sourceOwner'] ?? null;
        $source = $this->layout['sourceText'] ?? null;

        return $owner instanceof WeakReference && $owner->get() === $this && is_string($source) ? $source : null;
    }

    public function level(): ?int
    {
        $level = $this->f['level'] ?? null;

        return is_int($level) ? $level : null;
    }

    public function value(): string
    {
        $value = $this->f['value'] ?? null;

        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string)$value : '');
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
        $node = new self('text');
        $node->f = ['value' => $value];
        $node->start = $start;
        $node->end = $end;

        return $node;
    }
}
