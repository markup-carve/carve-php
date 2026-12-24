<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * One index term: how it is shown (from its first use) and the ids of its uses.
 *
 * @internal
 */
final class IndexEntry
{
    /**
     * @var list<string>
     */
    public array $ids = [];

    private ?int $bytes = null;

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    public function __construct(public readonly array $display)
    {
    }

    /**
     * What the entry writes beside its text, read once for all indexes that show it.
     */
    public function bytes(IndexEntryCost $cost): int
    {
        return $this->bytes ??= $cost->of($this->display);
    }
}
