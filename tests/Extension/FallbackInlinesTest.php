<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimTransform;
use MarkupCarve\Carve\Extension\EngineTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6784: a readonly transform hands the claimed inline content to its fallback with `Claim::fallbackInlines()`,
 * which lowers each core inline extension to its span (C2-X-022, C2-A-124) as the engine pass does.
 */
final class FallbackInlinesTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function sources(): array
    {
        return [
            'core extension' => [":product[a :color[#f00]]\n"],
            'with attributes' => [":product[x :k[y]{#i .c key=v} z]\n"],
            'nested core extensions' => [":product[:a[b :c[d]] e]\n"],
            'inside emphasis' => [":product[*a :b[c]*]\n"],
            'inside a link and a note' => [":product[[l :d[e]](u) ^[n :f[g]]]\n"],
            'qualified name kept' => [":product[plain]\n"],
            'empty' => [":product[]\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testTheReadonlyFallbackRendersAsTheEngineFallback(string $source): void
    {
        $readonly = new Options(extensions: [
            self::definition(static fn (Claim $claim): InlineExtension => new InlineExtension(
                children: [],
                name: 'shop.product',
                version: '1',
                fallback: $claim->fallbackInlines(),
)),
        ]);
        $engine = new Options(extensions: [
            self::definition(new EngineTransform(static function (Claim $claim): Node {
                $node = new Node('inline_extension', []);
                $node->f = ['name' => 'shop.product', 'version' => '1', 'fallback' => $claim->engineNode->children ?? []];

                return $node;
            })),
        ]);

        self::assertSame(Carve::render($source, $engine), Carve::render($source, $readonly));
        self::assertSame(Carve::format($source, $engine), Carve::format($source, $readonly));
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
        return new ExtensionDefinition('shop.product', '1', matcher: ['form' => 'inline', 'name' => 'product'], transform: $transform);
    }
}
