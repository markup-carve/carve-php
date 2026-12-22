<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Extension\MathBlock;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\Wikilinks;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8434 (C2-I-029, C2-X-024): a claimed extension takes the language of the attribute block, and its core fallback
 * loses it.
 */
final class ClaimedLanguage8434Test extends TestCase
{
    /**
     * @return array<string, array{list<\MarkupCarve\Carve\Extension\ExtensionDefinition>, string, string, string, string}>
     */
    public static function claims(): array
    {
        $math = MathBlock::bundle()->withoutRenderers()->definitions();
        $mermaid = FencedRender::mermaid()->withoutRenderers()->definitions();
        $plantuml = Name::Plantuml->create()->withoutRenderers()->definitions();
        $wiki = Wikilinks::bundle()->withoutRenderers()->definitions();
        $details = Details::bundle()->withoutRenderers()->definitions();
        $spoiler = Spoiler::bundle()->withoutRenderers()->definitions();
        $tabs = Tabs::bundle()->withoutRenderers()->definitions();

        return [
            'captioned fence' => [
                $math, "{:}\n```math\n```\n^ x\n", '/children/0', '',
                "<figure lang=\"\">\n  <pre><code class=\"language-math\"></code></pre>\n  <figcaption>x</figcaption>\n</figure>",
            ],
            'fence' => [
                $math, "{#i .c :fr k=1}\n```math\nx\n```\n", '/children/0', 'fr',
                "<div id=\"i\" class=\"c\" lang=\"fr\" k=\"1\">\n  <pre><code class=\"language-math\">x\n</code></pre>\n</div>",
            ],
            'diagram' => [
                $mermaid, "{:fr}\n```mermaid\nx\n```\n^ c\n", '/children/0', 'fr',
                "<figure lang=\"fr\">\n  <pre><code class=\"language-mermaid\">x\n</code></pre>\n  <figcaption>c</figcaption>\n</figure>",
            ],
            'plantuml' => [
                $plantuml, "{.x :de}\n```puml\na\n```\n", '/children/0', 'de',
                "<div class=\"x\" lang=\"de\">\n  <pre><code class=\"language-puml\">a\n</code></pre>\n</div>",
            ],
            'inline' => [$wiki, ":wiki[x]{:}\n", '/children/0/children/0', '', '<p><span lang="">x</span></p>'],
            'inline with a class' => [
                $wiki, "a :wiki[x]{.c :fr} b\n", '/children/0/children/1', 'fr', '<p>a <span class="c" lang="fr">x</span> b</p>',
            ],
            'nested inline' => [
                $spoiler, ":spoiler[a :kbd[x]{:fr}]{:de}\n", '/children/0/children/0', 'de',
                '<p><span lang="de">a <span class="ext-kbd" lang="fr">x</span></span></p>',
            ],
            'div' => [$details, "{:}\n::: details\n\n:::\n", '/children/0', '', "<div lang=\"\">\n\n</div>"],
            'div with a nested extension' => [
                $details, "{:fr}\n::: details\n:custom[x]{#i :de}\n:::\n", '/children/0', 'fr',
                "<div lang=\"fr\">\n  <p><span id=\"i\" class=\"ext-custom\" lang=\"de\">x</span></p>\n</div>",
            ],
            'tab' => [
                $tabs, ":::: tabs\n{:de}\n::: tab \"One\"\nBody\n:::\n::::\n", '/children/0/slots/tabs/0', 'de',
                "<p><strong>One</strong></p>\n<p>Body</p>",
            ],
        ];
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     * @param string $source
     * @param string $path
     * @param string $lang
     * @param string $html
     */
    #[DataProvider('claims')]
    public function testLanguageMovesToTheClaim(array $extensions, string $source, string $path, string $lang, string $html): void
    {
        $options = new Options(extensions: $extensions);
        $typed = Carve::encodeTree(Carve::parse($source, $options));
        self::assertSame($typed, Engine::encodeTree(Engine::parse($source, ['extensions' => $extensions])));
        $node = json_decode($typed, true, 512, JSON_THROW_ON_ERROR);
        foreach (explode('/', substr($path, 1)) as $step) {
            self::assertIsArray($node);
            $node = $node[$step];
        }
        self::assertIsArray($node);
        self::assertSame($lang, $node['lang'] ?? null);
        self::assertIsArray($node['fallback']);
        if (($node['source']['form'] ?? null) === 'fence') {
            self::assertArrayNotHasKey('lang', $node['fallback'][0]);
        }
        self::assertSame($html, Carve::render($source, $options));
        self::assertSame($html, Engine::render($source, ['extensions' => $extensions]));

        $written = Carve::formatWithDiagnostics($source, $options);
        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    public function testCalloutsTakeTheLanguage(): void
    {
        $options = new Options(extensions: [CodeCallouts::bundle()]);
        $html = Carve::render("{:fr}\n```\na <1>\n```\n\n{:es}\n<1> One\n", $options);
        self::assertStringContainsString('lang="fr"', $html);
        self::assertStringContainsString('lang="es"', $html);
    }
}
