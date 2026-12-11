<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TypedCitationOptionsTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "See :cite[doe].\n\n::: references\n:: doe\n: Doe.\n:::\n";

    public function testTypedStandardCitationRegistrationKeepsTheReferenceList(): void
    {
        $arrayOptions = ['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => 'standard']];
        $typedOptions = new Options(
            extensions: [Name::Citations],
            renderers: new Renderers(['carve.cite' => new StandardRenderer()]),
        );
        self::assertSame(
            Carve::render(self::SOURCE, ...Opts::render($arrayOptions)),
            Carve::render(self::SOURCE, $typedOptions),
        );
    }

    public function testTheBundleModeMatchesTheCatalogRendererOption(): void
    {
        foreach (CitationMode::cases() as $mode) {
            $arrayOptions = [
                'extensions' => ['carve.cite'],
                'renderers' => ['carve.cite' => ['standard' => ['mode' => $mode->value]]],
            ];
            $bundle = Citations::bundle($mode);
            self::assertSame(
                Carve::render(self::SOURCE, ...Opts::render($arrayOptions)),
                Carve::renderWithDocumentTransforms(self::SOURCE, $bundle->transforms(), new Options(extensions: [$bundle]))->html,
            );
        }
    }
}
