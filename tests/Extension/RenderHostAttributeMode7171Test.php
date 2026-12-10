<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\AttributeMode;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Generated\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7171: `RenderHost::attributes()` takes an `AttributeMode` for the `block` and `bare` of C2-X-033.
 */
final class RenderHostAttributeMode7171Test extends TestCase
{
    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Extension\AttributeMode, 1: string|null, 2: string}>
     */
    public static function modes(): array
    {
        return [
            'inline' => [AttributeMode::Inline, null, '<section id="c" class="k"></section>'],
            'block' => [AttributeMode::Block, null, '<section id="c" class="k" data-source-line="3"></section>'],
            'bare' => [AttributeMode::Bare, null, '<section data-source-line="3"></section>'],
            'block with style' => [
                AttributeMode::Block,
                'color: red',
                '<section id="c" class="k" style="color: red" data-source-line="3"></section>',
            ],
        ];
    }

    #[DataProvider('modes')]
    public function testEachModeGivesItsAttributes(AttributeMode $mode, ?string $style, string $html): void
    {
        $definition = new ExtensionDefinition(
            'shop.card',
            '1',
            matcher: new Matcher(ClaimForm::Div, 'card'),
            transform: static function (Claim $claim): ?BlockExtension {
                $core = $claim->typedNode();

                return $core instanceof Div
                    ? new BlockExtension([], 'shop.card', $core->children, '1', attrs: $core->attrs, pos: $core->pos)
                    : null;
            },
            renderer: static fn (TypedNode $node, RenderHost $host): OutputNode => $node instanceof BlockExtension
                ? new Element('section', $host->attributes($node, $mode, style: $style))
                : new Fragment(),
        );

        self::assertSame(
            "<p data-source-line=\"1\">a</p>\n" . $html,
            Carve::render("a\n\n{#c .k}\n::: card\nb\n:::\n", new Options(extensions: [$definition], sourceLines: true)),
        );
    }
}
