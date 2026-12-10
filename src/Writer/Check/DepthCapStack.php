<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088 depth-cap rescue, C2-I-118: openers that text leaves open across nodes, such as `{=` in a text behind each
 * of many spans, push a later span's bracket past the cap. Before a node's own opener would be read at the cap, the
 * most recent text openers still open take a backslash, so the escapes match the rounds of 0.2.0.
 *
 * @internal
 */
final class DepthCapStack
{
    /**
     * @var int
     */
    private const CAP = 200;

    /**
     * @var array<string, true>
     */
    private const LEAF_BLOCKS = [
        'paragraph' => true,
        'cell_paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'line' => true,
        'citation_definition' => true,
    ];

    /**
     * @var string
     */
    private const BRACED_MARKS = '/*_~=^,+-';

    /**
     * Unclosed text openers, innermost last.
     *
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private array $open = [];

    /**
     * The escapes to add, by text node.
     *
     * @var array<int, array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}>
     */
    private array $escapes = [];

    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes The top-level blocks of the group.
     *
     * @return array<int, array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}>
     */
    public function escapes(array $nodes): array
    {
        $this->escapes = [];
        foreach ($nodes as $node) {
            $this->visit($node);
        }

        return $this->escapes;
    }

    private function visit(Node $node): void
    {
        if (isset(self::LEAF_BLOCKS[$node->type])) {
            $this->open = [];
        }
        if ($node->kind === NodeType::Text) {
            $this->scan($node);

            return;
        }
        $opens = isset(Compare::CLOSING_MARKS[$node->type]) || $node->kind === NodeType::Image;
        if ($opens) {
            $excess = count($this->open) - self::CAP + 1;
            foreach ($excess > 0 ? array_splice($this->open, -$excess) : [] as $escape) {
                $id = spl_object_id($escape->node);
                $this->escapes[$id] = [$escape->node, [...$this->escapes[$id][1] ?? [], $escape->at]];
            }
        }
        $depth = count($this->open);
        foreach ($node->writtenInlines() as $child) {
            $this->visit($child);
        }
        if ($opens) {
            $this->open = array_slice($this->open, 0, $depth);
        }
    }

    private function scan(Node $text): void
    {
        $value = $text->value ?? '';
        $escaped = array_flip($this->w->escapesOf($text));
        $length = strlen($value);
        for ($at = 0; $at < $length; $at++) {
            $char = $value[$at];
            if (isset($escaped[$at])) {
                continue;
            }
            if ($char === '[' || ($char === '{' && $at + 1 < $length && str_contains(self::BRACED_MARKS, $value[$at + 1]))) {
                $this->open[] = new Escape($text, $at);
            } elseif ($char === ']' || ($char === '}' && $at > 0 && str_contains(self::BRACED_MARKS, $value[$at - 1]))) {
                $this->closeLast($char === ']' ? '[' : $value[$at - 1]);
            }
        }
    }

    private function closeLast(string $mark): void
    {
        for ($k = count($this->open) - 1; $k >= 0; $k--) {
            $opener = $this->open[$k];
            $value = $opener->node->value ?? '';
            $isBracket = $value[$opener->at] === '[';
            if ($mark === '[' ? $isBracket : !$isBracket && ($value[$opener->at + 1] ?? '') === $mark) {
                // `array_splice()` reindexes the whole stack; the innermost opener, the usual one, pops in constant time.
                if ($k === count($this->open) - 1) {
                    array_pop($this->open);
                } else {
                    array_splice($this->open, $k, 1);
                }

                return;
            }
        }
    }
}
