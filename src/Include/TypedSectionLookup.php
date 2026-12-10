<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use function is_array;

/**
 * C2-N-025 to C2-N-028: where the section an include names lies in the resolved included document, as the indexes of
 * the `children` lists down to it. A heading id wins over a block id.
 *
 * @internal
 */
final class TypedSectionLookup
{
    /**
     * @return list<int>|null
     */
    public function heading(Document $document, string $name): ?array
    {
        return $this->find($document->children, $name, true, []);
    }

    /**
     * @return list<int>|null
     */
    public function block(Document $document, string $name): ?array
    {
        return $this->find($document->children, $name, false, []);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $list
     * @param string $name
     * @param bool $heading
     * @param list<int> $path
     *
     * @return list<int>|null
     */
    private function find(array $list, string $name, bool $heading, array $path): ?array
    {
        foreach ($list as $index => $node) {
            $attrs = get_object_vars($node)['attrs'] ?? null;
            $authored = $attrs instanceof Attributes ? $attrs->id : null;
            $named = $heading
                ? $node instanceof Heading && ($authored === $name || $node->generatedId === $name)
                : $this->eligible($node->type()) && $authored === $name;
            if ($named) {
                return [...$path, $index];
            }
            foreach ($this->bodies($node) as $at => $body) {
                $step = $at < 0 ? [$index] : [$index, $at];
                $nested = $this->find($body, $name, $heading, [...$path, ...$step]);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * The block lists inside a node, by the index of the child that holds each (-1: the node's own children).
     *
     * @return array<int, array<\MarkupCarve\Carve\Ast\BlockContent>>
     */
    private function bodies(BlockContent $node): array
    {
        if ($node instanceof ListNode) {
            $out = [];
            foreach ($node->children as $at => $item) {
                $out[$at] = $item instanceof ListItem ? $item->children : [];
            }

            return $out;
        }
        if ($node instanceof DefinitionList) {
            $out = [];
            foreach ($node->children as $at => $child) {
                if ($child instanceof DefinitionDescription) {
                    $out[$at] = $child->children;
                }
            }

            return $out;
        }
        if (!$this->bodyParent($node->type())) {
            return [];
        }
        $children = [];
        $held = get_object_vars($node)['children'] ?? null;
        foreach (is_array($held) ? $held : [] as $child) {
            if ($child instanceof BlockContent) {
                $children[] = $child;
            }
        }

        return [-1 => $children];
    }

    private function bodyParent(NodeType $type): bool
    {
        return match ($type) {
            NodeType::BlockQuote, NodeType::Div, NodeType::Admonition, NodeType::Directive, NodeType::FigureGroup,
            NodeType::Section, NodeType::BlockExtension, NodeType::ListItem, NodeType::DefinitionDescription => true,
            default => false,
        };
    }

    /**
     * Whether a block id can name a block of the type.
     */
    private function eligible(NodeType $type): bool
    {
        return match ($type) {
            NodeType::IncludeNode, NodeType::Comment, NodeType::Frontmatter, NodeType::LinkReferenceDefinition,
            NodeType::AbbreviationDef, NodeType::Footnote, NodeType::CitationDefinition, NodeType::SnippetDefinition,
            NodeType::TableRow, NodeType::TableCell, NodeType::ListItem => false,
            default => true,
        };
    }
}
