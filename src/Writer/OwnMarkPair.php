<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * C2-W-125 case five: where the bare parse misses an emphasis or strong because a construct of another kind opens in
 * its content, the first bare mark of the pair's own kind in that content takes the backslash. The local plan escapes
 * the other kind but does not see the missed pair, so such a tree goes to the rounds.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class OwnMarkPair
{
    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * Whether the local write escaped a character of another kind in a text inside an emphasis or strong whose own
     * texts hold its mark. Only the ancestors of the escaped texts are read.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes The local write's escapes by text path.
     */
    public function atRisk(Node $tree, array $escapes): bool
    {
        foreach ($escapes as $path => $offsets) {
            $ancestors = [];
            $own = Marks::LBRACE . Marks::RBRACE;
            $node = $tree;
            foreach (explode('/', trim($path, '/')) as $step) {
                if ($node === null) {
                    break;
                }
                if ($node instanceof Node && isset(Marks::BARE[$node->type()->value])) {
                    $mark = Marks::BARE[$node->type()->value];
                    $ancestors[] = [$node, $mark];
                    $own .= $mark;
                }
                $node = $this->read->step($node, $step);
            }
            $value = $node instanceof Node ? $this->read->value($node) : '';
            if ($ancestors !== [] && $this->otherKind($value, $offsets, $own) && $this->holdsOwnMark($ancestors)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an escape in `$value` is of another kind than the braces and marks `$own` of the pairs around it.
     *
     * @param string $value
     * @param array<int, true> $offsets
     * @param string $own
     */
    private function otherKind(string $value, array $offsets, string $own): bool
    {
        foreach (array_keys($offsets) as $at) {
            if (isset($value[$at]) && !str_contains($own, $value[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{\MarkupCarve\Carve\Ast\Node, string}> $pairs
     */
    private function holdsOwnMark(array $pairs): bool
    {
        foreach ($pairs as [$pair, $mark]) {
            foreach ($this->read->childList($pair) as $child) {
                if ($child instanceof ReadonlyText && str_contains($this->read->value($child), $mark)) {
                    return true;
                }
            }
        }

        return false;
    }
}
