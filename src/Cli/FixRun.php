<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * The passes of one fix attempt: the source they leave, what it still reports, and the edits that led there.
 *
 * @internal
 */
final readonly class FixRun
{
    /**
     * @param \MarkupCarve\Carve\Cli\FixFindings $findings
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $applied
     * @param bool $withheld An edit was left out, so another attempt from the new source can find more.
     */
    public function __construct(public FixFindings $findings, public array $applied, public bool $withheld = false)
    {
    }

    /**
     * @return array<string, int> Applied edits by diagnostic code.
     */
    public function counts(): array
    {
        return array_count_values(array_filter(
            array_map(static fn (FixEdit $edit): string => $edit->code, $this->applied),
            static fn (string $code): bool => $code !== '',
        ));
    }
}
