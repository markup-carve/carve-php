<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * A source with the constructs it gives that the tree does not hold.
 *
 * @internal
 */
final readonly class LiveReading
{
    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $live
     * @param int $missing How many constructs of the tree it does not give.
     * @param \MarkupCarve\Carve\Ast\Node\Document $read What the source reads as.
     */
    public function __construct(public string $source, public array $live, private int $missing, public Document $read)
    {
    }

    /**
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    public function activeConstructs(): array
    {
        return array_filter($this->live, static fn (LiveConstruct $construct): bool => $construct->isActive);
    }

    public function isSaferThan(self $other): bool
    {
        return $this->rank() < $other->rank();
    }

    public function hasMoreLiveThan(self $other): bool
    {
        return array_slice($this->rank(), 0, 2) > array_slice($other->rank(), 0, 2);
    }

    /**
     * @return array{int, int, int}
     */
    private function rank(): array
    {
        return [count($this->activeConstructs()), count($this->live), $this->missing];
    }
}
