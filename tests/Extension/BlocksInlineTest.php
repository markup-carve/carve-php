<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\ColorSwatch;
use MarkupCarve\Carve\Extension\DefaultAttributes;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\SemanticKey;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Extension\SwatchPosition;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Extension\Wikilinks;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The carve-js reference cases of markup-carve/carve-js#5070 (test/extensions/blocks-inline.test.ts).
 */
final class BlocksInlineTest extends TestCase
{
    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\Bundle $bundle
     * @param array<string, mixed> $options
     */
    private static function html(string $source, Bundle $bundle, array $options = []): string
    {
        return Carve::render($source, Opts::of(['extensions' => [$bundle]] + $options));
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\Bundle $bundle
     * @param array<string, mixed> $options
     */
    private static function transformed(string $source, Bundle $bundle, array $options = []): string
    {
        return Carve::renderWithDocumentTransforms($source, $bundle->transforms(), Opts::of($options))->html;
    }

    public function testExpectedOfTheIssue(): void
    {
        $all = Bundle::merge(Details::bundle(), Spoiler::bundle(), SemanticSpan::bundle(), Wikilinks::bundle());
        $source = "{#faq}\n::: details \"More *info*\"\nHidden.\n:::\n\nPlot :spoiler[the butler], [x]{samp}, :wiki[Main Page#top].\n";
        $this->assertSame(
            "<details id=\"faq\">\n  <summary>More <strong>info</strong></summary>\n  <p>Hidden.</p>\n</details>\n"
            . '<p>Plot <span class="spoiler">the butler</span>, <samp>x</samp>, '
            . '<a href="main-page#top" class="wikilink" data-wikilink="Main Page">Main Page</a>.</p>',
            self::html($source, $all),
        );
    }

    public function testDetails(): void
    {
        $this->assertSame(
            "<details>\n  <summary>More info</summary>\n  <p>Hidden until expanded.</p>\n</details>",
            self::html("::: details \"More info\"\nHidden until expanded.\n:::\n", Details::bundle()),
        );
        $this->assertStringContainsString('<summary>Details</summary>', self::html("::: details\nx\n:::\n", Details::bundle()));
        $this->assertStringContainsString(
            '<summary>a <strong>b</strong> &lt;c&gt;</summary>',
            self::html("::: details \"a *b* <c>\"\nx\n:::\n", Details::bundle()),
        );
        $this->assertStringStartsWith(
            '<details id="faq" class="wide">',
            self::html("{#faq .wide}\n::: details \"Q\"\nA\n:::\n", Details::bundle()),
        );
        $this->assertSame(
            "<ul>\n  <li>x\n    <details>\n      <summary>Details</summary>\n      <p>a</p>\n      <p>b</p>\n"
            . "    </details>\n  </li>\n</ul>",
            self::html("- x\n\n  ::: details\n  a\n\n  b\n  :::\n", Details::bundle()),
        );
        $this->assertStringStartsWith('<details open>', self::html("::: details\nx\n:::\n", Details::bundle(), ['mode' => 'static']));
        $this->assertStringStartsWith(
            '<details open="">',
            self::html("{open}\n::: details\nx\n:::\n", Details::bundle(), ['mode' => 'static']),
        );
        $this->assertStringContainsString('class="admonition note"', self::html("::: note\nx\n:::\n", Details::bundle()));
        $this->assertStringContainsString('<div class="other">', self::html("::: other\nx\n:::\n", Details::bundle()));
        $this->assertSame(
            "<div class=\"details\">\n  <p class=\"admonition-title\">T</p>\n  <p>x</p>\n</div>",
            Carve::render("::: details \"T\"\nx\n:::\n"),
        );
    }

    /**
     * C2-H-161 drops only `on*`, `srcdoc` and `formaction`; a URL list key passes the URL policy (EXT-140, carve-js#6026).
     */
    public function testDetailsWritesAuthoredKeysTheCoreWrites(): void
    {
        $this->assertSame(
            "<details nonce=\"n\" srcset=\"https://x/a 1x\">\n  <summary>T</summary>\n  <p>body</p>\n</details>",
            self::html("{nonce=n srcset=\"https://x/a 1x\"}\n::: details \"T\"\nbody\n:::\n", Details::bundle()),
        );
        $this->assertSame(
            "<details nonce=\"n\" integrity=\"i\" action=\"a\" srcset=\"https://x/a 1x\">\n  <summary>T</summary>\n  <p>b</p>\n</details>",
            self::html(
                "{nonce=n integrity=i action=a srcset=\"https://x/a 1x\" formaction=f}\n::: details \"T\"\nb\n:::\n",
                Details::bundle(),
            ),
        );
        $this->assertSame(
            "<details ping=\"\" srcset=\"/a 1x\">\n  <summary>T</summary>\n  <p>b</p>\n</details>",
            self::html(
                "{ping=\"https://p\" srcset=\"/a 1x\"}\n::: details \"T\"\nb\n:::\n",
                Details::bundle(),
                ['urlPolicy' => ['allow' => ['data']]],
            ),
        );
    }

    public function testDetailsPreservesLiteralCodeLines(): void
    {
        $this->assertSame(
            "<details>\n  <summary>Req</summary>\n  <pre><code class=\"language-php\">x\n  y\n</code></pre>\n</details>",
            self::html("::: details \"Req\"\n```php\nx\n  y\n```\n:::\n", Details::bundle()),
        );
        $this->assertSame(
            "<ul>\n  <li>outer\n    <details>\n      <summary>Req</summary>\n"
            . "      <pre><code class=\"language-php\">x\n  y\n</code></pre>\n    </details>\n  </li>\n</ul>",
            self::html("- outer\n\n  ::: details \"Req\"\n  ```php\n  x\n    y\n  ```\n  :::", Details::bundle()),
        );
    }

    public function testDisclosureContinuationLinesHaveNoIndent(): void
    {
        $this->assertSame(
            "<details>\n  <summary>T</summary>\n  <p>x<br>\ny</p>\n</details>",
            self::html("::: details \"T\"\nx\\\ny\n:::\n", Details::bundle()),
        );
        $this->assertSame(
            "<ul>\n  <li>a\n    <section class=\"spoiler spoiler-revealed\">\n      <h3 class=\"spoiler-title\">Spoiler</h3>\n"
            . "      <p>p\nq</p>\n    </section>\n  </li>\n</ul>",
            self::html("- a\n\n  ::: spoiler\n  p\n  q\n  :::\n", Spoiler::bundle(), ['mode' => 'static']),
        );
    }

    public function testDetailsPreservesRawHtmlLines(): void
    {
        $this->assertSame(
            "<details>\n  <summary>Raw</summary>\n<div>\n  x\n</div>\n</details>",
            self::html("::: details \"Raw\"\n```=html\n<div>\n  x\n</div>\n```\n:::\n", Details::bundle(), ['rawHtml' => true]),
        );
        $this->assertSame(
            "<details>\n  <summary>Raw</summary>\n  <p>Before.</p>\n<div>raw</div>\n  <p>After.</p>\n</details>",
            self::html(
                "::: details \"Raw\"\nBefore.\n```=html\n<div>raw</div>\n```\nAfter.\n:::\n",
                Details::bundle(),
                ['rawHtml' => true],
            ),
        );
        $this->assertSame(
            "<details>\n  <summary>Q</summary>\n  <blockquote>\n    <p>before</p>\n<i>x</i>\n    <p>after</p>\n  </blockquote>\n</details>",
            self::html(
                "::: details \"Q\"\n> before\n> ```=html\n> <i>x</i>\n> ```\n> after\n:::\n",
                Details::bundle(),
                ['rawHtml' => true],
            ),
        );
    }

    public function testDetailsTreeWriteAndFallback(): void
    {
        $source = "::: details \"T\"\nx\n:::\n";
        $options = ['extensions' => [Details::bundle()]];
        $node = json_decode(Carve::encodeTree(Carve::parse($source, Opts::of($options))), true)['children'][0];
        $this->assertSame('block_extension', $node['type']);
        $this->assertSame('carve.details', $node['name']);
        $this->assertEquals(['form' => 'div', 'name' => 'details', 'body' => "x\n", 'title' => 'T'], $node['source']);
        $this->assertSame($source, Carve::write(Carve::parse($source, Opts::of($options)), Opts::of($options)));
        $only = Opts::of(['extensions' => [Details::bundle()->withoutRenderers()]]);
        $result = Carve::renderWithDiagnostics(Carve::parse($source, $only), $only);
        $this->assertSame("<p><strong>T</strong></p>\n<p>x</p>", $result->html);
        $this->assertContains('extension-fallback-rendered', $result->codes());
    }

    public function testTitledDisclosureAstUsesTitleSlot(): void
    {
        $cases = [
            ['details', 'carve.details', Details::bundle()],
            ['spoiler', 'carve.spoilerBlock', Spoiler::bundle()],
        ];
        foreach ($cases as [$sourceName, $extensionName, $bundle]) {
            $source = "::: {$sourceName} \"More\"\nHidden.\n:::\n";
            $tree = json_decode(Carve::encodeTree(Carve::parse($source, Opts::of(['extensions' => [$bundle]]))), true);
            $node = $tree['children'][0];

            self::assertSame($extensionName, $node['name']);
            self::assertSame(['title', 'body'], $tree['extensions'][0]['slots']);
            self::assertSame('More', $node['slots']['title'][0]['value']);
            self::assertArrayNotHasKey('summary', $node['slots']);
            self::assertSame('strong', $node['fallback'][0]['children'][0]['type']);
        }
    }

    public function testTitledDisclosureRendererReadsStoredSummarySlot(): void
    {
        $cases = [
            ['details', Details::bundle()],
            ['spoiler', Spoiler::bundle()],
        ];
        foreach ($cases as [$sourceName, $bundle]) {
            $options = Opts::of(['extensions' => [$bundle]]);
            $tree = json_decode(Carve::encodeTree(Carve::parse("::: {$sourceName} \"More\"\nHidden.\n:::\n", $options)), true);
            $slots = $tree['children'][0]['slots'];
            $slots['summary'] = $slots['title'];
            unset($slots['title']);
            $tree['children'][0]['slots'] = $slots;
            $tree['extensions'][0]['slots'] = ['summary', 'body'];
            $doc = Carve::decodeTree((string)json_encode($tree), $options);

            self::assertStringContainsString('<summary>More</summary>', Carve::render($doc, $options));
        }
    }

    /**
     * A registered definition without a renderer is not unknown (C2-X-035, C2-W-106).
     */
    public function testFallbackMessageForARegisteredExtension(): void
    {
        $messages = static function (string $source, ExtensionDefinition|Bundle $definition): array {
            $result = Carve::renderWithDiagnostics($source, Opts::of(['extensions' => [$definition->withoutRenderers()]]));

            return array_map(static fn ($d): string => $d->code->value . ': ' . $d->message, $result->diagnostics);
        };
        $this->assertSame(
            ['extension-fallback-rendered: Rendered the fallback of the extension "carve.toc", which has no matching renderer'],
            $messages("= A\n\n== B\n", Navigation::tableOfContents()),
        );
        $this->assertSame(
            ['extension-fallback-rendered: Rendered the fallback of the extension "carve.spoiler", which has no matching renderer'],
            $messages('Plot: :spoiler[the butler].', Spoiler::bundle()),
        );
    }

    public function testSpoiler(): void
    {
        $this->assertSame(
            '<p>Plot: <span class="spoiler x">the butler</span>.</p>',
            self::html('Plot: :spoiler[the butler]{.x onclick="a()"}.', Spoiler::bundle()),
        );
        $this->assertSame(
            "<details class=\"spoiler\">\n  <summary>Ending</summary>\n  <p>Everyone lives.</p>\n</details>",
            self::html("::: spoiler \"Ending\"\nEveryone lives.\n:::\n", Spoiler::bundle()),
        );
        $this->assertStringContainsString('<summary>Spoiler</summary>', self::html("::: spoiler\nx\n:::\n", Spoiler::bundle()));
        $this->assertSame(
            '<p><span class="spoiler spoiler-revealed">x</span></p>',
            self::html(':spoiler[x]', Spoiler::bundle(), ['mode' => 'static']),
        );
        $this->assertSame(
            "<section class=\"spoiler spoiler-revealed\">\n  <h3 class=\"spoiler-title\">E</h3>\n  <p>x</p>\n</section>",
            self::html("::: spoiler \"E\"\nx\n:::\n", Spoiler::bundle(), ['mode' => 'static']),
        );
        $this->assertSame('<p><span class="ext-spoiler">x</span></p>', Carve::render(':spoiler[x]'));
        $this->assertSame("<div class=\"spoiler\">\n  <p>x</p>\n</div>", Carve::render("::: spoiler\nx\n:::\n"));
    }

    public function testSemanticSpan(): void
    {
        $this->assertSame(
            '<p><samp>x</samp> <var>y</var> <cite>z</cite> <dfn title="term">w</dfn></p>',
            self::html('[x]{samp} [y]{var} [z]{cite} [w]{dfn=term}', SemanticSpan::bundle()),
        );
        $this->assertSame('<p><kbd><samp>x</samp></kbd></p>', self::html('[x]{kbd samp}', SemanticSpan::bundle()));
        $this->assertSame('<p><span samp="">x</span></p>', Carve::render('[x]{samp}'));
        $codes = static fn (string $source, array $options = []): array => array_map(
            static fn ($d): string => $d->code->value,
            Carve::lint($source, Opts::of($options)),
        );
        $options = ['extensions' => [SemanticSpan::bundle()]];
        $this->assertSame(['semantic-attribute-outside-span'], $codes("{samp}\nOutput text.\n", $options));
        $this->assertSame([], $codes("{samp}\nOutput text.\n"));
        $this->assertSame(['semantic-attribute-value-ignored'], $codes("[x]{samp=1}\n", $options));
    }

    public function testSemanticQuoteReadinessCases(): void
    {
        $bundle = SemanticSpan::bundle();
        // EXT-154 through EXT-157 (C2-X-066).
        $this->assertSame('<p><q>hello</q></p>', self::html("[hello]{q}\n", $bundle));
        $this->assertSame(
            '<p><q cite="https://example.org/a">hello</q></p>',
            self::html("[hello]{q cite=\"https://example.org/a\"}\n", $bundle),
        );
        $this->assertSame('<p><q><cite>hello</cite></q></p>', self::html("[hello]{q cite}\n", $bundle));
        $this->assertSame(
            '<p><cite>hello</cite></p>',
            self::html("[hello]{cite=\"https://example.org/a\"}\n", $bundle),
        );
    }

    public function testSemanticQuoteSiblingShapes(): void
    {
        $bundle = SemanticSpan::bundle();
        $this->assertSame(
            '<p><q><dfn title="term"><cite>a</cite></dfn></q></p>',
            self::html('[a]{q dfn=term cite}', $bundle),
        );
        $this->assertSame(
            '<p><q cite="https://example.org/a"><dfn title="term">a</dfn></q></p>',
            self::html('[a]{cite="https://example.org/a" dfn=term q}', $bundle),
        );
        $this->assertSame('<p><q><cite>a</cite></q></p>', self::html('[a]{q cite=""}', $bundle));
        $this->assertSame('<p><span q="">a</span></p>', Carve::render('[a]{q}'));

        $options = ['extensions' => [$bundle]];
        $codes = static fn (string $source): array => array_map(
            static fn ($diagnostic): string => $diagnostic->code->value,
            Carve::lint($source, Opts::of($options)),
        );
        $this->assertNotContains('semantic-attribute-value-ignored', $codes("[a]{q cite=source}\n"));
        $this->assertContains('semantic-attribute-value-ignored', $codes("[a]{cite=source}\n"));
    }

    public function testSemanticQuoteLintFollowsCustomLayerOrder(): void
    {
        $definition = new ExtensionDefinition('example.quote', '1', semanticKeys: [
            new SemanticKey('abbr', 'title'), new SemanticKey('time', 'datetime'), new SemanticKey('kbd'),
            new SemanticKey('q'), new SemanticKey('cite'),
        ]);
        $options = ['extensions' => [$definition]];
        $source = "[x]{q cite=source}\n";
        $this->assertSame('<p><cite><q>x</q></cite></p>', Carve::render($source, Opts::of($options)));
        $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, Carve::lint($source, Opts::of($options)));
        $this->assertContains('semantic-attribute-value-ignored', $codes);
    }

