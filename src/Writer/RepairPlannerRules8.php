<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait RepairPlannerRules8
{
    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array<mixed> $read
     * @param string $path
     * @param int $end
     * @param int $first
     * @param string $closer
     *
     * @return array<array{string, int}>
     */
    private function probeOpeners(array $candidate, array $read, string $path, int $end, int $first, string $closer): array
    {
        $found = [];
        $pending = [$read];
        while ($pending !== []) {
            $item = array_pop($pending);
            if (!is_array($item)) {
                continue;
            }
            foreach ($this->nodeRead->childList($item) as $child) {
                $pending[] = $child;
            }
            $opener = $this->probeOpener($candidate, $item, $path, $end, $first, $closer);
            if ($opener !== null) {
                [$start, $owned] = $opener;
                $found[$start] = $owned;
            }
        }
        ksort($found);

        return array_slice(array_values($found), 0, 32);
    }

    /**
     * Each probed node's span in the candidate and the end of a probe across its closer: the node, its closer and at
     * most MAX_ACROSS inlines behind it. By path.
     *
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges?: array<string, array{int, int}>
     * } $candidate
     * @param array<int, array{0: string}> $moved
     *
     * @return array<string, array{array{int, int}, int}>
     */
    private static function acrossSpans(array $candidate, array $moved): array
    {
        $packed = [];
        $siblings = [];
        foreach ($moved as [$path]) {
            $cut = (int)strrpos($path, '/');
            $parent = substr($path, 0, $cut) . '/';
            // Digits cannot be part of a `/children/`, so a packed path takes them as they are.
            $form = RepairTrace::packPath($parent);
            $packed[$path] = RepairTrace::packPath($path);
            $siblings[$path] = [];
            for ($index = (int)substr($path, $cut + 1), $k = $index + self::MAX_ACROSS; $k >= $index; $k--) {
                $packed[$parent . $k] = $siblings[$path][] = $form . $k;
            }
        }
        $spans = [];
        foreach ($candidate['ranges'] ?? [] as $rangePath => $range) {
            if (isset($packed[$rangePath])) {
                $spans[$packed[$rangePath]] = $range;
            }
        }
        $wanted = array_flip($packed);
        foreach ($candidate['nodes'] as [$nodePath, , $start, $end]) {
            if (isset($wanted[$nodePath])) {
                $spans[$nodePath] = [$start, $end];
            }
        }
        $across = [];
        foreach ($siblings as $path => $forms) {
            $end = strlen($candidate['source']);
            foreach ($forms as $form) {
                if (isset($spans[$form])) {
                    $end = $spans[$form][1];

                    break;
                }
            }
            $across[$path] = [$spans[$packed[$path]] ?? [0, -1], $end];
        }

        return $across;
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param int $end
     * @param string $path
     *
     * @return array{
     *     array{
     *         source: string,
     *         text: array<int, int>,
     *         paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>
     *     },
     *     int
     * }
     */
    private function probeCandidate(array $candidate, string $path, int $end): array
    {
        $probeEscapes = $this->escapes;
        $changed = false;
        foreach ($this->trialEscapes as $owner => $offsets) {
            if (!str_starts_with($owner, $path . '/')) {
                continue;
            }
            foreach ($offsets as $at => $_) {
                unset($probeEscapes[$owner][$at]);
                $changed = true;
            }
        }
        if ($changed) {
            $candidate = $this->writer->bareCandidate($this->tree, $this->layout, $this->options, $probeEscapes);
            $packed = RepairTrace::packPath($path);
            foreach ($candidate['nodes'] as [$nodePath, , , $nodeEnd]) {
                if ($nodePath === $packed) {
                    $end = $nodeEnd;

                    break;
                }
            }
        }

        return [$candidate, $end];
    }

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $item
     * @param string $closer
     * @param int $first
     * @param int $end
     * @param string $path
     *
     * @return array{int, array{string, int}}|null
     */
    private function probeOpener(array $candidate, Node|array $item, string $path, int $end, int $first, string $closer): ?array
    {
        $pos = $this->nodeRead->offsets($item);
        if ($pos === null) {
            return null;
        }
        [$startOffset, $endOffset] = $pos;
        $start = $startOffset + $first - 2;
        $finish = $endOffset + $first - 2;
        $owned = RepairTrace::owner($candidate, $start);
        if (
            $owned === null || !str_starts_with($owned[0], $path . '/') || $start >= $end || $finish <= $end
            || !str_contains('[`<{$:', $candidate['source'][$start])
            || $candidate['source'][$start] === $closer || isset($this->escapes[$owned[0]][$owned[1]])
        ) {
            return null;
        }

        return [$start, $owned];
    }

    private function trialChangesTree(string $path, int $offset): bool
    {
        $rank = $this->textOrder[$path] ?? -1;
        $left = [];
        foreach ($this->escapes as $owner => $offsets) {
            $order = $this->textOrder[$owner] ?? -1;
            foreach ($offsets as $at => $_) {
                if ($order < $rank || ($owner === $path && $at < $offset)) {
                    $left[$owner][$at] = true;
                }
            }
        }
        $without = $this->sourceTree($left);
        if ($without === null) {
            return false;
        }
        $left[$path][$offset] = true;
        $with = $this->sourceTree($left);

        return $with !== null && $without !== $with;
    }

    /**
     * The fingerprint of the tree the source written with these escapes reads back as.
     *
     * @param array<string, array<int, true>> $escapes
     *
     * @return string|null
     */
    private function sourceTree(array $escapes): ?string
    {
        // The source of the round's own escapes is the round's candidate, read already; it is charged all the same.
        if ($this->roundPrint !== null && $this->roundPrint[0] === $escapes) {
            return $this->charge($this->roundPrint[1]) ? $this->roundPrint[2] : null;
        }
        $source = $this->writer->bareCandidate($this->tree, $this->layout, $this->options, $escapes, false)['source'];
        if (!$this->charge($source)) {
            return null;
        }
        $options = $this->parseOptions();
        $compare = $this->writer->compare;

        return $this->writer->plan->read(
            'print',
            [$source, $options],
            static fn (): string => $compare->print($compare->unpositioned($source, $options)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseOptions(): array
    {
        return isset($this->options['extensions']) ? ['extensions' => $this->options['extensions']] : [];
    }

    /**
     * `textOrder()` with `leafOfTree()` of each text, found in the same walk: a lookup per text costs a deep tree its
     * depth squared.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $node
     * @param string $path
     * @param string $leaf The leaf block `$node` stands in, or its own path where it is no inline container.
     * @param array<string, int> $order
     * @param array<string, string> $leaves
     */
    private static function textLeaves(
        NodeRead $nodeRead,
        array $node,
        string $path,
        string $leaf,
        array &$order,
        array &$leaves,
    ): void {
        $type = $nodeRead->kind($node);
        if ($type === NodeType::Text) {
            $order[$path] = count($order);
            $leaves[$path] = $leaf;
        }
        $inner = $type instanceof NodeType && in_array($type->value, self::INLINE_CONTAINERS, true) ? $leaf : $path;
        foreach ($nodeRead->childList($node) as $index => $child) {
            if (is_array($child)) {
                self::textLeaves($nodeRead, $child, $path . '/children/' . $index, $inner, $order, $leaves);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $node
     * @param string $path
     * @param array<string, int> $order
     */
    private static function textOrder(NodeRead $nodeRead, array $node, string $path, array &$order): void
    {
        if ($nodeRead->is($node, NodeType::Text)) {
            $order[$path] = count($order);
        }
        foreach ($nodeRead->childList($node) as $index => $child) {
            if (is_array($child)) {
                self::textOrder($nodeRead, $child, $path . '/children/' . $index, $order);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $expected
     * @param array<mixed>|null $actual
     * @param string $path
     * @param array<string, array<int, true>> $differences
     */
    private static function textDifferences(
        NodeRead $nodeRead,
        array $expected,
        ?array $actual,
        string $path,
        array &$differences,
    ): void {
        if ($nodeRead->is($expected, NodeType::Text)) {
            $at = self::firstTextDifference($nodeRead, $expected, $actual);
            if ($at !== null) {
                $differences[$path][$at] = true;
            }

            return;
        }
        if ($actual === null || $nodeRead->kind($expected) !== $nodeRead->kind($actual)) {
            return;
        }
        $actualChildren = $nodeRead->childList($actual);
        foreach ($nodeRead->childList($expected) as $index => $child) {
            if (is_array($child)) {
                $other = $actualChildren[$index] ?? null;
                self::textDifferences($nodeRead, $child, is_array($other) ? $other : null, $path . '/children/' . $index, $differences);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $expected
     * @param array<mixed>|null $actual
     */
    private static function firstTextDifference(NodeRead $nodeRead, Node|array $expected, ?array $actual): ?int
    {
        $value = $nodeRead->value($expected);
        $other = $nodeRead->is($actual, NodeType::Text) ? $nodeRead->value($actual) : '';
        $at = 0;
        $end = min(strlen($value), strlen($other));
        while ($at < $end && $value[$at] === $other[$at]) {
            $at++;
        }

        return $at < strlen($value) && Text::isPunct($value[$at]) ? $at : null;
    }
}
