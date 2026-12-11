<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\ImgFence;
use MarkupCarve\Carve\Extension\MathBlock;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class StandardNameSelectionTest extends TestCase
{
    public function testEveryBundledRendererCanBeSelectedByName(): void
    {
        $cases = [
            ['carve.details', "::: details \"More\"\nBody.\n:::\n", Details::bundle()],
            ['carve.spoiler', 'A :spoiler[secret].', Spoiler::bundle()],
            ['carve.spoilerBlock', "::: spoiler \"More\"\nBody.\n:::\n", Spoiler::bundle()],
            ['carve.fencedRender.mermaid', "```mermaid\ngraph TD\n```\n", FencedRender::mermaid()],
            ['carve.mathBlock', "```math\nx+y\n```\n", MathBlock::bundle()],
            ['carve.codeGroup', "::: code-group\n```js [A]\na\n```\n:::\n", CodeGroup::bundle()],
        ];
        foreach ($cases as [$name, $source, $bundle]) {
            foreach (['interactive', 'static'] as $mode) {
                $expected = Carve::render($source, ...Opts::render(['extensions' => [$bundle], 'mode' => $mode]));
                self::assertSame($expected, Carve::render($source, ...Opts::render([
                    'extensions' => [$name],
                    'renderers' => [$name => 'standard'],
                    'mode' => $mode,
                ])), $name . ' in ' . $mode . ' mode');
            }
        }
        self::assertSame("<details>\n  <summary>More</summary>\n  <p>Body.</p>\n</details>", Carve::render(
            "::: details \"More\"\nBody.\n:::\n",
            ...Opts::render(['extensions' => ['carve.details'], 'renderers' => ['carve.details' => 'standard']]),
        ));
    }

    public function testEitherSpoilerNameRegistersBothHalves(): void
    {
        // C2-X-064 (carve#6982): without a renderer both nodes write their fallback.
        $source = "A :spoiler[secret] word.\n\n::: spoiler \"Hint\"\nHidden body.\n:::\n";
        foreach (['carve.spoiler', 'carve.spoilerBlock'] as $name) {
            self::assertSame(
                "<p>A secret word.</p>\n<p><strong>Hint</strong></p>\n<p>Hidden body.</p>",
                Carve::render($source, ...Opts::render(['extensions' => [$name]])),
                $name,
            );
        }
    }

    public function testCodeGroupNamedRendererAcceptsItsAriaMode(): void
    {
        $source = "::: code-group\n```js [A]\na\n```\n:::\n";
        $expected = Carve::render($source, ...Opts::render(['extensions' => [CodeGroup::bundle(TabsMode::Aria)]]));
        self::assertSame($expected, Carve::render($source, ...Opts::render([
            'extensions' => ['carve.codeGroup'],
            'renderers' => ['carve.codeGroup' => ['standard' => ['mode' => 'aria']]],
        ])));
    }

    public function testEngineWriteToKeepsTheRendererModeOfABundleObject(): void
    {
        $source = ":::: tabs\n::: tab \"A\"\nBody\n:::\n::::\n";
        $parse = ['extensions' => [Tabs::bundle()]];
        $tree = Engine::parse($source, $parse);
        $aria = Carve::render($source, ...Opts::render(['extensions' => [Tabs::bundle(TabsMode::Aria)]]));
        self::assertSame($aria, Engine::writeTo('html', $tree, $parse + [
            'renderers' => ['carve.tabs' => ['standard' => ['mode' => 'aria']]],
        ]));
        self::assertNotSame($aria, Engine::writeTo('html', $tree, $parse));
    }

    public function testImageFenceBundleIncludesBothNamedRenderers(): void
    {
        $bundle = ImgFence::bundle();
        self::assertSame(['carve.imgFence.img', 'carve.imgFence.image'], array_map(
            static fn ($definition): string => $definition->name,
            $bundle->definitions(),
        ));
        foreach (['img', 'image'] as $language) {
            $source = "```$language\n<svg><rect width=\"1\" height=\"1\"/></svg>\n```\n";
            foreach (['interactive', 'static'] as $mode) {
                $byBundle = Carve::render($source, ...Opts::render(['extensions' => [$bundle], 'mode' => $mode]));
                self::assertStringStartsWith('<img src="data:image/svg+xml,', $byBundle);
                self::assertSame($byBundle, Carve::render($source, ...Opts::render([
                    'extensions' => ['carve.imgFence.' . $language],
                    'renderers' => ['carve.imgFence.' . $language => 'standard'],
                    'mode' => $mode,
                ])));
            }
        }
    }
}
