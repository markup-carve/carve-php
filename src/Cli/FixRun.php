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
     * @param list<\MarkupCarve\Carve\Cli\FixMap> $maps One for each pass.
     * @param \MarkupCarve\Carve\Cli\FixKeptText|null $kept The text no fix may touch, at its place in the fixed source. Null
     *     where a pass rewrote a block around it, which ends the run.
     * @param bool $withheld An edit was left out, so another attempt from the new source can find more.
     * @param array<int, string> $bullets The site key of each fixed `+` mark, by its offset in the fixed source.
     * @param int $moves The passes that moved fence options.
     */
    public function __construct(
        public FixFindings $findings,
        public array $applied,
        public array $maps,
        public ?FixKeptText $kept,
        public bool $withheld = false,
        public array $bullets = [],
        private int $moves = 0,
    ) {
    }

    public function withWithheld(bool $withheld): self
    {
        return new self($this->findings, $this->applied, $this->maps, $this->kept, $withheld, $this->bullets, $this->moves);
    }

    /**
     * The passes that count toward the limit. One that moves fence options exposes no other finding, so it does not.
     */
    public function passes(): int
    {
        return count($this->maps) - $this->moves;
    }

    public function applies(string $code): bool
    {
        foreach ($this->applied as $edit) {
            if ($edit->code === $code) {
                return true;
            }
        }

        return false;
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
