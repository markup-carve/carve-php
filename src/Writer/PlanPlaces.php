<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The position of each inline list in a planned block group.
 * Mirrors `notePlaces` and `innerPlace` in carve-js write-plan.ts.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 *
 * @internal
 */
final class PlanPlaces
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LIST_ITEM_DEFINITION_DESCRIPTION_FOOTNOTE = [
        NodeType::ListItem,
        NodeType::DefinitionDescription,
        NodeType::Footnote,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_COMMENT_SOFT_BREAK_HARD_BREAK = [NodeType::Comment, NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @var array<int, string>
     */
    private const FLAGS = [
        'paragraph', 'inItem', 'inQuote', 'inDescriptionList', 'nested', 'followed',
        'attributed', 'documentStart', 'line', 'term', 'capped',
    ];

    /**
     * @var int
     */
    private const MAX_DEPTH = 200;

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const BLOCK_CAP_CONTAINERS = [
        NodeType::BlockQuote, NodeType::ListNode, NodeType::ListItem, NodeType::DefinitionList, NodeType::DefinitionDescription,
        NodeType::Footnote, NodeType::Div,
        NodeType::Admonition, NodeType::Directive, NodeType::FigureGroup, NodeType::LineBlock,
    ];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const ITEM_BREAKERS = [
        NodeType::BlockQuote,
        NodeType::Div,
        NodeType::Admonition,
        NodeType::Directive,
        NodeType::BlockExtension,
    ];

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param array<mixed> $nodes
     * @param bool $first
     * @param string $path
     */
    public static function note(Plan $plan, array $nodes, string $path, bool $first): void
    {
        $pending = [[$nodes, $path, 0, 0, self::top()]];
        while ($pending !== []) {
            [$list, $listPath, $depth, $containers, $place] = array_pop($pending);
            $count = count($list);
            foreach ($list as $at => $node) {
                if (!is_array($node)) {
                    continue;
                }
                $type = self::type($node);
                $shape = self::blockShape($node, $containers);
                if ($shape !== null && $plan->undecided === null) {
                    $plan->undecided = $shape;
                }
                if (self::referenceNeedsCheck($node) && $plan->undecided === null) {
                    $plan->undecided = 'reference label';
                }
                $before = $at > 0 && is_array($list[$at - 1] ?? null) ? (self::type($list[$at - 1])->value ?? '') : null;
                $inner = self::inner($node, $place, $before, $at + 1 < $count);
                $inner['documentStart'] = $first && $depth === 0 && $at === 0;
                $below = $containers + (in_array($type, self::BLOCK_CAP_CONTAINERS, true) ? 1 : 0);
                if ($below > self::MAX_DEPTH / 2 && $type === NodeType::Image && $plan->undecided === null) {
                    $plan->undecided = 'deep image';
                }
                $inner['capped'] = $below >= self::MAX_DEPTH;
                foreach (self::slots($node) as $slot => $children) {
                    $childPath = $listPath . '/' . $at . '/' . $slot;
                    if (self::isLeafPlace($type, $slot)) {
                        $plan->places[$childPath] = self::pack($inner, $plan);
                    }
                    $pending[] = [$children, $childPath, $depth + 1, $below, $inner];
                }
            }
        }
    }

    private static function isLeafPlace(?NodeType $type, string $slot): bool
    {
        if ($slot === 'title') {
            return true;
        }
        if ($slot !== 'children') {
            return false;
        }

        return in_array($type, [
            NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph, NodeType::Line,
            NodeType::CitationDefinition,
            NodeType::SnippetDefinition, NodeType::LeafExtension,
        ], true);
    }

    /**
     * @phpstan-return Place|null
     */
    public static function get(Plan $plan, string $path): ?array
    {
        $bits = $plan->places[$path] ?? null;
        if ($bits === null) {
            return null;
        }
        $place = [];
        foreach (self::FLAGS as $at => $name) {
            $place[$name] = ($bits & (1 << $at)) !== 0;
        }
        $item = ($bits >> 11) & 3;
        $place['item'] = $item === 1 ? 'plain' : ($item === 2 ? 'task' : null);
        $before = $bits >> 13;
        $place['before'] = $before === 0 ? null : ($plan->beforeNames[$before] ?? null);

        return $place;
    }

    /**
     * @phpstan-param Place $place
     */
    private static function pack(array $place, Plan $plan): int
    {
        $bits = 0;
        foreach (self::FLAGS as $at => $name) {
            if ($place[$name]) {
                $bits |= 1 << $at;
            }
        }
        $bits |= match ($place['item']) {
            'plain' => 1 << 11,
            'task' => 2 << 11,
            default => 0,
        };
        $before = $place['before'];
        if ($before !== null) {
            $id = $plan->beforeIds[$before] ?? null;
            if ($id === null) {
                $id = count($plan->beforeNames) + 1;
                $plan->beforeIds[$before] = $id;
                $plan->beforeNames[$id] = $before;
            }
            $bits |= $id << 13;
        }

        return $bits;
    }

    /**
     * @phpstan-return Place
     */
    private static function top(): array
    {
        return [
            'paragraph' => false,
            'inItem' => false,
            'inQuote' => false,
            'inDescriptionList' => false,
            'nested' => false,
            'item' => null,
            'before' => null,
            'followed' => false,
            'attributed' => false,
            'documentStart' => false,
            'line' => false,
            'term' => false,
            'capped' => false,
        ];
    }

    /**
     * @phpstan-param Place $place
     *
     * @phpstan-return Place
     *
     * @param array<mixed> $node
     * @param array $place
     * @param bool $followed
     * @param string|null $before
     */
    private static function inner(array $node, array $place, ?string $before, bool $followed): array
    {
        $type = self::type($node);

        return [
            'paragraph' => $type === NodeType::Paragraph,
            'inItem' => !in_array($type, self::ITEM_BREAKERS, true)
                && ($place['inItem'] || in_array($type, self::KINDS_LIST_ITEM_DEFINITION_DESCRIPTION_FOOTNOTE, true)),
            'inQuote' => $place['inQuote'] || $type === NodeType::BlockQuote,
            'inDescriptionList' => $place['inDescriptionList'] || $type === NodeType::DefinitionList,
            'nested' => $place['nested'] || $type !== NodeType::Paragraph,
            'item' => $type === NodeType::ListItem ? (isset($node['task']) ? 'task' : 'plain')
                : ($type === NodeType::Paragraph ? $place['item'] : null),
            'before' => $before,
            'followed' => $followed,
            'attributed' => $type === NodeType::Paragraph && BraceBlock::of($node) !== '',
            'documentStart' => false,
            'line' => $type === NodeType::Line,
            'term' => $type === NodeType::DefinitionTerm,
            'capped' => false,
        ];
    }

    /**
     * @param array<mixed> $node
     * @param int $level
     */
    private static function blockShape(array $node, int $level): ?string
    {
        $type = self::type($node);
        if ($level >= self::MAX_DEPTH && in_array($type, self::BLOCK_CAP_CONTAINERS, true)) {
            return 'block depth cap';
        }
        if (
            $type === NodeType::Paragraph && !isset($node['role']) && self::holdsOnly(
                $node['children'] ?? [],
                static fn (array $child): bool => ($child['type'] ?? null) === NodeType::Image
                || (($child['type'] ?? null) === NodeType::Math && ($child['display'] ?? false) === true),
            )
        ) {
            return 'block role';
        }
        $children = $node['children'] ?? null;
        if (
            $type === NodeType::Footnote && is_array($children) && $children !== []
            && (!is_array($children[0] ?? null) || ($children[0]['type'] ?? null) !== NodeType::Paragraph)
        ) {
            return 'footnote container';
        }

        return null;
    }

    /**
     * @param mixed $children
     * @param callable(array<mixed>): bool $test
     */
    private static function holdsOnly(mixed $children, callable $test): bool
    {
        if (!is_array($children)) {
            return false;
        }
        $found = 0;
        foreach ($children as $child) {
            if (!is_array($child)) {
                return false;
            }
            if ($test($child)) {
                $found++;
            } elseif (!in_array(self::type($child), self::KINDS_COMMENT_SOFT_BREAK_HARD_BREAK, true)) {
                return false;
            }
        }

        return $found === 1;
    }

    /**
     * @param array<mixed> $node
     */
    private static function referenceNeedsCheck(array $node): bool
    {
        $type = self::type($node);
        if ($type === NodeType::Image) {
            return is_string($node['alt'] ?? null) && preg_match('/%%[^\r\n]*\[/u', $node['alt']) === 1;
        }
        if ($type !== NodeType::Link || ($node['refForm'] ?? null) !== 'collapsed') {
            return false;
        }
        $children = $node['children'] ?? null;
        foreach (is_array($children) ? $children : [] as $child) {
            if (is_array($child) && self::type($child) === NodeType::Comment) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $node
     */
    private static function type(array $node): ?NodeType
    {
        return ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
    }

    /**
     * Only node lists are positions. Attribute pairs and opaque extension data have no child position.
     *
     * @param array<mixed> $node
     *
     * @return array<string, array<mixed>>
     */
    private static function slots(array $node): array
    {
        $slots = [];
        foreach ($node as $name => $value) {
            if (
                in_array($name, ['attrs', 'metadata', 'data', 'pos', 'segments', 'props'], true)
                || !is_array($value) || !array_is_list($value)
            ) {
                continue;
            }
            if ($value !== [] && !is_array($value[0])) {
                continue;
            }
            $slots[$name] = $value;
        }

        return $slots;
    }
}
