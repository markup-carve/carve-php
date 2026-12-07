<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * The authored spelling of each include option a directive wrote (C2-L-047), by option name (`lines`, `region`,
 * `rows`, `cols`, `shift`, `code`) in the order the directive wrote them.
 */
final readonly class OptionSpelling
{
    /**
     * @param array<string, string> $spellings
     */
    public function __construct(public array $spellings)
    {
    }

    public function of(string $option): ?string
    {
        return $this->spellings[$option] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->spellings;
    }
}
