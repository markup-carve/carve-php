<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The part of a `RunSpelling` that one block gives.
 *
 * @internal
 */
final readonly class RunSpan
{
    /**
     * @param \MarkupCarve\Carve\Writer\RunSpelling $spelling
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
     */
    public function __construct(private RunSpelling $spelling, private array $from, private array $to)
    {
    }

    public function digest(): string
    {
        return hash('xxh128', implode('|', $this->spelling->part($this->from, $this->to)));
    }

    public function copyTo(RunSpelling $other): void
    {
        $other->appendPart($this->spelling->part($this->from, $this->to));
    }
}
