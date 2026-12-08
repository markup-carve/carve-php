<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * Field reads of `NodeRead` for the writer's inline and text.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadInline
{
    /**
     * A string field, empty where the node has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $field
     */
    public function str(Node|array|null $node, string $field): string
    {
        $value = $node instanceof Node ? $node->{$field} ?? null : $node[$field] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : '');
    }

    /**
     * Whether the children of a node of `$kind` are inline nodes (carve-js `isInlineParent`).
     */
    public function holdsInlines(?NodeType $kind): bool
    {
        return match ($kind) {
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition, NodeType::Emphasis, NodeType::Strong, NodeType::Underline, NodeType::Strike,
            NodeType::Highlight, NodeType::Superscript, NodeType::Subscript, NodeType::Insert, NodeType::Delete,
            NodeType::Span, NodeType::Link, NodeType::InlineFootnote, NodeType::InlineExtension, NodeType::LeafExtension,
            NodeType::SmallCaps => true,
            default => false,
        };
    }

    /**
     * Whether the node is a text with its value and no other field.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function bareText(Node|array|null $node): bool
    {
        if ($node instanceof Node) {
            return $node instanceof Text && $node->attrs === null && $node->data === null && $node->pos === null
                && $node->segments === null && $node->metadata === null && $node->dir === null && $node->lang === null;
        }

        return $node !== null && count($node) === 2 && ($node['type'] ?? null) === NodeType::Text
            && is_string($node['value'] ?? null);
    }

    /**
     * The inline spelling `:name[body]` an inline extension was read from, null where it was not read inline.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function inlineSourceText(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            $source = $node instanceof InlineExtension ? $node->source : null;

            return $source !== null ? ':' . $source->name . '[' . $source->body . ']' : null;
        }
        $source = $node['source'] ?? null;
        if (!is_array($source) || ($source['form'] ?? null) !== 'inline') {
            return null;
        }
        $name = $source['name'] ?? null;
        $body = $source['body'] ?? null;

        return is_string($name) && is_string($body) ? ':' . $name . '[' . $body . ']' : null;
    }

    /**
     * Whether a string of the node's attributes holds `$mark`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param string $mark
     */
    public function attrsHold(Node|array|null $node, string $mark): bool
    {
        if ($node instanceof Node) {
            $attrs = property_exists($node, 'attrs') ? $node->attrs : null;
            if (!$attrs instanceof Attributes) {
                return false;
            }
            $strings = [$attrs->id ?? '', ...$attrs->classes ?? []];
            foreach ($attrs->keyValues ?? [] as [$key, $value]) {
                $strings[] = $key;
                $strings[] = $value;
            }

            return str_contains(implode("\0", $strings), $mark);
        }
        $attrs = $node['attrs'] ?? null;

        return is_array($attrs) && Inline::holds($attrs, $mark);
    }

    /**
     * `Inline::holds()` of a readonly node: whether one of its strings, at any depth, holds `$mark`. Only value objects
     * are left out, as `(array)$node` iterated holds them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     * @param string|null $skip A field of `$node` itself left out.
     */
    public function textHolds(Node $node, string $mark, ?string $skip = null): bool
    {
        foreach ((array)$node as $key => $value) {
            if ($key === $skip || $value === null) {
                continue;
            }
            $value = $value instanceof BackedEnum ? $value->value : $value;
            if (
                is_string($value) ? str_contains($value, $mark)
                : ($value instanceof Node ? $this->textHolds($value, $mark) : is_array($value) && $this->listHolds($value, $mark))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<DecodedValue> $list
     * @param string $mark
     */
    private function listHolds(array $list, string $mark): bool
    {
        foreach ($list as $item) {
            $item = $item instanceof BackedEnum ? $item->value : $item;
            if (
                is_string($item) ? str_contains($item, $mark)
                : ($item instanceof Node ? $this->textHolds($item, $mark) : is_array($item) && $this->listHolds($item, $mark))
            ) {
                return true;
            }
        }

        return false;
    }
}
