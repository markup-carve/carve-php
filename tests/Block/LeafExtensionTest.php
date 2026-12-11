<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-238, C2-B-239: the leaf extension line `::name[label]{attrs}`, ported from carve-js test/leaf-extension.test.ts
 * and test/leaf-extension-gaps-7287.test.ts.
 */
final class LeafExtensionTest extends TestCase
{
    public function testParsesALabelAndMergesAttributesInSourceOrder(): void
    {
        $source = "{#v .first}\n::a[x *y*]{.last k=v}\n";
        $node = self::blocks($source)[0];
        self::assertSame('leaf_extension', $node['type']);
        self::assertSame('a', $node['name']);
        self::assertSame(['classes' => ['first', 'last'], 'id' => 'v', 'keyValues' => [['k', 'v']]], $node['attrs']);
        self::assertSame(
            [['type' => 'text', 'value' => 'x '], ['children' => [['type' => 'text', 'value' => 'y']], 'type' => 'strong']],
            $node['children'],
        );
        self::assertSame('<div id="v" class="ext-a first last" k="v">x <strong>y</strong></div>', Carve::render(Opts::doc($source)));
        $json = Carve::encodeTree(Carve::parse($source));
        self::assertSame($json, Carve::encodeTree(Carve::decodeTree($json)));
    }