    public function testWikilinks(): void
    {
        $this->assertSame(
            '<p><a href="main-page#top" class="wikilink" data-wikilink="Main Page">Main Page</a></p>',
            self::html(':wiki[Main Page#top]', Wikilinks::bundle()),
        );
        $this->assertSame(
            '<p><a href="docs/install-guide" class="wikilink" data-wikilink="docs/Install Guide">the guide</a></p>',
            self::html(':wiki[docs/Install Guide|the guide]', Wikilinks::bundle()),
        );
        $custom = Wikilinks::bundle(urlGenerator: static fn (string $page): string => '/w/' . $page, cssClass: 'a b', newWindow: true);
        $this->assertSame(
            '<p><a href="/w/P" class="a b" data-wikilink="P" target="_blank" rel="noopener">P</a></p>',
            self::html(':wiki[P]', $custom),
        );
        $this->assertSame(
            '<p><a href="/w/P" class="a b" data-wikilink="P" lang="de" target="_blank" rel="noopener">P</a></p>',
            self::html(':wiki[P]{rel=opener TARGET=x data-wikilink=y HREF=/evil lang=de}', $custom),
        );
        $this->assertSame(
            '<p>P</p>',
            self::html(':wiki[P]', Wikilinks::bundle(urlGenerator: static fn (): string => 'javascript:alert(1)')),
        );
        $this->assertSame(
            '<p><a href="a-b-c#x" class="wikilink" data-wikilink="a b c"> y </a> '
            . '<a href="#only" class="wikilink" data-wikilink="">#only</a></p>',
            self::html(':wiki[a *b* `c`#x| y ] :wiki[#only]', Wikilinks::bundle()),
        );
        $this->assertSame('<p><span class="ext-wiki">P</span></p>', Carve::render(':wiki[P]'));
        $node = json_decode(Carve::encodeTree(Carve::parse(':wiki[P]', Opts::of(['extensions' => [Wikilinks::bundle()]]))), true);
        $this->assertSame('inline_extension', $node['children'][0]['children'][0]['type']);
        $this->assertSame('carve.wiki', $node['children'][0]['children'][0]['name']);
    }

