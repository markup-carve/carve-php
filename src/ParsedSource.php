<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use WeakReference;

/**
 * @internal Source owned only by the exact tree returned by the parser.
 */
final class ParsedSource
{
    /**
     * @var \WeakReference<\MarkupCarve\Carve\Node>|null
     */
    private ?WeakReference $owner;

    public function __construct(Node $owner, private ?string $source)
    {
        $this->owner = WeakReference::create($owner);
    }

    public function for(Node $node): ?string
    {
        return $this->owner?->get() === $node ? $this->source : null;
    }

    /**
     * @return array{}
     */
    public function __serialize(): array
    {
        return [];
    }

    /**
     * @param array{} $data
     */
    public function __unserialize(array $data): void
    {
        $this->owner = null;
        $this->source = null;
    }
}
