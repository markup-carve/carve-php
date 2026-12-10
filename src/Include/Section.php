<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use function count;
use function in_array;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Section
{
    /**
     * Block parents whose own children are selectable body blocks (C2-N-029).
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BODY_PARENTS = [
        NodeType::BlockQuote, NodeType::Div, NodeType::Admonition, NodeType::Directive, NodeType::FigureGroup,
        NodeType::Section, NodeType::BlockExtension, NodeType::ListItem, NodeType::DefinitionDescription,
    ];

    /**
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    public static function select(Node $document, string $name): ?array
    {
        $heading = self::find($document, $name, true);
        $found = $heading ?? self::find($document, $name, false);
        if ($found === null) {
            return null;
        }
        [$list, $index] = $found;
        if ($heading === null) {
            $selected = [$list[$index]];
        } else {
            $level = $list[$index]->f['level'];
            $selected = [];
            $count = count($list);
            for ($i = $index; $i < $count; $i++) {
                $node = $list[$i];
                if ($i > $index && $node->kind === NodeType::Heading && $node->f['level'] <= $level) {
                    break;
                }
                $selected[] = $node;
            }
        }
        $taken = [];
        foreach ($selected as $node) {
            $taken[spl_object_id($node)] = true;
        }
        foreach (self::definitions($document) as $definition) {
            if (!isset($taken[spl_object_id($definition)])) {
                $selected[] = $definition;
            }
        }

        return $selected;
    }

    /**
     * @return array{0: array<\MarkupCarve\Carve\Node>, 1: int}|null
     */
    private static function find(Node $document, string $name, bool $heading): ?array
    {
        return self::findIn($document->children ?? [], $name, $heading);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param bool $heading
     * @param string $name
     *
     * @return array{0: array<\MarkupCarve\Carve\Node>, 1: int}|null
     */
    private static function findIn(array $list, string $name, bool $heading): ?array
    {
        foreach ($list as $index => $node) {
            $attrs = $node->attrs();
            $authored = $attrs instanceof Attrs ? $attrs->id : null;
            $generated = $node->f['generatedId'] ?? null;
            if ($heading && $node->kind === NodeType::Heading && ($authored === $name || $generated === $name)) {
                return [$list, $index];
            }
            if (!$heading && self::eligible($node) && $authored === $name) {
                return [$list, $index];
            }
            foreach (self::bodyLists($node) as $body) {
                $nested = self::findIn($body, $name, $heading);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }

    /**
     * The body's selectable block lists, omitting structural list and definition wrappers.
     *
     * @return array<array<\MarkupCarve\Carve\Node>>
     */
    private static function bodyLists(Node $node): array
    {
        if ($node->kind === NodeType::ListNode) {
            $lists = [];
            foreach ($node->children ?? [] as $item) {
                $lists[] = $item->children ?? [];
            }

            return $lists;
        }
        if ($node->kind === NodeType::DefinitionList) {
            $lists = [];
            foreach ($node->children ?? [] as $description) {
                if ($description->kind === NodeType::DefinitionDescription) {
                    $lists[] = $description->children ?? [];
                }
            }

            return $lists;
        }

        return in_array($node->kind, self::BODY_PARENTS, true) ? [$node->children ?? []] : [];
    }

    private static function eligible(Node $node): bool
    {
        return !in_array($node->kind, [
            NodeType::IncludeNode, NodeType::Comment, NodeType::Frontmatter, NodeType::LinkReferenceDefinition, NodeType::AbbreviationDef,
            NodeType::Footnote, NodeType::CitationDefinition, NodeType::SnippetDefinition, NodeType::TableRow,
            NodeType::TableCell, NodeType::ListItem,
        ], true);
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function definitions(Node $document): array
    {
        $out = [];
        $stack = [$document];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (
                in_array($node->kind, [
                    NodeType::LinkReferenceDefinition, NodeType::AbbreviationDef, NodeType::Footnote,
                    NodeType::CitationDefinition, NodeType::SnippetDefinition,
                ], true)
            ) {
                $out[] = $node;
            }
            foreach (array_reverse($node->children ?? []) as $child) {
                $stack[] = $child;
            }
        }

        return $out;
    }
}
