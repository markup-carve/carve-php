<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The position of each inline list in a planned block group.
 * Mirrors `notePlaces` and `innerPlace` in carve-js write-plan.ts.
 *
 * @phpstan-import-type Place from \MarkupCarve\Carve\Writer\PlanLines
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * @var string
     */
    private const COLLAPSED = 'collapsed';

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

    private function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * Records the place of every inline list under `$nodes` and the first shape the planner cannot model.
     *
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $first
     */
    public static function note(Plan $plan, array $nodes, string $path, bool $first): void
    {
        (new self($plan->read))->walk($plan, $plan->read->nodesIn($nodes), $path, $first);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Plan $plan
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $first
     */
    private function walk(Plan $plan, array $nodes, string $path, bool $first): void
    {
        $pending = [[$nodes, $path, 0, 0, self::top()]];
        while ($pending !== []) {
            [$list, $listPath, $depth, $containers, $place] = array_pop($pending);
            $count = count($list);
            foreach ($list as $at => $node) {
                $type = $this->read->kind($node);
                $shape = $this->blockShape($node, $containers);
                if ($shape !== null && $plan->undecided === null) {
                    $plan->undecided = $shape;
                }
                if ($this->referenceNeedsCheck($node) && $plan->undecided === null) {
                    $plan->undecided = 'reference label';
                }
                $before = $at > 0 ? ($this->read->kind($list[$at - 1])->value ?? '') : null;
                $inner = $this->inner($node, $place, $before, $at + 1 < $count);
                $inner['documentStart'] = $first && $depth === 0 && $at === 0;
                $below = $containers + (in_array($type, self::BLOCK_CAP_CONTAINERS, true) ? 1 : 0);
                if ($below > self::MAX_DEPTH / 2 && $type === NodeType::Image && $plan->undecided === null) {
                    $plan->undecided = 'deep image';
                }
                $inner['capped'] = $below >= self::MAX_DEPTH;
                foreach ($this->read->nodeLists($node) as $slot => $children) {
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array $place
     * @param bool $followed
     * @param string|null $before
     */
    private function inner(Node $node, array $place, ?string $before, bool $followed): array
    {
        $type = $this->read->kind($node);

        return [
            'paragraph' => $type === NodeType::Paragraph,
            'inItem' => !in_array($type, self::ITEM_BREAKERS, true)
                && ($place['inItem'] || in_array($type, self::KINDS_LIST_ITEM_DEFINITION_DESCRIPTION_FOOTNOTE, true)),
            'inQuote' => $place['inQuote'] || $type === NodeType::BlockQuote,
            'inDescriptionList' => $place['inDescriptionList'] || $type === NodeType::DefinitionList,
            'nested' => $place['nested'] || $type !== NodeType::Paragraph,
            'item' => $type === NodeType::ListItem ? ($this->read->hasTask($node) ? 'task' : 'plain')
                : ($type === NodeType::Paragraph ? $place['item'] : null),
            'before' => $before,
            'followed' => $followed,
            'attributed' => $type === NodeType::Paragraph && BraceBlock::of($node, [], $this->read) !== '',
            'documentStart' => false,
            'line' => $type === NodeType::Line,
            'term' => $type === NodeType::DefinitionTerm,
            'capped' => false,
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $level
     */
    private function blockShape(Node $node, int $level): ?string
    {
        $type = $this->read->kind($node);
        if ($level >= self::MAX_DEPTH && in_array($type, self::BLOCK_CAP_CONTAINERS, true)) {
            return 'block depth cap';
        }
        if (
            $type === NodeType::Paragraph && !$this->read->hasRole($node) && $this->holdsOnly(
                $this->read->childList($node),
                fn (array|Node $child): bool => $child instanceof Image
                || ($child instanceof Math && $this->read->display($child)),
            )
        ) {
            return 'block role';
        }
        $children = $this->read->childList($node);
        if ($type === NodeType::Footnote && $children !== [] && !($children[0] ?? null) instanceof Paragraph) {
            return 'footnote container';
        }

        return null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $test
     */
    private function holdsOnly(array $children, Closure $test): bool
    {
        $found = 0;
        foreach ($children as $child) {
            if ($test($child)) {
                $found++;
            } elseif (!$this->read->isAny($child, self::KINDS_COMMENT_SOFT_BREAK_HARD_BREAK)) {
                return false;
            }
        }

        return $found === 1;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function referenceNeedsCheck(Node $node): bool
    {
        $type = $this->read->kind($node);
        if ($type === NodeType::Image) {
            $alt = $this->read->alt($node);

            return $alt !== null && preg_match('/%%[^\r\n]*\[/u', $alt) === 1;
        }
        if ($type !== NodeType::Link || $this->read->refForm($node) !== self::COLLAPSED) {
            return false;
        }
        foreach ($this->read->childList($node) as $child) {
            if ($child instanceof Comment) {
                return true;
            }
        }

        return false;
    }
}
