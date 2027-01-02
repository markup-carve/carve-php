<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-044, C2-H-009: the language and direction of a tab stand on its label and its panel (markup-carve/carve#8631).
 */
final class TabLanguage8631Test extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "{:en}\n:::: tabs\n{:fr}\n::: tab \"Titre\"\ncorps\n:::\n::::\n";

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function modes(): array
    {
        $open = '<div class="tabs" lang="en" role="%s" aria-label="Tabs">';

        return [
            // EXT-171 of the shared cases.
            'css' => [
                [], sprintf($open, 'group')
                . '<input type="radio" name="tabs-1" id="tabs-1-0" checked><label for="tabs-1-0" lang="fr">Titre</label>'
                . '<div class="tab-panel" lang="fr" role="group" aria-label="Titre"><p>corps</p></div></div>',
            ],
            'aria' => [
                ['extensions' => [Tabs::bundle(TabsMode::Aria)], 'renderers' => []], sprintf($open, 'tablist')
                . '<button type="button" role="tab" id="tabs-1-0" aria-selected="true" aria-controls="tabs-1-0-panel" lang="fr">'
                . 'Titre</button><div class="tab-panel" role="tabpanel" id="tabs-1-0-panel" aria-labelledby="tabs-1-0" lang="fr">'
                . '<p>corps</p></div></div>',
            ],
            'static' => [
                [
                    'mode' => 'static',
                ], sprintf($open, 'group')
                . '<section class="tabs-panel" lang="fr"><h3 class="tabs-label">Titre</h3><p>corps</p></section></div>',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param string $html
     */
    #[DataProvider('modes')]
    public function testLabelAndPanelTakeTheLanguage(array $options, string $html): void
    {
        $options += ['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => 'standard']];

        self::assertSame($html, Carve::render(self::SOURCE, Opts::of($options)));
    }

    public function testLabelAndPanelTakeTheDirection(): void
    {
        $options = Opts::of(['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => 'standard']]);
        $tree = Carve::encodeTree(Carve::parse(self::SOURCE, Opts::of(['extensions' => ['carve.tabs']])));
        $json = str_replace('"lang":"fr"', '"lang":"fr","dir":"rtl"', $tree);
        $html = Carve::render(Carve::decodeTree($json), $options);

        self::assertStringContainsString('<label for="tabs-1-0" lang="fr" dir="rtl">', $html);
        self::assertStringContainsString('<div class="tab-panel" lang="fr" dir="rtl" role="group" aria-label="Titre">', $html);
    }

    #[TestWith([TabsMode::Css, '<label for="tabs-1-0" lang="ar" dir="rtl">'])]
    #[TestWith([TabsMode::Aria, 'aria-controls="tabs-1-0-panel" lang="ar" dir="rtl">'])]
    public function testLabelTakesTheAuthoredAttributes(TabsMode $mode, string $label): void
    {
        $html = Carve::render(
            ":::: tabs\n{lang=ar dir=rtl}\n::: tab \"One\"\nF\n:::\n::::\n",
            Opts::of(['extensions' => [Tabs::bundle($mode)]]),
        );

        self::assertStringContainsString($label, $html);
        self::assertSame(2, substr_count($html, ' lang="ar" dir="rtl"'));
    }
}
