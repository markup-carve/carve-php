<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * Chooses tick repairs around a source-backed link.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class LinkTickPlan
{
    private NodeRead $read;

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
        $this->read = new NodeRead();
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
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Link) {
                return $this->linkTextRun($node);
            }
            $nested = $this->linkOpeningRun($this->read->children($node));
            if ($nested > 0) {
                return $nested;
            }
        }

        return 0;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $link
     */
    private function linkTextRun(Node $link): int
    {
        $first = $this->read->childList($link)[0] ?? null;

        return $first instanceof ReadonlyText ? strspn($this->read->value($first), Atom::TICK) : 0;
    }

    /**
     * @param array<DecodedValue>|null $nodes
     */
    private function tickBeforeLink(?array $nodes): bool
    {
        foreach ($nodes ?? [] as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Link) {
                return false;
            }
            if ($node instanceof ReadonlyText && str_contains($this->read->value($node), Atom::TICK)) {
                return true;
            }
        }

        return false;
    }
}
