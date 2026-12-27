<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-047, C2-X-048: the attributes of a single tab stand on its panel (markup-carve/carve#8878).
 */
final class TabAttributes8878Test extends TestCase
{
    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function cases(): array
    {
        return [
            'CC-9425' => [
                ":::: tabs\n{#one .wide data-k=v}\n::: tab \"One\"\nF\n:::\n\n{selected .n}\n::: tab \"Two\"\nS\n:::\n::::\n\n[Go](#one)\n",
                null,
                '<div class="tabs" role="group" aria-label="Tabs"><input type="radio" name="tabs-1" id="tabs-1-0">'
                . '<label for="tabs-1-0">One</label><input type="radio" name="tabs-1" id="tabs-1-1" checked>'
                . '<label for="tabs-1-1">Two</label>'
                . '<div id="one" class="tab-panel wide" data-k="v" role="group" aria-label="One"><p>F</p></div>'
                . '<div class="tab-panel n" role="group" aria-label="Two"><p>S</p></div></div>'
                . "\n" . '<p><a href="#one">Go</a></p>',
            ],
            'CC-9426' => [
                ":::: tabs\n{role=region aria-label=Mine}\n::: tab \"One\"\nF\n:::\n\n{aria-labelledby=h}\n::: tab \"Two\"\nS\n:::\n::::\n",
                null,
                '<div class="tabs" role="group" aria-label="Tabs"><input type="radio" name="tabs-1" id="tabs-1-0" checked>'
                . '<label for="tabs-1-0">One</label><input type="radio" name="tabs-1" id="tabs-1-1">'
                . '<label for="tabs-1-1">Two</label>'
                . '<div class="tab-panel" role="region" aria-label="Mine"><p>F</p></div>'
                . '<div class="tab-panel" aria-labelledby="h" role="group"><p>S</p></div></div>',
            ],
            'CC-9427' => [
                ":::: tabs\n{#one .wide data-k=v}\n::: tab \"One\"\nF\n:::\n\n{selected .n}\n::: tab \"Two\"\nS\n:::\n::::\n",
                'static',
                '<div class="tabs" role="group" aria-label="Tabs">'
                . '<section id="one" class="tabs-panel wide" data-k="v"><h3 class="tabs-label">One</h3><p>F</p></section>'
                . '<section class="tabs-panel n"><h3 class="tabs-label">Two</h3><p>S</p></section></div>',
            ],
            'CC-9428' => [
                ":::: tabs\n{#one .wide data-k=v}\n::: tab \"One\"\nF\n:::\n\n{:fr}\n{#two hidden=x}\n::: tab \"Two\"\nS\n:::\n::::\n",
                'aria',
                '<div class="tabs" role="tablist" aria-label="Tabs">'
                . '<button type="button" role="tab" id="tabs-1-0" aria-selected="true" aria-controls="one">One</button>'
                . '<button type="button" role="tab" id="tabs-1-1" aria-selected="false" aria-controls="two" lang="fr"'
                . ' tabindex="-1">Two</button>'
                . '<div class="tab-panel wide" role="tabpanel" id="one" aria-labelledby="tabs-1-0" data-k="v"><p>F</p></div>'
                . '<div class="tab-panel" role="tabpanel" id="two" aria-labelledby="tabs-1-1" lang="fr" hidden="x"><p>S</p></div></div>',
            ],
            'CC-9429' => [
                ":::: tabs\n{#one}\n::: tab \"One\"\nF\n:::\n::::\n\n{#tabs-1-0-panel}\nx\n",
                'aria',
                '<div class="tabs" role="tablist" aria-label="Tabs">'
                . '<button type="button" role="tab" id="tabs-2-0" aria-selected="true" aria-controls="one">One</button>'
                . '<div class="tab-panel" role="tabpanel" id="one" aria-labelledby="tabs-2-0"><p>F</p></div></div>'
                . "\n" . '<p id="tabs-1-0-panel">x</p>',
            ],
            'CC-9430' => [
                ":::: tabs\n{role=region aria-label=Mine}\n::: tab \"One\"\nF\n:::\n\n{aria-labelledby=h}\n::: tab \"Two\"\nS\n:::\n::::\n",
                'aria',
                '<div class="tabs" role="tablist" aria-label="Tabs">'
                . '<button type="button" role="tab" id="tabs-1-0" aria-selected="true" aria-controls="tabs-1-0-panel">One</button>'
                . '<button type="button" role="tab" id="tabs-1-1" aria-selected="false" aria-controls="tabs-1-1-panel"'
                . ' tabindex="-1">Two</button>'
                . '<div class="tab-panel" id="tabs-1-0-panel" role="region" aria-label="Mine"><p>F</p></div>'
                . '<div class="tab-panel" role="tabpanel" id="tabs-1-1-panel" aria-labelledby="h" hidden><p>S</p></div></div>',
            ],
            'CC-9431' => [
                ":::: tabs\n{id=\"one two\"}\n::: tab \"One\"\nF\n:::\n::::\n",
                'aria',
                '<div class="tabs" role="tablist" aria-label="Tabs">'
                . '<button type="button" role="tab" id="tabs-1-0" aria-selected="true" aria-controls="tabs-1-0-panel">One</button>'
                . '<div class="tab-panel" role="tabpanel" id="tabs-1-0-panel" aria-labelledby="tabs-1-0"><p>F</p></div></div>',
            ],
            'CC-9432' => [
                ":::: tabs\n::: tab \"One\"\nF\n:::\n\n{Selected=x}\n::: tab \"Data: Two\"\nS\n:::\n::::\n",
                null,
                '<div class="tabs" role="group" aria-label="Tabs"><input type="radio" name="tabs-1" id="tabs-1-0">'
                . '<label for="tabs-1-0">One</label>'
                . '<input type="radio" name="tabs-1" id="tabs-1-1" checked>'
                . '<label for="tabs-1-1">Data: Two</label>'
                . '<div class="tab-panel" role="group" aria-label="One"><p>F</p></div>'
                . '<div class="tab-panel" role="group" aria-label="Data: Two"><p>S</p></div></div>',
            ],
            'unsafe' => [
                ":::: tabs\n{onclick=x href=\"javascript:x\" .tab-panel}\n::: tab \"One\"\nF\n:::\n::::\n",
                null,
                '<div class="tabs" role="group" aria-label="Tabs"><input type="radio" name="tabs-1" id="tabs-1-0" checked>'
                . '<label for="tabs-1-0">One</label>'
                . '<div class="tab-panel" href="" role="group" aria-label="One"><p>F</p></div></div>',
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testThePanelTakesTheAttributesOfItsTab(string $source, ?string $mode, string $html): void
    {
        $renderer = $mode === 'aria' ? ['standard' => ['mode' => 'aria']] : 'standard';
        $options = ['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => $renderer]];
        if ($mode === 'static') {
            $options['mode'] = 'static';
        }

        self::assertSame($html, Carve::render($source, Opts::of($options)));
    }
}
