<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\Node;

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
            $own = '{}';
            $node = $tree;
            foreach (explode('/', trim($path, '/')) as $step) {
                if ($node === null) {
                    break;
                }
                if ($node instanceof Node && ($node instanceof Emphasis || $node instanceof Strong)) {
                    $ancestors[] = $node;
                    $own .= $this->mark($node);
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
     * @param list<\MarkupCarve\Carve\Ast\Node> $pairs
     */
    private function holdsOwnMark(array $pairs): bool
    {
        foreach ($pairs as $pair) {
            $mark = $this->mark($pair);
            foreach ($this->read->childList($pair) as $child) {
                if ($child instanceof ReadonlyText && str_contains($this->read->value($child), $mark)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $pair
     */
    private function mark(Node $pair): string
    {
        return $pair instanceof Strong ? '*' : '/';
    }
}
