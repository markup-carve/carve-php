<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-146. A direct, unchanged paragraph text has the same byte offsets in the range trace and
 * the punctuation trace. Anything requiring alignment, wrapping or another spelling takes the full write.
 *
 * @internal
 */
final class LintTextRanges
{
    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    private array $placed = [];

    /**
     * @var array<string, int> Non-text inline children of paragraphs receiving a lint escape.
     */
    private array $structures = [];

    /**
     * @var array<int, int>
     */
    private array $starts = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     * @param array<int, true> $places
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    public function locate(WriterState $w, array $group, string $source, array $places): ?array
    {
        $candidate = $w->groupCandidate;
        if (($candidate['source'] ?? null) !== $source || !is_array($candidate['ranges'] ?? null)) {
            return null;
        }
        /** @var array<string, array{int, int}> $ranges */
        $ranges = $candidate['ranges'];
        $wanted = array_keys($places);
        rsort($wanted, SORT_NUMERIC);
        foreach ($group as $index => $node) {
            $this->visit($node, "/children/{$index}", $source, $ranges, $wanted);
        }
        if ($wanted !== []) {
            return null;
        }
        $found = [];
        foreach ($places as $at => $_) {
            $found[] = $this->placed[$at];
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param string $source
     * @param array<string, array{int, int}> $ranges
     * @param list<int> $wanted
     */
    private function visit(Node $node, string $path, string $source, array $ranges, array &$wanted): void
    {
        if ($node->kind !== NodeType::Paragraph) {
            foreach ($node->children() as $index => $child) {
                $this->visit($child, "{$path}/children/{$index}", $source, $ranges, $wanted);
            }

            return;
        }
        foreach ($node->children() as $index => $child) {
            $span = $ranges["{$path}/children/{$index}"] ?? null;
            if ($child->kind !== NodeType::Text || $span === null) {
                continue;
            }
            [$start, $end] = $span;
            if ($end <= $start || $child->value !== substr($source, $start, $end - $start)) {
                continue;
            }
            $this->starts[spl_object_id($child)] = $start;
            while ($wanted !== []) {
                $at = $wanted[array_key_last($wanted)];
                if ($at < $start || $at >= $end) {
                    break;
                }
                $this->structures[$path] ??= $this->structureCount($node);
                $this->placed[$at] = new Escape($child, $at - $start);
                array_pop($wanted);
            }
        }
    }

    /**
     * Joining adjacent texts cannot change the number of non-text children in an ordinary paragraph.
     * Reject a changed structure before fingerprinting the entire group. Equality still takes the full check.
     */
    public function changedStructure(Node $read): bool
    {
        foreach ($this->structures as $path => $count) {
            $node = $read;
            foreach (explode('/children/', substr($path, 10)) as $index) {
                $node = $node->children()[(int)$index] ?? null;
                if ($node === null) {
                    break;
                }
            }
            if ($node?->kind === NodeType::Paragraph && $this->structureCount($node) !== $count) {
                return true;
            }
        }

        return false;
    }

    private function structureCount(Node $paragraph): int
    {
        $count = 0;
        foreach ($paragraph->children() as $child) {
            if ($child->kind !== NodeType::Text) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param string $source
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     *
     * @return list<string>|null
     */
    public function insert(string $source, array $asked): ?array
    {
        $places = [];
        foreach ($asked as $escape) {
            $start = $this->starts[spl_object_id($escape->node)] ?? null;
            if ($start === null) {
                return null;
            }
            $at = $start + $escape->at;
            if (($at > 0 && $source[$at - 1] === '\\') || !str_contains('^*/{<:|~=_', $source[$at])) {
                return null;
            }
            $places[$at] = true;
        }
        ksort($places, SORT_NUMERIC);
        $repaired = '';
        $from = 0;
        foreach ($places as $at => $_) {
            $repaired .= substr($source, $from, $at - $from) . '\\';
            $from = $at;
        }

        return explode("\n", $repaired . substr($source, $from));
    }
}
