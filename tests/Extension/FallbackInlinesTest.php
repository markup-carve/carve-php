<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6784: a readonly transform hands the claimed inline content to its fallback with `Claim::fallbackInlines()`,
 * which lowers each core inline extension to its span (C2-X-022, C2-A-124) as the engine pass does.
 */
final class FallbackInlinesTest extends TestCase
{
    /**
     * The HTML is what the engine pass wrote for a fallback of the claimed children as they are.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sources(): array
    {
        return [
            'core extension' => [
                ":product[a :color[#f00]]\n",
                '<p>a <span class="ext-color"><span class="tag"><strong>#f00</strong></span></span></p>',
            ],
            'with attributes' => [
                ":product[x :k[y]{#i .c key=v} z]\n",
                '<p>x <span id="i" class="ext-k c" key="v">y</span> z</p>',
            ],
            'nested core extensions' => [
                ":product[:a[b :c[d]] e]\n",
                '<p><span class="ext-a">b <span class="ext-c">d</span></span> e</p>',
            ],
            'inside emphasis' => [
                ":product[*a :b[c]*]\n",
                '<p><strong>a <span class="ext-b">c</span></strong></p>',
            ],
            'inside a link and a note' => [
                ":product[[l :d[e]](u) ^[n :f[g]]]\n",
                '<p><a href="u">l <span class="ext-d">e</span></a> '
                . "<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></p>\n"
                . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n"
                . "  <hr>\n"
                . "  <ol>\n"
                . "    <li id=\"fn1\">\n"
                . '      <p>n <span class="ext-f">g</span>'
                . "<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                . "    </li>\n"
                . "  </ol>\n"
                . '</section>',
            ],
            'qualified name kept' => [
                ":product[plain]\n",
                '<p>plain</p>',
            ],
            'empty' => [
                ":product[]\n",
                '<p></p>',
            ],
        ];
    }

    #[DataProvider('sources')]
    public function testTheReadonlyFallbackRendersAsTheEngineFallback(string $source, string $html): void
    {
        $readonly = new Options(extensions: [
            self::definition(static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.product',
                version: '1',
                fallback: $claim->fallbackInlines(),
)),
        ]);

        self::assertSame($html, Carve::render($source, $readonly));
        self::assertSame($source, Carve::format($source, $readonly));
    }

    public function testCoreExtensionsAreLoweredAtEveryDepth(): void
    {
        $lowered = null;
        $definition = self::definition(static function (Claim $claim) use (&$lowered): InlineExtension {
            $lowered = $claim->fallbackInlines();

            return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $lowered);
        });
        Carve::parse(":product[*a :b[c]* [l :d[e]](u) ^[n :f[g]]]\n", new Options(extensions: [$definition]));

        self::assertNotNull($lowered);
        foreach ((new NodeWalker(new Paragraph($lowered)))->walk() as $node) {
            self::assertNotInstanceOf(InlineExtension::class, $node);
        }
    }

    public function testTheReproductionOfTheTicket(): void
    {
        $options = new Options(extensions: [
            self::definition(static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.product',
                version: '1',
                fallback: $claim->fallbackInlines(),
)),
        ]);

        self::assertSame(
            '<p>a <span class="ext-color"><span class="tag"><strong>#f00</strong></span></span></p>',
            Carve::render(":product[a :color[#f00]]\n", $options),
        );
    }

    private static function definition(ClaimTransform|Closure $transform): ExtensionDefinition
    {
        $matcher = new Matcher(InlineExtensionForm::Inline, 'product');

        return new ExtensionDefinition('shop.product', '1', matcher: $matcher, transform: $transform);
    }
}
