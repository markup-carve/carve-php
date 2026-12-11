<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Keep each writer or supplemental import loss once at its tree field.
 *
 * @internal
 */
final class ImportLossDedupe
{
    /**
     * Losses in reporting order.
     *
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses;

    /**
     * Codes and tree paths already reported.
     *
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $writerLosses
     */
    public function __construct(array $writerLosses)
    {
        $this->losses = $writerLosses;
        foreach ($writerLosses as $loss) {
            $this->seen[$loss->code->value . ' ' . $loss->path] = true;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $more
     */
    public function append(array $more): void
    {
        foreach ($more as $loss) {
            $key = $loss->code->value . ' ' . $loss->path;
            if (isset($this->seen[$key])) {
                continue;
            }
            $this->seen[$key] = true;
            $this->losses[] = $loss;
        }
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function all(): array
    {
        return $this->losses;
    }
}
