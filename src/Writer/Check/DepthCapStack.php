<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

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
    private const CAP = Tables::INLINE_DEPTH;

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
    private const BRACED_MARKS = Marks::MARKS;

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
            $openCount = count($this->open);
            while ($openCount >= self::CAP) {
                $escape = array_pop($this->open);
                $id = spl_object_id($escape->node);
                $this->escapes[$id] = [$escape->node, [...$this->escapes[$id][1] ?? [], $escape->at]];
                $value = $escape->node->value ?? '';
                $afterBrace = $value[$escape->at + 1] ?? '';
                if (
                    ($value[$escape->at] ?? '') === Marks::LBRACE && isset(Tables::BARE_DELIMITERS[$afterBrace])
                    && !in_array($escape->at + 1, $this->w->escapesOf($escape->node), true)
                ) {
                    // Escaping the brace exposes its mark as a bare opener at the same cap.
                    $this->bareMark($escape->node, $escape->at + 1, $afterBrace);
                }
                $openCount = count($this->open);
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
            if (
                $char === Atom::OPEN || ($char === Marks::LBRACE && $at + 1 < $length
                && str_contains(self::BRACED_MARKS, $value[$at + 1]))
            ) {
                $this->open[] = new Escape($text, $at);
            } elseif ($char === Atom::CLOSE || ($char === Marks::RBRACE && $at > 0 && str_contains(self::BRACED_MARKS, $value[$at - 1]))) {
                $this->closeLast($char === Atom::CLOSE ? Atom::OPEN : $value[$at - 1]);
            } elseif (
                isset(Tables::BARE_DELIMITERS[$char])
                && ($at === 0 || $value[$at - 1] !== Marks::LBRACE || isset($escaped[$at - 1]))
            ) {
                $this->bareMark($text, $at, $char);
            }
        }
    }

    private function bareMark(Node $text, int $at, string $mark): void
    {
        $value = $text->value ?? '';
        if (($value[$at - 1] ?? '') === $mark || ($value[$at + 1] ?? '') === $mark) {
            // A run of two or more bare marks is literal, not a series of openers.
            return;
        }
        $before = Chars::before($value, $at);
        $after = Chars::at($value, $at + 1);
        $opens = Marks::canOpen($before, $after);
        $closes = Marks::canClose($before, $after);
        if ($closes && $this->closeLast($mark, true)) {
            return;
        }
        if ($opens) {
            $this->open[] = new Escape($text, $at);
        }
    }

    private function closeLast(string $mark, bool $bare = false): bool
    {
        for ($k = count($this->open) - 1; $k >= 0; $k--) {
            $opener = $this->open[$k];
            $value = $opener->node->value ?? '';
            $isBracket = $value[$opener->at] === Atom::OPEN;
            if (
                $mark === Atom::OPEN ? $isBracket : ($bare
                ? $value[$opener->at] === $mark
                : $value[$opener->at] === Marks::LBRACE && ($value[$opener->at + 1] ?? '') === $mark)
            ) {
                // `array_splice()` reindexes the whole stack; the innermost opener, the usual one, pops in constant time.
                if ($k === count($this->open) - 1) {
                    array_pop($this->open);
                } else {
                    array_splice($this->open, $k, 1);
                }

                return true;
            }
        }

        return false;
    }
}
