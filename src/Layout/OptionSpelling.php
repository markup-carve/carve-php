<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use JsonSerializable;

/**
 * The authored spelling of each include option a directive wrote (C2-L-047), by option name (`lines`, `region`,
 * `rows`, `cols`, `shift`, `code`) in the order the directive wrote them.
 */
final readonly class OptionSpelling implements JsonSerializable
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
    public function jsonSerialize(): array
    {
        return $this->spellings;
    }
}
