<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TypedCitationOptionsTest extends TestCase
{
    public function testTypedStandardCitationRegistrationKeepsTheReferenceList(): void
    {
        $source = "See :cite[doe].\n\n::: references\n:: doe\n: Doe.\n:::\n";
        foreach (['numbered', 'author-date'] as $mode) {
            $arrayOptions = [
                'extensions' => ['carve.cite'],
                'renderers' => ['carve.cite' => ['standard' => ['mode' => $mode]]],
            ];
            $typedOptions = new Options(
                extensions: [Name::Citations],
                renderers: new Renderers(['carve.cite' => new StandardRenderer(mode: $mode)]),
            );
            self::assertSame(
                Carve::render($source, ...Opts::render($arrayOptions)),
                Carve::render($source, ...Opts::render($typedOptions)),
            );
            self::assertSame(
                Carve::renderWithDiagnostics($source, ...Opts::render($arrayOptions))->html,
                Carve::renderWithDiagnostics($source, ...Opts::render($typedOptions))->html,
            );
        }
    }
}