    public function testSmartQuotes(): void
    {
        $german = SmartQuotes::bundle('de');
        $this->assertSame('<p>„Hi“ it’s ‚x‘</p>', self::html("\"Hi\" it's 'x'", $german, ['smartTypography' => true]));
        $this->assertSame('<p>"Hi"</p>', self::html('"Hi"', SmartQuotes::bundle('de'), ['smartTypography' => false]));
        $this->assertSame('<p>«a»</p>', self::html('"a"', SmartQuotes::bundle('de_CH')));
        $this->assertSame('<p>«&nbsp;a&nbsp;»</p>', self::html('"a"', SmartQuotes::bundle('fr-CA')));
        $this->assertSame('<p>“a”</p>', self::html('"a"', SmartQuotes::bundle('xx')));
        $this->assertSame('<p>“a!</p>', self::html('"a"', SmartQuotes::bundle(closeDoubleQuote: '!')));
        $this->assertSame(array_keys(SmartQuotes::LOCALES), SmartQuotes::locales());
        $this->assertTrue(SmartQuotes::isLocaleSupported('de-AT'));
        $this->assertFalse(SmartQuotes::isLocaleSupported('xx'));
    }

    public function testListTableAndColorSwatchRenderInBothChannels(): void
    {
        $source = "::: list-table\n- - a\n  - b\n:::\n";
        $html = self::html($source, ListTable::bundle());
        $this->assertStringContainsString('<table>', $html);
        $this->assertSame($html, self::html($source, ListTable::bundle(), ['mode' => 'static']));
        $this->assertStringContainsString('swatch-chip', self::html(':color[#f00]', ColorSwatch::bundle(), ['mode' => 'static']));
        $chipOnly = self::html(':color[#f00]', ColorSwatch::bundle(position: SwatchPosition::None));
        $this->assertStringContainsString('swatch-chip-only', $chipOnly);
    }

