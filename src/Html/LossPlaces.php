<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeReplay;
use MarkupCarve\Carve\RenderResult;

/**
 * Gives the losses of an engine render the places and the order of `Carve::renderWithDiagnostics()`: a source with a
 * loss is rendered again from its readonly nodes. A source without one costs nothing more.
 *
 * @internal
 */
final class LossPlaces
{
    private ?IncludeReplay $includes = null;

    private bool $missed = false;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $opts The options of the engine render, whose include answers are recorded.
     */
    public function __construct(Options $opts)
    {
        if ($opts->includeResolver !== null) {
            $this->includes = new IncludeReplay($opts->includeResolver);
            $opts->includeResolver = $this->includes->resolve(...);
        }
    }

    /**
     * @param \MarkupCarve\Carve\RenderResult $result The engine render of `$source`.
     * @param string $source
     * @param bool $parseEntries Whether the caller reads the parse channel.
     * @param \Closure(): \MarkupCarve\Carve\EngineOptions $options Reads the options again, as a render changes its own.
     */
    public function of(RenderResult $result, string $source, bool $parseEntries, Closure $options): RenderResult
    {
        if (!$this->lossy($result)) {
            return $result;
        }
        $opts = $options();
        if ($this->includes !== null) {
            $opts->includeResolver = $this->replayed(...);
        }
        $located = (new ReadonlyHtml())->located($source, $opts, $parseEntries);

        // The host is not asked a second time: without its answer the engine render stands.
        return $this->missed || $located === null ? $result : $located;
    }

    /**
     * @param array<string, string|int|array<string, string|int|bool|array<string>>> $request
     *
     * @return array<string, string>
     */
    private function replayed(array $request): array
    {
        $answer = $this->includes?->answer($request);
        $this->missed = $this->missed || $answer === null;

        return $answer ?? ['error' => IncludeFailure::Unreadable->value];
    }

    private function lossy(RenderResult $result): bool
    {
        if ($result->suppressedDiagnostics > 0) {
            return true;
        }
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->channel === Channel::RenderLoss) {
                return true;
            }
        }

        return false;
    }
}
