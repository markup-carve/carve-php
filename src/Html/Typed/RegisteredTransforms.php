<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineReplay;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\StrictLosses;

/**
 * `render()` and `renderWithDiagnostics()` with a registered extension that has a document transform: the render runs
 * the transforms (C2-X-053) as `renderWithDocumentTransforms()` with no others, on readonly nodes where it can.
 *
 * @internal
 */
final class RegisteredTransforms
{
    public function __construct(private readonly RenderFacts $facts = new RenderFacts())
    {
    }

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
     */
    public function html(Document|string $input, ?TypedOptions $options, ?PhpRender $host): string
    {
        if ($options === null) {
            return $this->result($input, null, $host)->html;
        }
        $opts = (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);

        return $opts->strictLosses
            ? (new StrictLosses($opts))->html($this->run($input, $options, $host, 1))
            : $this->result($input, $options, $host)->html;
    }

    public function result(Document|string $input, ?TypedOptions $options, ?PhpRender $host): RenderResult
    {
        return $this->run($input, $options, $host, 0);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     * @param int $leastLosses The least number of losses the record keeps, over `maxLosses`.
     */
    private function run(Document|string $input, ?TypedOptions $options, ?PhpRender $host, int $leastLosses): RenderResult
    {
        $readonly = new ReadonlyTransforms($leastLosses, $this->facts);
        $result = $readonly->of($input, [], $options, $host);
        if ($result !== null) {
            return $result;
        }
        $replayed = $readonly->replayed();

        $engineInput = TypedSources::input($input);
        $engineOptions = $options ?? [];
        if ($options !== null && $options->maxLosses < $leastLosses) {
            $engineOptions = ['maxLosses' => $leastLosses] + (new OptionsConverter($options))->toSelectedArray();
        }

        return Engine::renderWithDocumentTransforms(
            $engineInput,
            $replayed ?? [],
            $engineOptions,
            $host,
            $replayed === null,
            new EngineReplay($readonly->claimReplay(), $readonly->includeReplay(), $this->facts),
        );
    }
}
