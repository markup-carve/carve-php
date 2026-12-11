<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ClaimName;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Render modes are bundle arguments (carve#8042 F1); renderers are keyed by the `ClaimName` constants (F16).
 */
final class TypedRenderModesTest extends TestCase
{
    /**
     * @var string
     */
    private const TABS = ":::: tabs\n::: tab \"A\"\nBody\n:::\n::::\n";

    public function testTheTabsBundleRendersInItsModeAsTheCatalogOptionDoes(): void
    {
        foreach (TabsMode::cases() as $mode) {
            $array = ['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => ['standard' => ['mode' => $mode->value]]]];
            self::assertSame(
                Carve::render(self::TABS, ...Opts::render($array)),
                Carve::render(self::TABS, new Options(extensions: [Tabs::bundle($mode)])),
            );
        }
        self::assertSame(
            Carve::render(self::TABS, new Options(extensions: [Tabs::bundle(TabsMode::Css)])),
            Carve::render(self::TABS, new Options(extensions: [Tabs::bundle()])),
        );
        $aria = Carve::render(self::TABS, new Options(extensions: [Tabs::bundle(TabsMode::Aria)]));
        self::assertStringContainsString('<input type="radio"', Carve::render(self::TABS, new Options(extensions: [Tabs::bundle()])));
        self::assertStringContainsString('role="tablist"', $aria);
        self::assertStringNotContainsString(
            'tabs-1',
            Carve::render(self::TABS, new Options(extensions: [Tabs::bundle()->withoutRenderers()])),
        );
    }

    public function testCodeGroupAndSmartQuotesTakeTheirSettingAsABundleArgument(): void
    {
        $group = "::: code-group\n```php [A]\nx\n```\n:::\n";
        $array = ['extensions' => ['carve.codeGroup'], 'renderers' => ['carve.codeGroup' => ['standard' => ['mode' => 'aria']]]];
        self::assertSame(
            Carve::render($group, ...Opts::render($array)),
            Carve::render($group, new Options(extensions: [CodeGroup::bundle(TabsMode::Aria)])),
        );
        $quotes = ['extensions' => ['carve.smartQuotes'], 'renderers' => ['carve.smartQuotes' => ['standard' => ['locale' => 'de']]]];
        self::assertSame(
            Carve::render("\"a\"\n", ...Opts::render($quotes)),
            Carve::render("\"a\"\n", new Options(extensions: [SmartQuotes::bundle('de')])),
        );
    }

    public function testClaimNamesCoverTheCatalogAndKeyTheRenderers(): void
    {
        $catalog = json_decode((string)file_get_contents(__DIR__ . '/../../spec/data/extensions.json'), true);
        $constants = (new ReflectionClass(ClaimName::class))->getConstants();
        foreach ($catalog['extensions'] as $row) {
            self::assertContains($row['name'], $constants);
        }
        $renderers = new Renderers([ClaimName::TOC => new StandardRenderer()]);
        self::assertArrayHasKey('carve.toc', $renderers->byName);
    }
}
