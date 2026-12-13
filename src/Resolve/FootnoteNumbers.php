<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

/**
 * Assigns note numbers in first-use order, including inline notes in the same sequence.
 *
 * @internal
 */
final class FootnoteNumbers
{
    /**
     * @var array<int, int>
     */
    private array $byDefinition = [];

    private int $next = 1;

    /**
     * @return array{0: int, 1: bool} The number and whether this definition is newly used.
     */
    public function definition(int $identity): array
    {
        $number = $this->byDefinition[$identity] ?? null;
        if ($number !== null) {
            return [$number, false];
        }
        $number = $this->next++;
        $this->byDefinition[$identity] = $number;

        return [$number, true];
    }

    public function inline(): int
    {
        return $this->next++;
    }
}
