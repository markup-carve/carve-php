<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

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
            if ((($escape->node->value ?? '')[$escape->at] ?? '') === Marks::LBRACE) {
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
                } elseif ($mark !== null && $mark !== Atom::CLOSE && isset($added[spl_object_id($child)])) {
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
            if ($value[$at] === Marks::LBRACE && $value[$at + 1] === $mark && !$escaped($at)) {
                $depth++;
                $at++;
            } elseif ($value[$at] === $mark && $value[$at + 1] === Marks::RBRACE && !$escaped($at)) {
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
            for ($at = strpos($value, $mark . Marks::RBRACE); $at !== false; $at = strpos($value, $mark . Marks::RBRACE, $at + 1)) {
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
            if ((($escape->node->value ?? '')[$escape->at] ?? '') === Atom::OPEN) {
                $brackets[spl_object_id($escape->node)] = true;
            }
        }

        return $brackets !== [] && $this->holdsTextOf($root, $brackets);
    }

    /**
     * C2-W-125: an escape at a line start inside a pair repairs that pair before a form change is needed.
     */
    public function repairedLineBelow(Node $root): bool
    {
        $lines = [];
        foreach ($this->c->escapes as $escape) {
            $id = spl_object_id($escape->node);
            if (isset($this->c->lineEscapes[$id][$escape->at])) {
                $lines[$id] = true;
            }
        }

        return $lines !== [] && $this->holdsTextOf($root, $lines);
    }

    /**
     * Whether one of the texts below `$root` is in `$texts`, by object id.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $root
     * @param array<int, true> $texts
     */
    private function holdsTextOf(Node $root, array $texts): bool
    {
        $pending = $root->children();
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text && isset($texts[spl_object_id($node)])) {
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
        return $this->c->stageB && isset(self::CLOSING_MARKS[$owner->type]) && (($text->value ?? '')[$at + 1] ?? '') === Marks::LBRACE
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
            if (isset($inside[spl_object_id($escape->node)]) && (($escape->node->value ?? '')[$escape->at] ?? '') === Marks::LBRACE) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-088: a literal attribute line the parse consumed as attributes of the paragraph `a` is a reported block
     * opener. Returns the number of leading children of `e` those lines span, which the comparison skips.
     */
    private function reportConsumedAttributeLine(Node $e, Node $a): int
    {
        if (
            $e->kind !== NodeType::Paragraph || $a->kind !== NodeType::Paragraph
            || $e->field('attrs') !== null || $a->field('attrs') === null
        ) {
            return 0;
        }
        $children = $e->children();
        $first = $children[0] ?? null;
        if (
            $first?->kind !== NodeType::Text || ($children[1] ?? null)?->kind !== NodeType::SoftBreak
            || !self::isAttributeLine($first->value ?? '')
        ) {
            return $this->escapeAttributeLines($e, $a);
        }
        $this->escapeLineStart($children, 0, $e);

        return self::consumedAttributePrefix($children);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    private static function consumedAttributePrefix(array $children): int
    {
        $from = 2;
        while (
            ($children[$from] ?? null)?->kind === NodeType::Text && ($children[$from + 1] ?? null)?->kind === NodeType::SoftBreak
            && self::isAttributeLine($children[$from]->value ?? '')
        ) {
            $from += 2;
        }

        return $from;
    }

    /**
     * C2-W-088, C2-W-125: the bare parse read the leading lines of paragraph `e`, the first holding an inline node, as
     * attribute lines of `a`. A line holding a node takes the row-one backslash on its line-start brace, which gives no
     * kind; the first line of plain text reports its line kind `{`. Returns the number of children those lines span.
     */
    private function escapeAttributeLines(Node $e, Node $a): int
    {
        $lines = $this->c->stageB ? self::attributeLineCount($a) : 0;
        if ($lines <= 0) {
            return 0;
        }
        $children = $e->children();
        $start = 0;
        $kind = false;
        $count = count($children);
        for ($at = 0, $line = 0; $at < $count && $line < $lines; $at++) {
            if (!$children[$at]->isBreak()) {
                continue;
            }
            $first = $children[$start];
            if ($first->kind !== NodeType::Text || !$this->isWrittenBraceLine($first, array_slice($children, $start, $at - $start))) {
                return 0;
            }
            if ($at === $start + 1 && !$kind) {
                $this->reportBraceLine($children, $start, $e);
                $kind = true;
            } else {
                $this->escapeAt($first, 0);
            }
            $start = $at + 1;
            $line++;
        }

        return $start;
    }

    /**
     * The lines above the first inline of the parsed paragraph `a`, which its attribute lines fill.
     */
    private static function attributeLineCount(Node $a): int
    {
        $first = ($a->children()[0] ?? null)?->line;

        return $first === null || $a->line === null ? 0 : $first - $a->line;
    }

    /**
     * Whether the line `line`, led by the text `first`, is written as an attribute line.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $first
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $line
     */
    private function isWrittenBraceLine(Node $first, array $line): bool
    {
        $text = rtrim($this->c->w->spell->inlines($this->c->w, $line, $this->c->flags), " \t");

        return str_starts_with($first->value ?? '', Marks::LBRACE) && self::isAttributeLine($text);
    }

    /**
     * The brace line at `nodes[from]` reports its line kind `{`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    private function reportBraceLine(array $nodes, int $from, Node $owner): void
    {
        $this->escapeLineStart($nodes, $from, $owner);
        $last = $this->c->escapes === [] ? null : $this->c->last();
        if ($last !== null && $last->node === $nodes[$from]) {
            Check::add($this->c->constructs, $last);
        }
    }

    private static function isAttributeLine(string $text): bool
    {
        return LineShapes::attributeLine($text, 0, strlen($text), new Attrs());
    }
}
