<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use WeakMap;

/**
 * Read the Google Docs clipboard carrier and effective span styles before generic HTML mapping (C2-M-102).
 *
 * @internal
 */
final class GoogleDocsPaste
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, bool>
     */
    private WeakMap $normalOverrides;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, bool>
     */
    private WeakMap $normalStyleOverrides;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, bool>
     */
    private WeakMap $consumedSpans;

    private readonly PasteStyles $styles;

    public function __construct()
    {
        $this->normalOverrides = new WeakMap();
        $this->normalStyleOverrides = new WeakMap();
        $this->consumedSpans = new WeakMap();
        $this->styles = new PasteStyles();
    }

    public function apply(HtmlNode $root): void
    {
        $this->visit($root);
        $children = [];
        foreach ($root->children as $child) {
            array_push($children, ...$this->clean($child, false, false));
        }
        $this->replaceChildren($root, $children);
    }

    private function visit(HtmlNode $parent): void
    {
        $output = [];
        foreach ($parent->children as $child) {
            if (!$child->isElement()) {
                $output[] = $child;

                continue;
            }
            $this->visit($child);
            $id = $child->attr('id');
            if ($child->name === 'b' && $id !== null && str_starts_with($id, 'docs-internal-guid-')) {
                array_push($output, ...$child->children);
            } elseif ($child->name === 'span') {
                array_push($output, ...$this->span($child));
            } elseif ($child->name === 'strong' || $child->name === 'em') {
                $parts = $child->name === 'strong' ? $this->splitBold($child, false) : $this->splitItalic($child);
                if ($parts === null) {
                    $output[] = $child;
                } elseif ($child->attrs === []) {
                    array_push($output, ...$parts);
                } else {
                    $child->name = 'span';
                    $this->replaceChildren($child, $parts);
                    $output[] = $child;
                }
            } else {
                $output[] = $child;
            }
        }
        $this->replaceChildren($parent, $output);
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function span(HtmlNode $node): array
    {
        $weight = strtolower($this->styles->last($node, 'font-weight') ?? '');
        $fontStyle = strtolower($this->styles->last($node, 'font-style') ?? '');
        $italic = $fontStyle === 'italic';
        $bold = $weight === 'bold' || (ctype_digit($weight) && (int)$weight >= 600);
        $mappedWeight = $bold || $this->normalWeight($weight);
        $mappedStyle = $italic || $fontStyle === 'normal';
        if ($mappedWeight || $mappedStyle) {
            $this->consumedSpans[$node] = true;
        }
        if ($this->normalWeight($weight)) {
            $this->normalOverrides[$node] = true;
        }
        if (strtolower($this->styles->last($node, 'font-style') ?? '') === 'normal') {
            $this->normalStyleOverrides[$node] = true;
        }
        $this->styles->filter($node, static fn (string $key): bool => ($key === 'font-weight' && $mappedWeight)
            || ($key === 'font-style' && $mappedStyle));
        if (!$bold && !$italic) {
            return [$node];
        }
        $parts = $bold ? $this->splitBold($node, $italic) : $this->splitItalic($node);
        if ($parts !== null) {
            if ($node->attrs === []) {
                return $parts;
            }
            $this->replaceChildren($node, $parts);

            return [$node];
        }
        $node->name = $bold ? 'strong' : 'em';
        if ($bold && $italic) {
            $inner = new HtmlNode(HtmlNode::ELEMENT, 'em');
            $this->replaceChildren($inner, $node->children);
            $this->replaceChildren($node, [$inner]);
        }

        return [$node];
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>|null
     */
    private function splitBold(HtmlNode $node, bool $italic): ?array
    {
        $segments = $this->childSegments($node);
        $hasNormal = false;
        foreach ($segments as $segment) {
            $hasNormal = $hasNormal || $segment['normalWeight'] || ($italic && $segment['normalStyle']);
        }
        if (!$hasNormal) {
            return null;
        }
        $output = [];
        $pending = [];
        foreach ($segments as $segment) {
            $child = $segment['node'];
            $normalWeight = $segment['normalWeight'];
            $normalStyle = $italic && $segment['normalStyle'];
            if (!$normalWeight && !$normalStyle) {
                $pending[] = $child;

                continue;
            }
            $this->flushBold($output, $pending, $italic);
            if ($normalWeight) {
                $this->consumeNormalWeight($child);
            }
            if ($normalStyle) {
                $this->consumeNormalStyle($child);
            }
            $normal = $child->name === 'span' && $child->attrs === [] ? $child->children : [$child];
            array_push($output, ...$this->wrapStyles($normal, !$normalWeight, $italic && !$normalStyle));
        }
        $this->flushBold($output, $pending, $italic);

        return $output;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $output
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $pending
     * @param bool $italic
     */
    private function flushBold(array &$output, array &$pending, bool $italic): void
    {
        if ($pending === []) {
            return;
        }
        $output[] = $this->element('strong', $italic ? [$this->element('em', $pending)] : $pending);
        $pending = [];
    }

    private function consumeNormalWeight(HtmlNode $node): void
    {
        if (isset($this->normalOverrides[$node])) {
            $this->styles->filter($node, static fn (string $key): bool => $key === 'font-weight');

            return;
        }
        foreach ($node->children as $child) {
            if ($child->isElement()) {
                $this->consumeNormalWeight($child);
            }
        }
        if ($node->name !== 'span') {
            $children = [];
            foreach ($node->children as $child) {
                if ($child->name === 'span' && $child->attrs === []) {
                    array_push($children, ...$child->children);
                } else {
                    $children[] = $child;
                }
            }
            $this->replaceChildren($node, $children);
        }
    }

    /**
     * Split italic text at normal-style descendants.
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>|null
     */
    private function splitItalic(HtmlNode $node): ?array
    {
        $segments = $this->childSegments($node);
        $hasNormal = false;
        foreach ($segments as $segment) {
            $hasNormal = $hasNormal || $segment['normalStyle'];
        }
        if (!$hasNormal) {
            return null;
        }
        $output = [];
        $pending = [];
        foreach ($segments as $segment) {
            $child = $segment['node'];
            if (!$segment['normalStyle']) {
                $pending[] = $child;

                continue;
            }
            $this->flushItalic($output, $pending);
            $this->consumeNormalStyle($child);
            array_push($output, ...($child->name === 'span' && $child->attrs === [] ? $child->children : [$child]));
        }
        $this->flushItalic($output, $pending);

        return $output;
    }

    /**
     * @return array<array{node: \MarkupCarve\Carve\Import\HtmlNode, normalWeight: bool, normalStyle: bool}>
     */
    private function childSegments(HtmlNode $node): array
    {
        $segments = [];
        foreach ($node->children as $child) {
            array_push($segments, ...$this->segments($child));
        }

        return $segments;
    }

    /**
     * @return array<array{node: \MarkupCarve\Carve\Import\HtmlNode, normalWeight: bool, normalStyle: bool}>
     */
    private function segments(HtmlNode $node): array
    {
        $normalWeight = isset($this->normalOverrides[$node]);
        $normalStyle = isset($this->normalStyleOverrides[$node]);
        if (!$node->isElement() || $normalWeight || $normalStyle) {
            return [['node' => $node, 'normalWeight' => $normalWeight, 'normalStyle' => $normalStyle]];
        }
        $children = $this->childSegments($node);
        $hasOverride = false;
        foreach ($children as $child) {
            $hasOverride = $hasOverride || $child['normalWeight'] || $child['normalStyle'];
        }
        if (!$hasOverride) {
            return [['node' => $node, 'normalWeight' => false, 'normalStyle' => false]];
        }
        $groups = [];
        foreach ($children as $child) {
            $last = array_key_last($groups);
            if (
                $last !== null && $groups[$last][0]['normalWeight'] === $child['normalWeight']
                && $groups[$last][0]['normalStyle'] === $child['normalStyle']
            ) {
                $groups[$last][] = $child;
            } else {
                $groups[] = [$child];
            }
        }
        $out = [];
        foreach ($groups as $group) {
            $copy = clone $node;
            $contents = [];
            foreach ($group as $child) {
                $contents[] = $child['node'];
            }
            $this->replaceChildren($copy, $contents);
            $out[] = [

                'node' => $copy,
                'normalWeight' => $group[0]['normalWeight'],
                'normalStyle' => $group[0]['normalStyle'],
            ];
        }

        return $out;
    }

    private function consumeNormalStyle(HtmlNode $node): void
    {
        if (isset($this->normalStyleOverrides[$node])) {
            $this->styles->filter($node, static fn (string $key): bool => $key === 'font-style');

            return;
        }
        foreach ($node->children as $child) {
            if ($child->isElement()) {
                $this->consumeNormalStyle($child);
            }
        }
        if ($node->name !== 'span') {
            $children = [];
            foreach ($node->children as $child) {
                if ($child->name === 'span' && $child->attrs === []) {
                    array_push($children, ...$child->children);
                } else {
                    $children[] = $child;
                }
            }
            $this->replaceChildren($node, $children);
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $output
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $pending
     */
    private function flushItalic(array &$output, array &$pending): void
    {
        if ($pending !== []) {
            $output[] = $this->element('em', $pending);
            $pending = [];
        }
    }

    /**
     * Wrap one effective-style run without duplicating an existing direct mark.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     * @param bool $italic
     * @param bool $bold
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function wrapStyles(array $children, bool $bold, bool $italic): array
    {
        if ($children === []) {
            return [];
        }
        $inner = $italic && !(count($children) === 1 && $children[0]->name === 'em')
            ? [$this->element('em', $children)] : $children;
        if ($bold && !(count($inner) === 1 && $inner[0]->name === 'strong')) {
            return [$this->element('strong', $inner)];
        }

        return $inner;
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function clean(HtmlNode $node, bool $bold, bool $italic): array
    {
        if (!$node->isElement()) {
            return [$node];
        }
        $isBold = $node->name === 'strong';
        $isItalic = $node->name === 'em';
        $children = [];
        foreach ($node->children as $child) {
            array_push($children, ...$this->clean($child, $bold || $isBold, $italic || $isItalic));
        }
        if (
            $node->attrs === [] && (($isBold && $bold) || ($isItalic && $italic)
            || ($node->name === 'span' && isset($this->consumedSpans[$node])))
        ) {
            return $children;
        }
        $this->replaceChildren($node, $children);

        return [$node];
    }

    private function normalWeight(string $weight): bool
    {
        return $weight === 'normal' || ($weight !== '' && ctype_digit($weight) && (int)$weight < 600);
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    private function replaceChildren(HtmlNode $parent, array $children): void
    {
        $parent->children = $children;
        foreach ($children as $child) {
            $child->parent = $parent;
        }
    }

    /**
     * @param string $name
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    private function element(string $name, array $children): HtmlNode
    {
        $node = new HtmlNode(HtmlNode::ELEMENT, $name);
        $this->replaceChildren($node, $children);

        return $node;
    }
}
