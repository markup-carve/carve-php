<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\ParentSlot;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (stage C1b-claims): the claim shapes the typed claim pass used to hand to the engine parse. The
 * expected values are the engine parse's at typed-api ed23d785.
 */
final class TypedClaimRefusalsTest extends TestCase
{
    public function testADefinitionWithAParentClaimsAnItemOfThatSlot(): void
    {
        $tree = $this->tree("::: outer\n::: inner\nx\n:::\n:::\n", $this->parented());

        self::assertSame('test.outer', $tree['children'][0]['name']);
        self::assertSame('test.inner', $tree['children'][0]['slots']['items'][0]['name']);
        self::assertSame([], Carve::parseWithDiagnostics("::: outer\n::: inner\nx\n:::\n:::\n", $this->parented())->diagnostics);
    }

    public function testADefinitionWithAParentIsRefusedOutsideThatSlot(): void
    {
        $result = Carve::parseWithDiagnostics("::: inner\nx\n:::\n", $this->parented());
        $codes = array_map(static fn ($d): array => [$d->code->value, $d->path, $d->message], $result->diagnostics);

        self::assertSame(
            [['extension-fallback-rendered', '/children/0', 'Invalid transform of test.inner; the core source node was retained']],
            $codes,
        );
        self::assertSame('div', $this->tree("::: inner\nx\n:::\n", $this->parented())['children'][0]['type']);
    }

    public function testANodeTheTransformBuiltIsResolvedAfterTheClaims(): void
    {
        $box = $this->box(static fn (Div $div): BlockExtension => new BlockExtension(
            [],
            'test.box',
            [new Heading([new Text('Made')], 1), new Paragraph([new Text('n'), new FootnoteRef('n', 'footnote')]), ...$div->children],
            '1',
        ));
        $fallback = $this->tree("::: box\ninside\n:::\n\n[^n]: note\n", $box)['children'][0]['fallback'];

        self::assertSame('Made', $fallback[0]['generatedId']);
        self::assertSame(1, $fallback[1]['children'][1]['number']);
    }

    public function testDivSourceOfReadsTheTitleAndBlocksOfAnyNode(): void
    {
        $sources = [];
        $box = $this->box(static function (Div $div, Claim $claim) use (&$sources): BlockExtension {
            foreach ($div->children as $child) {
                $sources[] = $claim->divSourceOf($child, 'x');
            }

            return new BlockExtension([], 'test.box', $div->children, '1');
        });
        $this->tree("::: box\n> q\n\n``` js \"T *x*\"\ncode\n```\n:::\n", $box);

        self::assertEquals(
            [
                new BlockExtensionSource(BlockExtensionForm::Div, 'x', "q\n"),
                new BlockExtensionSource(BlockExtensionForm::Div, 'x', '', 'T \\*x*'),
            ],
            $sources,
        );
    }

    public function testDivSourceOfANodeWithInlineChildrenIsRefusedAsTheEngineRefusesIt(): void
    {
        $refused = null;
        $box = $this->box(static function (Div $div, Claim $claim) use (&$refused): BlockExtension {
            try {
                $claim->divSourceOf($div->children[0], 'x');
            } catch (CarveTreeError $error) {
                $refused = $error;

                throw $error;
            }

            return new BlockExtension([], 'test.box', $div->children, '1');
        });

        $result = Carve::parseWithDiagnostics("::: box\npara\n:::\n", $box);

        self::assertInstanceOf(CarveTreeError::class, $refused);
        self::assertInstanceOf(Div::class, $result->tree->children[0]);
        self::assertCount(1, $result->diagnostics);
        self::assertSame(
            'The extension test.box transform failed: ' . $refused->getMessage() . '; the core source node was retained',
            $result->diagnostics[0]->message,
        );
    }

    public function testARegisteredRendererResolvesTheSlotsAndNotTheFallback(): void
    {
        $extension = $this->tree("::: details\n# A sec\n:::\n", new Options(extensions: [Name::Details]))['children'][0];

        self::assertArrayNotHasKey('generatedId', $extension['fallback'][0]);
        self::assertSame('A-sec', $extension['slots']['body'][0]['generatedId']);
    }

    public function testAnAbbreviationOutsideTheResolvedViewKeepsItsExpansion(): void
    {
        $source = "*[API]: Application Programming Interface\n\n::: details \"The API\"\n# Head\n\nAn API.\n:::\n";
        $extension = $this->tree($source, new Options(extensions: [Name::Details]))['children'][1];

        self::assertSame('Application Programming Interface', $extension['fallback'][0]['children'][0]['children'][1]['expansion']);
        self::assertArrayNotHasKey('generatedId', $extension['fallback'][1]);
        self::assertSame('Head', $extension['slots']['body'][0]['generatedId']);
    }

    public function testANodeHeldInTheFallbackAndASlotIsResolvedOnlyInTheView(): void
    {
        $extension = $this->tree("::: outer\n::: inner\n# Inner head\n:::\n:::\n", $this->parented(true))['children'][0];
        $inner = $extension['slots']['items'][0];

        self::assertArrayNotHasKey('generatedId', $inner['fallback'][0]);
        self::assertSame('Inner-head', $inner['slots']['body'][0]['generatedId']);
    }

