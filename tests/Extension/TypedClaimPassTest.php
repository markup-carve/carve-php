<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\TypedClaimFallback;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (stage X1c): the typed parse runs the claim pass (C2-X-005) and gives the tree of the engine parse.
 */
final class TypedClaimPassTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function claimed(): array
    {
        return [
            'inline spoiler with attributes' => ["A :spoiler[secret *word*]{#s .x} b.\n", 'carve.spoiler'],
            'details with a title' => ["{.note}\n::: details \"More\"\nBody *here*.\n\n- a\n:::\n", 'carve.details'],
            'wiki link' => ["See :wiki[Main Page#intro|the page] and :wiki[Other].\n", 'carve.wiki'],
            'math fence' => ["``` math\nx^2\n```\n", 'carve.mathBlock'],
            'tabs' => [":::: tabs\n::: tab \"One\"\nfirst\n:::\n::: tab \"Two\"\nsecond\n:::\n::::\n", 'carve.tabs'],
            'code group' => ["::: code-group\n``` js [a.js]\nx\n```\n``` php [b.php]\ny\n```\n:::\n", 'carve.codeGroup'],
            'nested in a quote and a list' => ["> - :spoiler[a]\n>\n>   ::: details\n>   b\n>   :::\n", 'carve.details'],
            'details with a marked-up title' => ["::: details \"The *big* one\"\nx\n:::\n", 'carve.details'],
            'tabs with an ampersand in the label' => [":::: tabs\n::: tab \"A & B\"\nx & y\n:::\n::::\n", 'carve.tabs'],
            'a details body linking a heading outside' => [
                "::: details\nx\n:::\n\n# Inside\n\n::: details \"T\"\nSee [x](#Inside).\n:::\n",
                'carve.details',
            ],
        ];
    }

    #[DataProvider('claimed')]
    public function testTheTypedClaimPassGivesTheEngineTree(string $source, string $name): void
    {
        $options = new Options(extensions: Opts::standard($name));
        $typed = (new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])))->parse($source, true);
        $engine = Engine::parseWithDiagnostics($source, $options);

        self::assertSame(Carve::encodeTree(TypedSources::typed($engine->tree, $source)), Carve::encodeTree($typed->tree));
        self::assertSame([], $typed->diagnostics);
    }

    #[DataProvider('claimed')]
    public function testARenderOfSourceTakesTheTypedClaimPass(string $source, string $name): void
    {
        $options = new Options(extensions: Opts::standard($name), renderers: new Renderers([$name => new StandardRenderer()]));
        $html = (new ReadonlyHtml())->ofSource($source, $options, false);

        self::assertNotNull($html);
        self::assertSame(Engine::render($source, $options), $html->html);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function resolvedAfterClaims(): array
    {
        return [
            'heading' => ["::: details\n# Inside\n:::\n\n# Inside\n"],
            'reference link defined later' => ["::: details\nA [link][foo].\n:::\n\n[foo]: /url\n"],
            'reference link defined before' => ["[foo]: /url\n\n::: details\nA [link][foo].\n:::\n"],
        ];
    }

    /**
     * A heading or a reference in a claimed body: the engine resolves it after the claims, through the fallback only.
     */
    #[DataProvider('resolvedAfterClaims')]
    public function testANodeResolvedAfterTheClaimsTakesTheEngineParse(string $source): void
    {
        $options = new Options(extensions: Opts::standard('carve.details'));

        try {
            (new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])))->parse($source, true);
            self::fail('The typed claim pass took a heading inside a claimed node');
        } catch (TypedClaimFallback) {
            self::assertSame(
                Carve::encodeTree(TypedSources::typed(Engine::parseWithDiagnostics($source, $options)->tree, $source)),
                Carve::encodeTree(Carve::parse($source, $options)),
            );
        }
    }
}
