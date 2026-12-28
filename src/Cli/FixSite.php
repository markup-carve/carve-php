<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * Where a finding stands: its line and byte column. The key names a fixable finding across the attempts of a fix.
 *
 * @internal
 */
final readonly class FixSite
{
    public function __construct(public int $line, public int $column, public string $key = '')
    {
    }

    public function isAfter(self $other): bool
    {
        return [$this->line, $this->column] > [$other->line, $other->column];
    }
}
