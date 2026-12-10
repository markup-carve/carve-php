<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-125 row five in the C2-W-088 Stage B candidate: closers and brackets that a reported construct or a bulk escape
 * exposes, a port of carve-js write-check-stageb.ts `repairBracketContent` to `repairedBracketBelow`.
 *
 * @internal
 */
trait CompareStageB
{
    /**
     * @var array<string, true> The leaf blocks, whose inline content the bare parse reports constructs in.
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
     * Applies table case five where a reported construct or a prior repair exposes bracket content.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     */
    public function repairBracketContent(array $roots): void
    {
        if ($this->c->constructs === [] && $this->c->escapes === []) {
            return;
        }
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            if (isset(self::BRACKETED[$node->type])) {
                $this->escapeLoneClosers($node);
                $this->escapeUnclosedBrackets($node);
            }
            array_push($pending, ...$node->children());
        }
    }

    /**
     * C2-W-088 applies row five to the nodes the bulk escapes change: an opener escape from `since` on can free the
     * owner's closer it paired with, which then ends the owner early.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     * @param int $since
     */
    public function repairExposedOwnerClosers(array $roots, int $since): void
    {
        $added = [];
        foreach (array_slice($this->c->escapes, $since) as $escape) {
            if ((($escape->node->value ?? '')[$escape->at] ?? '') === '{') {
                $added[spl_object_id($escape->node)][$escape->at] = true;
            }
        }
        if ($added === []) {
            return;
        }
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            $mark = self::CLOSING_MARKS[$node->type] ?? null;
            foreach ($node->children() as $child) {
                if ($child->kind !== NodeType::Text) {
                    $pending[] = $child;
                } elseif ($mark !== null && $mark !== ']' && isset($added[spl_object_id($child)])) {
                    $this->escapeFreedClosers($child, $mark, $added[spl_object_id($child)]);
                }
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param string $mark
     * @param array<int, true> $added
     */
    private function escapeFreedClosers(Node $text, string $mark, array $added): void
    {
        $before = array_flip($this->ownerClosers(
            $text->value ?? '',
            $mark,
            fn (int $at): bool => $this->isEscaped($text, $at) && !isset($added[$at]),
        ));
        foreach ($this->ownerClosers($text->value ?? '', $mark, fn (int $at): bool => $this->isEscaped($text, $at)) as $at) {
            if (!isset($before[$at]) && $this->escapeAt($text, $at)) {
                Check::add($this->c->closers, $this->c->last());
            }
        }
    }

    /**
     * The bare `mark}` closers in `value` that no bare `{mark` opener before them takes.
     *
     * @param string $value
     * @param string $mark
     * @param \Closure(int): bool $escaped
     *
     * @return list<int>
     */
    private function ownerClosers(string $value, string $mark, Closure $escaped): array
    {
        $closers = [];
        $depth = 0;
        for ($at = 0, $n = strlen($value); $at + 1 < $n; $at++) {
            if ($value[$at] === '{' && $value[$at + 1] === $mark && !$escaped($at)) {
                $depth++;
                $at++;
            } elseif ($value[$at] === $mark && $value[$at + 1] === '}' && !$escaped($at)) {
                if ($depth > 0) {
                    $depth--;
                } else {
                    $closers[] = $at;
                }
                $at++;
            }
        }

        return $closers;
    }

    /**
     * Table case five: an inner node can expose the braced closer of its paired owner.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     */
    public function repairNestedClosers(array $roots): void
    {
        if ($this->c->escapes === []) {
            return;
        }
        $pending = [];
        foreach ($roots as $root) {
            $pending[] = [$root, []];
        }
        while (($task = array_pop($pending)) !== null) {
            [$node, $marks] = $task;
            if ($node->kind === NodeType::Text) {
                $this->repairTextClosers($node, $marks);

                continue;
            }
            $mark = self::CLOSING_MARKS[$node->type] ?? null;
            $nested = $mark !== null && !in_array($mark, $marks, true) ? [...$marks, $mark] : $marks;
            foreach (array_reverse($node->children()) as $child) {
                $pending[] = [$child, $child->kind === NodeType::Text ? $marks : $nested];
            }
        }
    }

    /**
     * Escapes each inherited braced closer that text inside another node would end early.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param list<string> $marks
     */
    private function repairTextClosers(Node $text, array $marks): void
    {
        $value = $text->value ?? '';
        foreach ($marks as $mark) {
            for ($at = strpos($value, $mark . '}'); $at !== false; $at = strpos($value, $mark . '}', $at + 1)) {
                if ($this->escapeAt($text, $at)) {
                    Check::add($this->c->closers, $this->c->last());
                }
            }
        }
    }

    /**
     * A bracket repair inside a pair may restore its bare spelling before a form change is needed.
     */
    public function repairedBracketBelow(Node $root): bool
    {
        $brackets = [];
        foreach ($this->c->escapes as $escape) {
            if ((($escape->node->value ?? '')[$escape->at] ?? '') === '[') {
                $brackets[spl_object_id($escape->node)] = true;
            }
        }
        if ($brackets === []) {
            return false;
        }
        $pending = $root->children();
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text && isset($brackets[spl_object_id($node)])) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * C2-W-125 case one in Stage B: a brace behind the mismatch takes the repair where it keeps its owner from forming.
     */
    private function caseOneBraceAt(Node $owner, Node $text, int $at): int
    {
        return $this->c->stageB && isset(self::CLOSING_MARKS[$owner->type]) && (($text->value ?? '')[$at + 1] ?? '') === '{'
            ? $at + 1
            : $at;
    }

    /**
     * A case-one brace in the node before this text has already repaired the same closer overlap.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     * @param int $at
     */
    private function earlierBraceRepair(array $es, int $i, int $at): bool
    {
        $before = $es[$i - 1] ?? null;
        $current = $es[$i] ?? null;
        if ($at !== 0 || $before === null || $current === null || !self::startsWithCloser($before, $current)) {
            return false;
        }
        $inside = [];
        foreach (self::textsBelow($before) as $text) {
            $inside[spl_object_id($text)] = true;
        }
        foreach ($this->c->escapes as $escape) {
            if (isset($inside[spl_object_id($escape->node)]) && (($escape->node->value ?? '')[$escape->at] ?? '') === '{') {
                return true;
            }
        }

        return false;
    }
}
