<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-044: an id `nextId()` returns with written suffixes reserves each written id, as carve-js does. The host writes
 * structured output in XHTML syntax when the render asks for it.
 */
final class HostIdsAndXhtmlTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "::: ids\n:::\n\n::: box\n:::\n";

    /**
     * @return array<string, array{bool, string}>
     */
    public static function renders(): array
    {
        return [
            'html' => [false, "<p>g-1 g-1-3 g-1-4</p>\n<input type=\"checkbox\" checked>"],
            'xhtml' => [true, "<p>g-1 g-1-3 g-1-4</p>\n<input type=\"checkbox\" checked=\"\" />"],
        ];
    }

    #[DataProvider('renders')]
    public function testTypedPath(bool $xhtml, string $expected): void
    {
        $options = new Options(extensions: self::definitions());
        self::assertSame($expected, Carve::render(self::SOURCE, $options, new PhpRender(xhtml: $xhtml)));
    }

    #[DataProvider('renders')]
    public function testRenderWithDiagnostics(bool $xhtml, string $expected): void
    {
        $options = new Options(extensions: self::definitions());
        self::assertSame($expected, Carve::renderWithDiagnostics(self::SOURCE, $options, new PhpRender(xhtml: $xhtml))->html);
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function definitions(): array
    {
        $ids = static fn (Node $node, RenderHost $host): OutputNode => new Element('p', [], [
            new Text($host->nextId('g', ['-2']) . ' ' . $host->nextId('g-1') . ' ' . $host->nextId('g-1')),
        ]);
        $box = static fn (Node $node, RenderHost $host): OutputNode => new Element(
            'input',
            [new Attribute('type', 'checkbox'), new Attribute('checked', true)],
        );

        return [
            new ExtensionDefinition(
                'x.ids',
                '1',
                matcher: new Matcher(BlockExtensionForm::Div, 'ids'),
                transform: self::claim('x.ids'),
                renderer: $ids,
            ),
            new ExtensionDefinition(
                'x.box',
                '1',
                matcher: new Matcher(BlockExtensionForm::Div, 'box'),
                transform: self::claim('x.box'),
                renderer: $box,
            ),
        ];
    }

    private static function claim(string $name): Closure
    {
        return static fn (Claim $claim): BlockExtension => new BlockExtension(
            children: [],
            name: $name,
            fallback: [$claim->typedNode()],
            version: '1',
        );
    }
}