    public function testANodeInTwoSlotsIsClaimedOnlyInTheSlotItsDefinitionNames(): void
    {
        $outer = new ExtensionDefinition(
            'test.outer',
            '1',
            ['other', 'items'],
            matcher: new Matcher(BlockExtensionForm::Div, 'outer'),
            transform: static function (Claim $claim): ?BlockExtension {
                $div = $claim->typedNode();
                if (!$div instanceof Div) {
                    return null;
                }

                $slots = new NodeSlots(['other' => $div->children, 'items' => $div->children]);

                return new BlockExtension([], 'test.outer', $div->children, '1', slots: $slots);
            },
        );
        $options = new Options(extensions: [$outer, $this->parented()->extensions[1]]);
        $source = "::: outer\n::: inner\nx\n:::\n:::\n";
        $result = Carve::parseWithDiagnostics($source, $options);
        $slots = $this->tree($source, $options)['children'][0]['slots'];

        self::assertSame('div', $slots['other'][0]['type']);
        self::assertSame('test.inner', $slots['items'][0]['name']);
        self::assertSame(
            [['extension-fallback-rendered', '/children/0/slots/other/0']],
            array_map(static fn ($d): array => [$d->code->value, $d->path], $result->diagnostics),
        );
    }

    public function testACaptionATransformReusesIsNumberedAtEachPlace(): void
    {
        $box = $this->box(static function (Div $div): BlockExtension {
            $code = $div->children[0];
            self::assertInstanceOf(CodeBlock::class, $code);

            $again = new CodeBlock('y', caption: $code->caption);

            return new BlockExtension([], 'test.box', [new Heading([new Text('H')], 1), $code, $again], '1');
        });
        $fallback = $this->tree("::: box\n``` js\nx\n```\n^ Listing #: a\n:::\n", $box)['children'][0]['fallback'];

        self::assertSame(1, $fallback[1]['caption']['children'][0]['children'][1]['n']);
        self::assertSame(2, $fallback[2]['caption']['children'][0]['children'][1]['n']);
    }

    public function testAHostRenderedClaimWithACaptionedSlotRendersOnTheReadonlyPath(): void
    {
        $fence = new ExtensionDefinition(
            'test.fence',
            '1',
            ['body'],
            matcher: new Matcher(BlockExtensionForm::Fence, 'boxf'),
            transform: static function (Claim $claim): ?BlockExtension {
                $fence = $claim->typedNode();

                $slots = new NodeSlots(['body' => [new Heading([new Text('T')], 2)]]);

                return $fence instanceof CodeBlock ? new BlockExtension([], 'test.fence', [$fence], '1', slots: $slots) : null;
            },
            renderer: self::renderer(),
        );
        $source = "``` boxf\nbody\n```\n^ Cap [^n]\n\n[^n]: fn\n";
        $html = (new ReadonlyHtml())->ofSource($source, new Options(extensions: [$fence]), false);

        self::assertNotNull($html);
        self::assertSame(
            "<figure>\n  <div><section><h2 id=\"T\">T</h2></section></div>\n"
                . "  <figcaption>Cap <a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a></figcaption>\n</figure>\n"
                . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    <li id=\"fn1\">\n"
                . "      <p>fn<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">\u{21A9}</a></p>\n"
                . "    </li>\n  </ol>\n</section>",
            $html->html,
        );
    }

    private function parented(bool $render = false): Options
    {
        $outer = new ExtensionDefinition(
            'test.outer',
            '1',
            ['items'],
            matcher: new Matcher(BlockExtensionForm::Div, 'outer'),
            transform: static fn (Claim $claim): ?BlockExtension => self::slotted($claim, 'test.outer', 'items'),
            renderer: $render ? self::renderer() : null,
        );
        $inner = new ExtensionDefinition(
            'test.inner',
            '1',
            ['body'],
            matcher: new Matcher(BlockExtensionForm::Div, 'inner'),
            parent: new ParentSlot('test.outer', 'items'),
            transform: static fn (Claim $claim): ?BlockExtension => self::slotted($claim, 'test.inner', 'body'),
            renderer: $render ? self::renderer() : null,
        );

        return new Options(extensions: [$outer, $inner]);
    }

    /**
     * The claimed div's blocks as the fallback and as one slot, the same node objects in both.
     */
    private static function slotted(Claim $claim, string $name, string $slot): ?BlockExtension
    {
        $div = $claim->typedNode();

        if (!$div instanceof Div) {
            return null;
        }

        return new BlockExtension([], $name, $div->children, '1', slots: new NodeSlots([$slot => $div->children]));
    }

    /**
     * @param \Closure $build `(Div, Claim): BlockExtension`, the extension node of a claimed `box` div.
     */
    private function box(Closure $build): Options
    {
        return new Options(extensions: [
            new ExtensionDefinition(
                'test.box',
                '1',
                ['body'],
                matcher: new Matcher(BlockExtensionForm::Div, 'box'),
                transform: static function (Claim $claim) use ($build): ?BlockExtension {
                    $div = $claim->typedNode();

                    return $div instanceof Div ? $build($div, $claim) : null;
                },
            ),
        ]);
    }

    private static function renderer(): ClosureRenderer
    {
        return new ClosureRenderer(static function (Node $node, RenderHost $host): OutputNode {
            $sections = [];
            foreach ($node instanceof BlockExtension ? $node->slots->items ?? [] : [] as $list) {
                $sections[] = new Element('section', [], [$host->blocks($list)]);
            }

            return new Element('div', [], $sections);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function tree(string $source, Options $options): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source, $options, false)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);

        return $tree;
    }
}