    public function testListTableSpansHeadersAndColumns(): void
    {
        $source = "{header-rows=1 widths=\"30,70\" aligns=\"left,right\"}\n::: list-table \"Cap\"\n"
            . "- - H1\n  - H2\n- - a\n  - <\n- - ^\n  - c\n:::\n";
        $this->assertSame(
            "<table>\n  <caption>Cap</caption>\n  <colgroup>\n    <col style=\"width: 30%;\">\n"
            . "    <col style=\"width: 70%;\">\n  </colgroup>\n"
            . "  <thead>\n    <tr><th scope=\"col\" style=\"text-align: left;\">H1</th>"
            . "<th scope=\"col\" style=\"text-align: right;\">H2</th></tr>\n"
            . "  </thead>\n  <tbody>\n    <tr><td colspan=\"2\" style=\"text-align: left;\">a</td></tr>\n"
            . "    <tr><td style=\"text-align: left;\">^</td><td style=\"text-align: right;\">c</td></tr>\n  </tbody>\n</table>",
            self::html($source, ListTable::bundle()),
        );
    }

    public function testColorSwatchOptionsAndContrast(): void
    {
        $this->assertSame(
            '<p><span class="swatch-label" style="background:#ffffff;color:#000">#ffffff</span></p>',
            self::html(':color[#ffffff]{contrast}', ColorSwatch::bundle()),
        );
        $this->assertSame('<p>javascript</p>', self::html(':color[javascript]', ColorSwatch::bundle()));
        $this->assertSame('<p>red;}x{}</p>', self::html(':color[red;}x{}]', ColorSwatch::bundle()));
        $this->assertSame(
            '<p>A nope and <span class="k">banana</span> dot.</p>',
            self::html("A :color[nope] and :color[banana]{.k} dot.\n", ColorSwatch::bundle()),
        );
    }