    public function testKeepsLazyLinesInTheirParagraphAndWritesAParagraphOpenerSafely(): void
    {
        self::assertSame('paragraph', self::blocks("p\n::a[x]\n")[0]['type']);
        $text = [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '::a[x]']]],
            ],
        ];
        $output = Carve::writeWithDiagnostics(WriterTree::document($text));
        self::assertSame([], $output->diagnostics);
        self::assertSame("\\:\\:a[x]\n", $output->source);
        self::assertEquals($text['children'], self::blocks($output->source));
        self::assertSame('paragraph', self::blocks("\\::a[x]\n")[0]['type']);
    }

    /**
     * @return array<array{string}>
     */
    public static function containers(): array
    {
        return [["- ::a[x]\n"], ["> ::a[x]\n"], ["::: box\n::a[x]\n:::\n"], ["[^n]: ::a[x]\n"], [":: t\n: ::a[x]\n"]];
    }

    #[DataProvider('containers')]
    public function testOpensInsideABlockContainer(string $source): void
    {
        self::assertStringContainsString('"type":"leaf_extension"', Carve::encodeTree(Carve::parse($source)));
    }

    public function testKeepsALineBlockLineAsText(): void
    {
        $node = self::blocks("::: |\n::a[x]\n:::\n")[0];
        self::assertSame('line_block', $node['type']);
        self::assertSame([['children' => [['type' => 'text', 'value' => '::a[x]']], 'type' => 'line']], $node['children']);
    }

    public function testNestedAndEscapedLabelBracketsAndALineBreakInASuppliedLabel(): void
    {
        self::assertSame('leaf_extension', self::blocks("::a[x [y] \\] z]\n")[0]['type']);
        self::assertSame('paragraph', self::blocks("::a[x] tail\n")[0]['type']);
        $broken = Carve::writeWithDiagnostics(WriterTree::document(self::leaf([['type' => 'text', 'value' => "x\ny"]])));
        self::assertContains('field-unspellable', self::codes($broken->diagnostics));
        $bracketed = Carve::writeWithDiagnostics(WriterTree::document(self::leaf([['type' => 'text', 'value' => '[x]y]']])));
        self::assertSame("::a[[x]y\\]]\n", $bracketed->source);
        self::assertSame([], $bracketed->diagnostics);
    }

    public function testPairsLabelBracketsAcrossTextNodesAndEscapesOnlyWhatWouldBreakTheLine(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        self::assertSame("::a[x\\[y]\n", Carve::write(WriterTree::document(self::leaf([$text('x[y')]))));
        $strong = ['type' => 'strong', 'children' => [$text('y')]];
        self::assertSame("::a[x[*y*]]\n", Carve::write(WriterTree::document(self::leaf([$text('x['), $strong, $text(']')]))));
        self::assertSame("::a[\\[x\\](y)]\n", Carve::write(WriterTree::document(self::leaf([$text('[x](y)')]))));
        foreach ([[$text('x[y')], [$text('[x](y)')]] as $children) {
            $expected = [['children' => $children, 'name' => 'a', 'type' => 'leaf_extension']];
            self::assertSame($expected, self::blocks(Carve::write(WriterTree::document(self::leaf($children)))));
        }
    }

    public function testClaimsALeafAndRetainsItsSourceFormForAReaderWithoutTheMatcher(): void
    {
        $tree = self::tree("::a[x *y*]{.wide}\n", ['extensions' => [self::definition()]]);
        $node = $tree['children'][0];
        self::assertSame('block_extension', $node['type']);
        self::assertSame('test.leaf', $node['name']);
        self::assertSame(['body' => 'x *y*', 'form' => 'leaf', 'name' => 'a'], $node['source']);
        self::assertSame(['classes' => ['wide']], $node['attrs']);
        $output = Carve::writeWithDiagnostics(WriterTree::document($tree));
        self::assertSame("::a[x *y*]{.wide}\n", $output->source);
        self::assertSame([], $output->diagnostics);
        self::assertSame(
            [],
            Carve::writeWithDiagnostics(WriterTree::document($tree), Opts::of(['extensions' => [self::definition()]]), null)->diagnostics,
        );
    }

    public function testAClaimedLeafWhoseLabelReadsLikeABlockOpenerWritesBack(): void
    {
        foreach (["::a[# hi]\n", "::a[- item]\n"] as $source) {
            $output = Carve::writeWithDiagnostics(WriterTree::document(self::tree($source, ['extensions' => [self::definition()]])));
            self::assertSame($source, $output->source);
            self::assertSame([], $output->diagnostics);
        }
    }

    public function testImportsADivWithAnExtClassAndInlineContentAsALeaf(): void
    {
        $result = Carve::importDocument('<div class="ext-a wide">x <strong>y</strong></div>', ...Opts::import(['from' => 'html']));
        $node = ImportTree::array($result)['children'][0] ?? null;
        self::assertIsArray($node);
        self::assertSame('leaf_extension', $node['type'] ?? null);
        self::assertSame('a', $node['name'] ?? null);
        self::assertSame(['classes' => ['wide']], $node['attrs'] ?? null);
        self::assertSame('<div class="ext-a wide">x <strong>y</strong></div>', Carve::render(Opts::doc($result->source)));
        $div = ImportTree::array(Carve::importDocument(
            '<div class="ext-a"><p>x</p></div>',
            ...Opts::import(['from' => 'html']),
        ))['children'][0] ?? null;
        self::assertIsArray($div);
        self::assertSame('div', $div['type'] ?? null);
    }

    /**
     * @return array<array{string}>
     */
    public static function codeSpanBrackets(): array
    {
        return [["::a[[`x]`]\n"], ["::a[`[`]\n"], ["::a[[`x]`]{.c}\n"], ["- ::a[x [`]`]\n"]];
    }

    #[DataProvider('codeSpanBrackets')]
    public function testCountsTheBracketsOfACodeSpanInTheLabelAsTheLineShapeDoes(string $source): void
    {
        self::assertSame($source, Carve::format($source));
        self::assertSame($source, Carve::write(WriterTree::document(Carve::parse($source))));
    }

    /**
     * @return array<array{string}>
     */
    public static function textBrackets(): array
    {
        return [["::a[x\\]]\n"], ["::a[\\[x]\n"], ["::a[[x]]\n"], ["::a[x\\]y\\[z]\n"]];
    }

    #[DataProvider('textBrackets')]
    public function testStillEscapesTheTextBracketsTheShapeWouldCount(string $source): void
    {
        self::assertSame($source, Carve::format($source));
    }

    public function testExportsTheLabelAsAParagraphInsteadOfDroppingIt(): void
    {
        $tree = Carve::parse("::a[x *y*]\n\n::b[]\n");
        self::assertSame("x **y**\n", Carve::writeTo('markdown', $tree));
        self::assertSame("x y\n", Carve::writeTo('plain', $tree));
        self::assertStringContainsString('x ', Carve::writeTo('ansi', $tree));
    }

    public function testLintsTheInlineContentOfItsLabel(): void
    {
        self::assertContains('unresolved-footnote', self::codes(Carve::lint("::a[see [^n]]\n")));
    }

    public function testReadsBackATreeWhoseLabelNestsToTheInlineDepthCap(): void
    {
        $source = '::a[' . str_repeat('{*', 200) . 'x' . str_repeat('*}', 200) . "]\n";
        $json = Carve::encodeTree(Carve::parse($source));
        self::assertSame($json, Carve::encodeTree(Carve::decodeTree($json)));
    }

    private static function definition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'test.leaf',
            '1',
            matcher: new Matcher(BlockExtensionForm::Leaf, 'a'),
            transform: static function (Claim $claim): ?BlockExtension {
                $core = $claim->typedNode();
                if ($claim->form !== BlockExtensionForm::Leaf || !$core instanceof LeafExtension) {
                    return null;
                }

                return new BlockExtension([], 'test.leaf', [new LeafExtension($claim->name, $core->children)], '1');
            },
        );
    }

    /**
     * @param array<mixed> $children
     *
     * @return array<string, mixed>
     */
    private static function leaf(array $children): array
    {
        return [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'leaf_extension', 'name' => 'a', 'children' => $children],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function tree(string $source, array $options = []): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source, Opts::of($options))), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);

        return self::withoutPositions($tree);
    }

    /**
     * @return array<array<string, mixed>>
     */
    private static function blocks(string $source): array
    {
        $children = self::tree($source)['children'];
        self::assertIsArray($children);

        return $children;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function withoutPositions(array $value): array
    {
        unset($value['pos']);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::withoutPositions($item);
            }
        }

        return $value;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function codes(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, $diagnostics);
    }
}
