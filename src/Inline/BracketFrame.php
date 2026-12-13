<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A bracket opener after it leaves the packed scan stack.
 *
 * @internal
 */
final readonly class BracketFrame
{
    public int $kind;

    public int $tokenIndex;

    public int $start;

    public int $contentStart;

    public string $name;

    /**
     * @var array<array{string, int, int, int}>
     */
    public array $capDelims;

    /**
     * @var array<string, int>
     */
    public array $capPoison;

    /**
     * @param array{int, int, int, int, string, array<array{string, int, int, int}>, array<string, int>} $packed
     */
    public function __construct(array $packed)
    {
        [$this->kind, $this->tokenIndex, $this->start, $this->contentStart, $this->name, $this->capDelims, $this->capPoison] = $packed;
    }
}
