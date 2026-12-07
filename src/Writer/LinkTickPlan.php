<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Chooses tick repairs around a source-backed link.
 *
 * @internal
 */
final class LinkTickPlan
{
    /**
     * @param \MarkupCarve\Carve\Writer\Context $context
     * @param string $flat
     * @param list<array{int, int}> $runs
     * @param array<int, array{string, int}> $owners
     */
    public function __construct(
        private readonly Context $context,
        private readonly string $flat,
        private readonly array $runs,
        private readonly array $owners,
    ) {
    }

    public function reportedOnly(): bool
    {
        if ($this->context->writerState?->authoredSource !== true) {
            return false;
        }
        $nodes = $this->context->leafNodes;
        $linkRun = $this->linkOpeningRun($nodes);
        if ($linkRun === 0) {
            return false;
        }
        if (!$this->tickBeforeLink($nodes)) {
            return $this->context->headingHost && $linkRun === 1;
        }

        $leadingRun = $this->runs[0][1] ?? 0;
        if ($linkRun > 1 && $leadingRun === $linkRun) {
            return true;
        }

        return $linkRun > 1 && $leadingRun === $linkRun + 1 && count($this->runs) === 3
            && $this->runs[2][1] === $linkRun;
    }

    public function lineEscape(): ?int
    {
        if (!$this->reportedOnly()) {
            return null;
        }
        [$start, $length] = $this->runs[0] ?? [-1, 0];
        if (
            $start < 0 || ($start > 0 && ($this->flat[$start - 1] ?? '') !== "\n")
            || $length < 3 || !isset($this->owners[$start + 1])
        ) {
            return null;
        }
        $linkRun = $this->linkOpeningRun($this->context->leafNodes);

        return $linkRun === $length - 1 && ($this->runs[1][1] ?? 0) === $linkRun ? $start + 1 : null;
    }

    /**
     * @param array<mixed>|null $nodes
     */
    private function linkOpeningRun(?array $nodes): int
    {
        foreach ($nodes ?? [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'link') {
                return $this->linkTextRun($node);
            }
            $children = $node['children'] ?? null;
            $nested = $this->linkOpeningRun(is_array($children) ? $children : null);
            if ($nested > 0) {
                return $nested;
            }
        }

        return 0;
    }

    /**
     * @param array<mixed> $link
     */
    private function linkTextRun(array $link): int
    {
        $children = $link['children'] ?? null;
        $first = is_array($children) ? $children[0] ?? null : null;
        $value = is_array($first) && ($first['type'] ?? null) === 'text' ? $first['value'] ?? '' : '';

        return is_string($value) ? strspn($value, '`') : 0;
    }

    /**
     * @param array<mixed>|null $nodes
     */
    private function tickBeforeLink(?array $nodes): bool
    {
        foreach ($nodes ?? [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'link') {
                return false;
            }
            $value = $node['value'] ?? null;
            if (($node['type'] ?? null) === 'text' && is_string($value) && str_contains($value, '`')) {
                return true;
            }
        }

        return false;
    }
}
