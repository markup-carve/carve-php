<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Export\Exports;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Node;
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
        self::assertSame('<div id="v" class="ext-a first last" k="v">x <strong>y</strong></div>', Engine::render($source));
        self::assertSame(Engine::toJson($source), Engine::encodeTree(Engine::decodeTree(Engine::toJson($source))));
    }

    public function testKeepsLazyLinesInTheirParagraphAndWritesAParagraphOpenerSafely(): void
    {
        self::assertSame('paragraph', self::blocks("p\n::a[x]\n")[0]['type']);
        $text = [

            'type' => 'document',
            'astVersion' => '2.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '::a[x]']]],
            ],
        ];
        $output = Engine::writeWithDiagnostics($text);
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
        self::assertStringContainsString('"type":"leaf_extension"', Engine::toJson($source));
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
        $broken = Engine::writeWithDiagnostics(self::leaf([['type' => 'text', 'value' => "x\ny"]]));
        self::assertContains('field-unspellable', self::codes($broken->diagnostics));
        $bracketed = Engine::writeWithDiagnostics(self::leaf([['type' => 'text', 'value' => '[x]y]']]));
        self::assertSame("::a[[x]y\\]]\n", $bracketed->source);
        self::assertSame([], $bracketed->diagnostics);
    }

    public function testPairsLabelBracketsAcrossTextNodesAndEscapesOnlyWhatWouldBreakTheLine(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        self::assertSame("::a[x\\[y]\n", Engine::write(self::leaf([$text('x[y')])));
        $strong = ['type' => 'strong', 'children' => [$text('y')]];
        self::assertSame("::a[x[*y*]]\n", Engine::write(self::leaf([$text('x['), $strong, $text(']')])));
        self::assertSame("::a[\\[x\\](y)]\n", Engine::write(self::leaf([$text('[x](y)')])));
        foreach ([[$text('x[y')], [$text('[x](y)')]] as $children) {
            $expected = [['children' => $children, 'name' => 'a', 'type' => 'leaf_extension']];
            self::assertSame($expected, self::blocks(Engine::write(self::leaf($children))));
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
        $output = Engine::writeWithDiagnostics($tree);
        self::assertSame("::a[x *y*]{.wide}\n", $output->source);
        self::assertSame([], $output->diagnostics);
        self::assertSame(
            [],
            Engine::writeWithDiagnostics($tree, null, ['extensions' => [self::definition()]])->diagnostics,
        );
    }

    public function testAClaimedLeafWhoseLabelReadsLikeABlockOpenerWritesBack(): void
    {
        foreach (["::a[# hi]\n", "::a[- item]\n"] as $source) {
            $output = Engine::writeWithDiagnostics(self::tree($source, ['extensions' => [self::definition()]]));
            self::assertSame($source, $output->source);
            self::assertSame([], $output->diagnostics);
        }
    }

    public function testImportsADivWithAnExtClassAndInlineContentAsALeaf(): void
    {
        $result = Engine::importDocument('<div class="ext-a wide">x <strong>y</strong></div>', ['from' => 'html']);
        $node = $result->document['children'][0] ?? null;
        self::assertIsArray($node);
        self::assertSame('leaf_extension', $node['type'] ?? null);
        self::assertSame('a', $node['name'] ?? null);
        self::assertSame(['classes' => ['wide']], $node['attrs'] ?? null);
        self::assertSame('<div class="ext-a wide">x <strong>y</strong></div>', Engine::render($result->source));
        $div = Engine::importDocument(
            '<div class="ext-a"><p>x</p></div>',
            ['from' => 'html'],
        )->document['children'][0] ?? null;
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
        self::assertSame($source, Engine::format($source));
        self::assertSame($source, Engine::write(Engine::parse($source)));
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
        self::assertSame($source, Engine::format($source));
    }

    public function testExportsTheLabelAsAParagraphInsteadOfDroppingIt(): void
    {
        $tree = Engine::parse("::a[x *y*]\n\n::b[]\n");
        self::assertSame("x **y**\n", Exports::run('markdown', $tree, [])->output);
        self::assertSame("x y\n", Exports::run('plain', $tree, [])->output);
        self::assertStringContainsString('x ', Exports::run('ansi', $tree, [])->output);
    }

    public function testLintsTheInlineContentOfItsLabel(): void
    {
        self::assertContains('unresolved-footnote', self::codes(Engine::lint("::a[see [^n]]\n")));
    }

    public function testReadsBackATreeWhoseLabelNestsToTheInlineDepthCap(): void
    {
        $source = '::a[' . str_repeat('{*', 200) . 'x' . str_repeat('*}', 200) . "]\n";
        $json = Engine::encodeTree(Engine::parse($source));
        self::assertSame($json, Engine::encodeTree(Engine::decodeTree($json)));
    }

    private static function definition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'test.leaf',
            '1',
            matcher: ['form' => 'leaf', 'name' => 'a'],
            transform: static function (Claim $claim): ?Node {
                if ($claim->form !== 'leaf') {
                    return null;
                }
                $core = new Node('leaf_extension', $claim->node->children ?? []);
                $core->f['name'] = $claim->name;
                $node = new Node('block_extension', []);
                $node->f = ['name' => 'test.leaf', 'version' => '1', 'fallback' => [$core]];

                return $node;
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
            'astVersion' => '2.0',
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
        $tree = json_decode(Engine::toJson($source, $options), true, 512, JSON_THROW_ON_ERROR);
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
        return array_map(static fn (Diagnostic $d): string => $d->code, $diagnostics);
    }
}
