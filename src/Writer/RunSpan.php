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
     * @param array{int, int, int}|null $to Null for a block past the bounds of a run.
     */
    public function __construct(private RunSpelling $spelling, private array $from, private ?array $to)
    {
    }

    public function digest(): ?string
    {
        return $this->to === null ? null : $this->spelling->digest($this->from, $this->to);
    }
}
