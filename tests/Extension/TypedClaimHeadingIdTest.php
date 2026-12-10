<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\EngineOracleOutputs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6864: a heading's generated id reads the claimed inline extension (C2-X-005, C2-H-143), not the core node
 * the claim replaced.
 */
final class TypedClaimHeadingIdTest extends TestCase
{
    use EngineOracleOutputs;

    /**
     * @return array<string, array{string, string}>
     */
    public static function shapes(): array
    {
        return [
            'heading' => ["# H :product[z]\n", 'id="H"'],
            'quote' => ["> # H :product[z]\n", 'id="H"'],
            'list item' => ["- # H :product[z]\n", 'id="H"'],
            'div' => ["::: note\n# H :product[z]\n:::\n", 'id="H"'],
            'suffix freed' => ["# H :product[z]\n\n# H\n", 'id="H-2"'],
            'only the claim' => ["## :product[z]\n\nText\n", '<section id="s">'],
        ];
    }

    #[DataProvider('shapes')]
    public function testTheTypedRenderSlugsTheClaimedNode(string $source, string $id): void
    {
        $calls = 0;
        $options = new Options(extensions: [$this->product($calls)]);
        $engine = $this->engineOutput();
        $calls = 0;

        self::assertSame($engine, Carve::render($source, $options));
        self::assertSame(1, $calls);
        self::assertSame($engine, Carve::render($source, $options));
        self::assertSame($engine, Carve::renderWithDiagnostics($source, $options)->html);
        self::assertStringContainsString($id, $engine);
    }

    public function testTheTypedParseSlugsTheClaimedNode(): void
    {
        $calls = 0;
        $heading = Carve::parse("# H :product[z]\n", new Options(extensions: [$this->product($calls)]))->children[0];

        self::assertInstanceOf(Heading::class, $heading);
        self::assertSame('H', $heading->generatedId);
        self::assertSame(1, $calls);
    }

    private function product(int &$calls): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'shop.product',
            '1',
            matcher: new Matcher(ClaimForm::Inline, 'product'),
            transform: static function (Claim $claim) use (&$calls): InlineExtension {
                $calls++;

                return new InlineExtension(children: [], name: 'shop.product', version: '1', fallback: $claim->fallbackInlines());
            },
            renderer: static fn (InlineExtension $node, RenderHost $host): OutputNode => new Element('i', [], [new Text('i')]),
        );
    }
}
