<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Chooses tick repairs around a source-backed link.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class LinkTickPlan
{
    /**
     * @param \MarkupCarve\Carve\Writer\Context $context
     * @param array<int, array{int, int}> $runs
     * @param array<int, array{string, int}> $owners
     */
    public function __construct(
        private readonly Context $context,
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
            $start < 0 || $length < 3 || !isset($this->owners[$start + 1])
        ) {
            return null;
        }
        $linkRun = $this->linkOpeningRun($this->context->leafNodes);

        return $linkRun === $length - 1 && ($this->runs[1][1] ?? 0) === $linkRun ? $start + 1 : null;
    }

    /**
     * @param array<DecodedValue>|null $nodes
     */
    private function linkOpeningRun(?array $nodes): int
    {
        foreach ($nodes ?? [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (Kinds::name($node) === 'link') {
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
     * @param array<DecodedValue> $link
     */
    private function linkTextRun(array $link): int
    {
        $children = $link['children'] ?? null;
        $first = is_array($children) ? $children[0] ?? null : null;
        $value = is_array($first) && Kinds::name($first) === 'text' ? $first['value'] ?? '' : '';

        return is_string($value) ? strspn($value, '`') : 0;
    }

    /**
     * @param array<DecodedValue>|null $nodes
     */
    private function tickBeforeLink(?array $nodes): bool
    {
        foreach ($nodes ?? [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (Kinds::name($node) === 'link') {
                return false;
            }
            $value = $node['value'] ?? null;
            if (Kinds::name($node) === 'text' && is_string($value) && str_contains($value, '`')) {
                return true;
            }
        }

        return false;
    }
}
