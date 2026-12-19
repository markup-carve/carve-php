<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * The kinds of the Stage B kind rescue (C2-W-088), a port of carve-js write-kinds.ts `constructKinds`,
 * `escapeReportedKinds` and `dropTextBraceRepairs`.
 *
 * @phpstan-import-type BraceContext from \MarkupCarve\Carve\Writer\Check\Kinds
 *
 * @internal
 */
trait KindsRules3
{
    /**
     * The kinds of the constructs the check reports, for the kind rescue. A braced comment takes its mark from the parse
     * that reported it, so this runs while that parse is the writer's current one. The rescue gives no line kind.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\ReportedKind>
     */
    public function constructKinds(array $group): array
    {
        $openers = array_values($this->c->constructs);
        if ($openers === []) {
            return [];
        }
        $anyBrace = false;
        foreach ($openers as $escape) {
            $anyBrace = $anyBrace || (($escape->node->value ?? '')[$escape->at] ?? '') === Marks::LBRACE;
        }
        $braces = $anyBrace ? $this->braceContext($group, null) : null;
        $owners = $this->groupKindBlocks($group);
        $kinds = [];
        foreach ($openers as $escape) {
            $block = $owners[spl_object_id($escape->node)] ?? null;
            if ($block === null) {
                continue;
            }
            $index = $block->places[spl_object_id($escape->node)] ?? -1;
            $inline = self::commentKind($braces, $escape->node, $escape->at) ?? self::kindKey($block, $index, $escape->at, false);
            $line = $escape->at === 0 && ($block->leaves[$index]->lineStart ?? false) && $inline === Marks::LBRACE;
            $kinds[] = new ReportedKind($block, $line ? self::kindKey($block, $index, $escape->at, true) : $inline);
        }

        return $kinds;
    }

    /**
     * C2-W-088, kind rescue: escapes every potential opener of each of the kinds, once per block and kind.
     *
     * @param list<list<\MarkupCarve\Carve\Writer\Check\ReportedKind>> $reported
     */
    public function escapeReportedKinds(array $reported): void
    {
        $done = [];
        $kinds = [];
        foreach ($reported as $list) {
            foreach ($list as $kind) {
                $id = spl_object_id($kind->block);
                if (isset($done[$id][$kind->key])) {
                    continue;
                }
                $done[$id][$kind->key] = true;
                $kinds[] = [$kind->block, $kind->key];
            }
        }
        $this->addKinds($kinds);
    }

    /**
     * Drops proposed brace repairs that the parse still holds as literal text.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function dropTextBraceRepairs(array $group): void
    {
        $c = $this->c;
        $any = false;
        foreach ($c->escapes as $escape) {
            $any = $any || ($this->unclaimedBraceLine($escape) && !Check::has($c->constructs, $escape));
        }
        if (!$any) {
            return;
        }
        $context = $this->braceContext($group, null);
        $c->escapes = array_values(array_filter(
            $c->escapes,
            fn (Escape $escape): bool => Check::has($c->constructs, $escape) || !$this->unclaimedBraceLine($escape)
                || !$this->readAsSameText($context, $escape->node),
        ));
    }

    /**
     * A line-start brace of text that the comparison proposed to escape.
     */
    private function unclaimedBraceLine(Escape $escape): bool
    {
        return $escape->at === 0 && str_starts_with($escape->node->value ?? '', Marks::LBRACE)
            && isset($this->c->lineEscapes[spl_object_id($escape->node)][0]);
    }

    /**
     * The parse holds the leaf as one text node of exactly its written span, so nothing beside it changed how it reads.
     *
     * @phpstan-param BraceContext|null $context
     *
     * @param array<string, array<int, array{int, int}|array{int, array<int, int>}|true>>|null $context
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     */
    private function readAsSameText(?array $context, Node $text): bool
    {
        $located = $context['starts'][spl_object_id($text)] ?? null;
        if ($context === null || $located === null) {
            return false;
        }
        [$from, $escapes] = $located;
        $ranges = $context['ranges'];
        $low = 0;
        $high = count($ranges);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($ranges[$middle][0] <= $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $range = $ranges[$low - 1] ?? null;

        return $range !== null && $range[0] === $from && $range[1] === $from + strlen($text->value ?? '') + count($escapes);
    }
}
