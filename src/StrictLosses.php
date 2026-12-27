<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;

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
     * @param bool $rawHtmlEscaped
     */
    public function record(string $html, array $entries, int $suppressed = 0, bool $rawHtmlEscaped = false): RenderResult
    {
        [$kept, $capped] = Cap::apply($entries, $this->opts, true);

        if ($this->opts->strictLosses) {
            $kept = $this->asErrors($kept);
        }

        $refused = $this->refuses($entries);

        return new RenderResult($refused ? '' : $html, $kept, $suppressed + $capped, !$refused && $rawHtmlEscaped);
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
            throw $this->error($result->diagnostics);
        }

        return $result->html;
    }

    /**
     * The refusal of a render, with the losses that caused it up to the cap.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    public function error(array $entries): CarveRenderError
    {
        return new CarveRenderError($this->asErrors(array_slice($this->losses($entries), 0, $this->opts->maxLosses)));
    }

    /**
     * C2-H-130: a render loss is an error under `strictLosses`, whatever severity it was reported with.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function asErrors(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $out[] = $entry->channel !== Channel::RenderLoss || $entry->severity === Severity::Error ? $entry : new Diagnostic(
                $entry->code,
                Severity::Error,
                $entry->channel,
                $entry->message,
                $entry->path,
                $entry->range,
                $entry->file,
                $entry->foreignType,
                $entry->includedBy,
                $entry->sourceLine,
                $entry->fidelity,
                $entry->confidence,
            );
        }

        return $out;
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
