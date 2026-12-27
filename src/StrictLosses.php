<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-H-130, C2-H-205: `strictLosses` refuses a render with a loss that is not allowed, a failed transform included. The
 * entries decide it before `maxLosses` caps them.
 *
 * @internal
 */
final readonly class StrictLosses
{
    public function __construct(private EngineOptions $opts)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    public function refuses(array $entries): bool
    {
        return $this->opts->strictLosses && $this->losses($entries) !== [];
    }

    /**
     * The capped record of all entries of a render, without HTML where they refuse it.
     *
     * @param string $html
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed The entries the parse held back.
     */
    public function record(string $html, array $entries, int $suppressed = 0): RenderResult
    {
        [$kept, $capped] = Cap::apply($entries, $this->opts, true);

        return new RenderResult($this->refuses($entries) ? '' : $html, $kept, $suppressed + $capped);
    }

    /**
     * The options for a record that `html()` reads: a cap of 0 would hide that a loss occurred.
     */
    public function keepingOne(): EngineOptions
    {
        $opts = clone $this->opts;
        $opts->maxLosses = max(1, $opts->maxLosses);

        return $opts;
    }

    /**
     * @param \MarkupCarve\Carve\RenderResult $result A record made with a cap of at least 1.
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    public function html(RenderResult $result): string
    {
        if ($this->refuses($result->diagnostics)) {
            throw new CarveRenderError(array_slice($this->losses($result->diagnostics), 0, $this->opts->maxLosses));
        }

        return $result->html;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function losses(array $entries): array
    {
        return array_values(array_filter(
            $entries,
            fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss && !isset($this->opts->allowLosses[$d->code->value]),
        ));
    }
}
