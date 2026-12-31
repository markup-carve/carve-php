<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineReplay;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\RenderResult;

/**
 * `renderWithDiagnostics()` and `renderWithDocumentTransforms()`: the readonly nodes where they take the input, else the
 * engine path. The facts of the render go to the object the caller gives.
 *
 * @internal
 */
final readonly class DiagnosedRender
{
    public function __construct(private RenderFacts $facts = new RenderFacts())
    {
    }

    public function result(Document|string $input, ?TypedOptions $options, ?PhpRender $host): RenderResult
    {
        if ((new RegisteredTransforms())->apply($options)) {
            return (new RegisteredTransforms($this->facts))->result($input, $options, $host);
        }
        $readonly = new ReadonlyHtml($this->facts);
        $result = is_string($input)
            ? $readonly->ofSource($input, $options, true, $host) : $readonly->result($input, $options, $host);

        return $result ?? Engine::renderWithDiagnostics(
            TypedSources::input($input),
            $options ?? [],
            $host,
            replay: new EngineReplay($readonly->claimReplay(), facts: $this->facts),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     */
    public function transformed(
        Document|string $input,
        array $transforms,
        ?TypedOptions $options,
        ?PhpRender $host,
    ): RenderResult {
        $readonly = new ReadonlyTransforms(facts: $this->facts);
        $result = $readonly->of($input, $transforms, $options, $host);
        if ($result !== null) {
            return $result;
        }
        $replayed = $readonly->replayed();

        return Engine::renderWithDocumentTransforms(
            TypedSources::input($input),
            $replayed ?? $transforms,
            $options ?? [],
            $host,
            $replayed === null,
            new EngineReplay($readonly->claimReplay(), $readonly->includeReplay(), $this->facts),
        );
    }
}
