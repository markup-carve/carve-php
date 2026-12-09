<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\NodeFinder;

/**
 * Counts string literals a node kind is compared with: `->type`, `->kind`, `['type']`, `['kind']` or a variable named
 * `$type`, `$kind`, `$...Type` or `$...Kind`, in `===`/`!==`/`==`/`!=`, match and switch arms, and `in_array()` lists.
 */
final class KindCompareCounter
{
    /**
     * @param \PhpParser\NodeFinder $finder
     * @param array<\PhpParser\Node> $nodes
     */
    public function count(NodeFinder $finder, array $nodes): int
    {
        $count = 0;
        foreach ($finder->find($nodes, fn (Node $node): bool => $this->candidate($node)) as $node) {
            $count += $this->literals($node);
        }

        return $count;
    }

    private function candidate(Node $node): bool
    {
        return $node instanceof Identical || $node instanceof NotIdentical
            || $node instanceof Equal || $node instanceof NotEqual
            || $node instanceof Match_ || $node instanceof Switch_ || $node instanceof FuncCall;
    }

    private function literals(Node $node): int
    {
        if ($node instanceof BinaryOp) {
            return ($node->left instanceof String_ && $this->isKind($node->right))
                || ($node->right instanceof String_ && $this->isKind($node->left)) ? 1 : 0;
        }
        if ($node instanceof Match_) {
            if (!$this->isKind($node->cond)) {
                return 0;
            }
            $count = 0;
            foreach ($node->arms as $arm) {
                $count += $this->strings($arm->conds ?? []);
            }

            return $count;
        }
        if ($node instanceof Switch_) {
            $conditions = [];
            foreach ($node->cases as $case) {
                $conditions[] = $case->cond;
            }

            return $this->isKind($node->cond) ? $this->strings($conditions) : 0;
        }

        return $node instanceof FuncCall ? $this->inArray($node) : 0;
    }

    private function inArray(FuncCall $call): int
    {
        if (!$call->name instanceof Name || strtolower($call->name->toString()) !== 'in_array') {
            return 0;
        }
        $args = $call->getRawArgs();
        $needle = $args[0] ?? null;
        $haystack = $args[1] ?? null;
        if (!$needle instanceof Arg || !$haystack instanceof Arg || !$haystack->value instanceof Array_) {
            return 0;
        }
        if (!$this->isKind($needle->value)) {
            return 0;
        }
        $values = [];
        foreach ($haystack->value->items as $item) {
            $values[] = $item->value;
        }

        return $this->strings($values);
    }

    /**
     * @param array<\PhpParser\Node\Expr|null> $expressions
     */
    private function strings(array $expressions): int
    {
        $count = 0;
        foreach ($expressions as $expression) {
            if ($expression instanceof String_) {
                $count++;
            }
        }

        return $count;
    }

    private function isKind(Expr $expression): bool
    {
        if ($expression instanceof PropertyFetch || $expression instanceof NullsafePropertyFetch) {
            return $expression->name instanceof Identifier && in_array($expression->name->toString(), ['type', 'kind'], true);
        }
        if ($expression instanceof ArrayDimFetch) {
            return $expression->dim instanceof String_ && in_array($expression->dim->value, ['type', 'kind'], true);
        }

        return $expression instanceof Variable && is_string($expression->name)
            && preg_match('~^(?:type|kind|\w+(?:Type|Kind))$~', $expression->name) === 1;
    }
}
