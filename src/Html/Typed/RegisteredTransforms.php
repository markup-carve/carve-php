<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Include\IncludeReplay;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\RenderResult;

/**
 * `render()` and `renderWithDiagnostics()` with a registered extension that has a document transform: the render runs
 * the transforms (C2-X-053) as `renderWithDocumentTransforms()` with no others, on readonly nodes where it can.
 *
 * @internal
 */
final class RegisteredTransforms
{
    public function apply(?TypedOptions $options): bool
    {
        if ($options === null || $options->extensions === []) {
            return false;
        }
        // The engine options hold these same definitions; the render converts the options itself when none transforms.
        $transforms = false;
        foreach ($options->extensions as $extension) {
            $transforms = $transforms || $extension->documentTransform !== null;
        }
        if (!$transforms) {
            return false;
        }
        foreach ((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])->extensions as $extension) {
            if ($extension->documentTransform !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Under `strictLosses` a render loss refuses the render, as `render()` does without transforms.
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    public function html(Document|string $input, ?TypedOptions $options, ?PhpRender $host): string
    {
        $result = $this->result($input, $options, $host);
        $lost = array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
        if (
            $lost !== []
            && $options !== null
            && (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])->strictLosses
        ) {
            throw new CarveRenderError($lost);
        }

        return $result->html;
    }

    public function result(Document|string $input, ?TypedOptions $options, ?PhpRender $host): RenderResult
    {
        $readonly = new ReadonlyTransforms();
        $result = $readonly->of($input, [], $options, $host);
        if ($result !== null) {
            return $result;
        }
        $replayed = $readonly->replayed();

        ClaimReplay::$pending = $readonly->claimReplay();
        IncludeReplay::$pending = $readonly->includeReplay();
        try {
            $engineInput = TypedSources::input($input);

            return Engine::renderWithDocumentTransforms($engineInput, $replayed ?? [], $options ?? [], $host, $replayed === null);
        } finally {
            ClaimReplay::$pending = null;
            IncludeReplay::$pending = null;
        }
    }
}