    /**
     * C2-X-035, C2-X-074: a value that is no color keeps the language and the direction of its node.
     */
    #[DataProvider('colorFallbacks')]
    public function testColorFallbackKeepsLanguageAndDirection(string $source, string $expected): void
    {
        $this->assertSame($expected, self::html($source, ColorSwatch::bundle()));
    }

    /**
     * C2-X-035: the field `dir` of a supplied node reaches the span as well, alone and beside a language.
     */
    public function testColorFallbackKeepsASuppliedDirection(): void
    {
        $options = Opts::of(['extensions' => [ColorSwatch::bundle()]]);
        $tree = (string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'carve.colorSwatch', 'version' => '1', 'required' => false, 'slots' => ['value']]],
            'children' => array_map(static fn (array $fields): array => [
                'type' => 'paragraph',
                'children' => [
                    [
                        'type' => 'inline_extension',
                        'name' => 'carve.colorSwatch',
                        'version' => '1',
                        'children' => [],
                        'props' => ['value' => 'nope'],
                        'slots' => ['value' => [['type' => 'text', 'value' => 'nope']]],
                        'fallback' => [['type' => 'text', 'value' => 'nope']],
                    ] + $fields,
                ],
            ], [['dir' => 'rtl'], ['lang' => 'de', 'dir' => 'rtl']]),
        ]);

        $this->assertSame(
            "<p><span dir=\"rtl\">nope</span></p>\n<p><span lang=\"de\" dir=\"rtl\">nope</span></p>",
            Carve::render(Carve::decodeTree($tree, $options), $options),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function colorFallbacks(): array
    {
        return [
            'language' => [':color[nope]{:fr}', '<p><span lang="fr">nope</span></p>'],
            'empty language' => [':color[nope]{:}', '<p><span lang="">nope</span></p>'],
            'direction' => [':color[nope]{dir=rtl}', '<p><span dir="rtl">nope</span></p>'],
            'language and class' => [':color[nope]{.k :fr}', '<p><span class="k" lang="fr">nope</span></p>'],
            'none' => [':color[nope]{}', '<p>nope</p>'],
        ];
    }

    public function testDocumentTransforms(): void
    {
        $defaults = Transforms::defaultAttributes(
            new DefaultAttributes(NodeType::Heading, new Attributes('x', ['h'], [['data-a', '1']])),
            new DefaultAttributes(NodeType::CodeBlock, new Attributes(classes: ['c'])),
        );
        $this->assertSame(
            "<h1 id=\"own\" class=\"h\" data-a=\"2\">H</h1>\n<pre class=\"c\"><code>x\n</code></pre>",
            self::transformed("{#own data-a=2}\n# H\n\n```\nx\n```\n", $defaults, ['sections' => false]),
        );
        $this->assertSame(
            "<p>a\tb <code>c    d</code></p>\n<pre><code>    x\n</code></pre>",
            self::transformed("a\tb `c\td`\n\n```\n\tx\n```\n", Transforms::tabNormalize(4)),
        );
        $this->assertSame("<pre><code>  x\n</code></pre>", self::transformed("```\n\tx\n```\n", Transforms::tabNormalize()));
        $this->assertSame(
            '<p>a (two <strong>b</strong>) c</p>',
            self::transformed("a^[two *b*] c\n", Transforms::inlineFootnotesToParentheses()),
        );
        $tree = Carve::parse("a^[n]\n");
        $before = Carve::encodeTree($tree);
        Carve::renderWithDocumentTransforms($tree, Transforms::inlineFootnotesToParentheses()->transforms());
        $this->assertSame($before, Carve::encodeTree($tree));
        $this->expectException(InvalidArgumentException::class);
        Transforms::tabNormalize(-1);
    }

    public function testAHostReplacesABundledRenderer(): void
    {
        $this->assertSame('<x>', Carve::render("::: details\nx\n:::\n", Opts::of([
            'extensions' => [Details::bundle()],
            // carve#7839 ruling B: a renderer returns structured output; raw HTML needs trustedRaw.
            'renderers' => ['carve.details' => new TrustedRawRenderer(static fn (): OutputNode => new Raw('<x>'))],
        ])));
    }

    public function testInvalidSemanticKeysAreRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessageMatches('/semantic keys/');
        Carve::render('a', Opts::of(['extensions' => [new ExtensionDefinition('a.b', '1', semanticKeys: [new SemanticKey('samp')])]]));
    }

    public function testAuthoredValueWithADeniedSchemeIsWrittenEmpty(): void
    {
        // carve-js#5647, C2-H-161: an authored value on an extension element passes the core renderer's tests.
        $this->assertSame(
            '<p>X <a href="page" class="wikilink" data-wikilink="Page" title="">Page</a> Y</p>' . "\n"
            . '<p>Z <span class="spoiler" title="">s</span></p>' . "\n" . '<p><strong title="">c</strong></p>',
            self::html(
                "X :wiki[Page]{title=\"javascript:x\"} Y\n\nZ :spoiler[s]{title=\"javascript:x\"}\n\n*c*{title=\"javascript:x\"}\n",
                Bundle::merge(Wikilinks::bundle(), Spoiler::bundle()),
            ),
        );
        $this->assertSame(
            '<p><a href="p" class="wikilink" data-wikilink="P" data-x="" title="a: b">P</a></p>',
            self::html(":wiki[P]{data-x=\"vbscript:y\" title=\"a: b\"}\n", Wikilinks::bundle()),
        );
        $this->assertStringStartsWith(
            '<details title="" lang="en">',
            self::html("{title=\"JavaScript:x\" lang=\"en\"}\n::: details\nx\n:::\n", Details::bundle()),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function repeatedClassProvider(): array
    {
        return [
            'details' => ["{.c1 .c2 .c1}\n::: details \"T\"\nb\n:::\n", '<details class="c1 c2">'],
            'spoiler block' => ["{.spoiler .x .x}\n::: spoiler\nb\n:::\n", '<details class="spoiler x">'],
            'spoiler inline' => [":spoiler[a]{.x .spoiler .x}\n", '<span class="spoiler x">'],
            'wikilink' => [":wiki[P]{.a .wikilink .a}\n", '<a href="p" class="wikilink a"'],
            'color swatch' => [":color[#f00]{.a .a}\n", '<span class="swatch a">'],
            'list table' => ["{.a .a}\n::: list-table\n- - a\n  - b\n:::\n", '<table class="a">'],
        ];
    }

    /**
     * C2-H-012: a class that occurs more than once is written once, at its first place.
     */
    #[DataProvider('repeatedClassProvider')]
    public function testRepeatedClassIsWrittenOnce(string $source, string $element): void
    {
        $bundle = Bundle::merge(Details::bundle(), Spoiler::bundle(), Wikilinks::bundle(), ColorSwatch::bundle(), ListTable::bundle());
        $this->assertStringContainsString($element, self::html($source, $bundle));
    }
}
