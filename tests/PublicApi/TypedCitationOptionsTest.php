<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Options;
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
                extensions: ['carve.cite'],
                renderers: new Renderers(['carve.cite' => new StandardRenderer(mode: $mode)]),
            );
            self::assertSame(Carve::render($source, $arrayOptions), Carve::render($source, $typedOptions));
            self::assertSame(
                Carve::renderWithDiagnostics($source, $arrayOptions)->html,
                Carve::renderWithDiagnostics($source, $typedOptions)->html,
            );
        }
    }
}
