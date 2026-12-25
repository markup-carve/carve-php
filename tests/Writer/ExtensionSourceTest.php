<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Test\Support\WriterGate;
use MarkupCarve\Carve\Writer\ExtensionSource;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\State;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ExtensionSourceTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, string, array<string>}>
     */
    public static function blockCases(): array
    {
        return [
            'C2-X-027 colon-run div' => [['form' => 'div', 'name' => 'foo', 'body' => "a\n"], "::: foo\na\n:::\n", []],
            'C2-X-027 empty div body' => [['form' => 'div', 'name' => 'foo', 'body' => ''], "::: foo\n\n:::\n", []],
            'C2-X-027 admonition name' => [['form' => 'div', 'name' => 'note', 'body' => "a\n"], "::: note\na\n:::\n", []],
            'C2-X-027 longer run than a div inside' => [
                ['form' => 'div', 'name' => 'tabs', 'body' => "::: tab \"A\"\nB\n:::\n"],
                ":::: tabs\n::: tab \"A\"\nB\n:::\n::::\n",
                [],
            ],
            'C2-X-027 fence' => [['form' => 'fence', 'name' => 'php', 'body' => "x\n"], "```php\nx\n```\n", []],
            'C2-X-023 a fence body without its line end reads back as another value' => [
                ['form' => 'fence', 'name' => 'php', 'body' => 'x'],
                "F\n",
                ['structure-unspellable'],
            ],
            'C2-X-023 a body that is not canonical' => [
                ['form' => 'div', 'name' => 'foo', 'body' => "-   a\n"],
                "F\n",
                ['structure-unspellable'],
            ],
            'C2-X-025 a raw format name' => [['form' => 'fence', 'name' => '=html', 'body' => "x\n"], "F\n", ['structure-unspellable']],
        ];
    }

    /**
     * @param array<string, string> $source
     * @param string $expected
     * @param array<string> $codes
     *
     * @return void
     */
    #[DataProvider('blockCases')]
    public function testBlockSourceForm(array $source, string $expected, array $codes): void
    {
        $result = Writer::writeWithDiagnostics(self::doc([
            [
                'type' => 'block_extension',
                'name' => 'org.example.k',
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'F']]]],
                'source' => $source,
            ],
        ]));

        $this->assertSame($expected, $result->source);
        $this->assertSame($codes, $result->codes());
    }

    public function testInlineSourceForm(): void
    {
        $node = static fn (array $source): array => self::doc([
            [

                'type' => 'paragraph',
                'children' => [
                    ['type' => 'text', 'value' => 'x '],
                    [
                        'type' => 'inline_extension',
                        'name' => 'org.example.k',
                        'version' => '1',
                        'children' => [],
                        'fallback' => [['type' => 'text', 'value' => 'F']],
                        'source' => $source,
                    ],
                ],
            ],
        ]);

        // C2-X-027
        $this->assertSame("x :kbd[A *b*]\n", Carve::write(Opts::document($node(['form' => 'inline', 'name' => 'kbd', 'body' => 'A *b*']))));
        // C2-X-028: a qualified name is no inline extension name of the core.
        $result = Writer::writeWithDiagnostics($node(['form' => 'inline', 'name' => 'org.x', 'body' => 'A']));
        $this->assertSame("x F\n", $result->source);
        $this->assertSame(['structure-unspellable'], $result->codes());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function parsedInlineCases(): array
    {
        return [
            'wiki and cite with attributes' => [":wiki[Page] and :cite[doe]{locator=\"p. 4\"}\n"],
            'emphasis in the body' => [":wiki[*a* /b/] x\n"],
            'escaped bracket in the body' => [":wiki[a \\] b]\n"],
            'two keys' => [":cite[doe; roe]\n"],
            'inside a link' => ["[:wiki[Page]](u)\n"],
        ];
    }

    /**
     * C2-X-023, C2-X-026: a parsed inline extension records its body, and a writer without the extension writes it back
     * with no loss.
     */
    #[DataProvider('parsedInlineCases')]
    public function testParsedInlineSourceFormWritesItsBody(string $source): void
    {
        $tree = Carve::parse($source, Opts::of(['extensions' => ['carve.wiki', 'carve.cite']]));
        $result = Carve::writeWithDiagnostics($tree);
        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
        $withExtensions = Carve::writeWithDiagnostics($tree, Opts::of(['extensions' => ['carve.wiki', 'carve.cite']]));
        $this->assertSame($source, $withExtensions->source);
        $this->assertSame([], $withExtensions->codes());
    }

    public function testC2X049TabsRecordWithoutSlotsIsRefused(): void
    {
        $source = ":::: tabs\n::: tab \"A\"\nB\n:::\n::::\n";
        $tree = WriterGate::tree($source);
        $tree['children'][0] = [
            'type' => 'block_extension',
            'name' => 'carve.tabs',
            'version' => '1',
            'children' => [],
            'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'F']]]],
            'source' => ['form' => 'div', 'name' => 'tabs', 'body' => "::: tab \"A\"\nB\n:::\n"],
        ];

        // A tabs record without its slots is no tree a readonly node holds, so the writer refuses it (carve-php#6658).
        $this->expectException(CarveTreeError::class);
        Writer::writeWithDiagnostics($tree, null, ['extensions' => [Tabs::bundle()]]);
    }

    public function testWriteBlocks(): void
    {
        // C2-X-026
        $this->assertSame('', Writer::writeBlocks([]));
        $blocks = WriterGate::tree("= A\n\n-   b\n")['children'];
        $this->assertSame("= A\n\n- b\n", Writer::writeBlocks(is_array($blocks) ? $blocks : []));
    }

    public function testTabsSourceUsesDocumentLinkKeys(): void
    {
        foreach (['see [r0].', '\\[r0] lit'] as $body) {
            $source = "[r0]: http://x/0\n\n:::: tabs\n::: tab \"T0\"\n$body\n:::\n::::\n";
            $result = Writer::formatWithDiagnostics($source, ['extensions' => ['carve.tabs']]);
            $this->assertSame($source, $result->source);
            $this->assertSame([], $result->codes());
            $again = Writer::formatWithDiagnostics($result->source, ['extensions' => ['carve.tabs']]);
            $this->assertSame($source, $again->source);
            $this->assertSame([], $again->codes());
        }
    }

    public function testRepeatedExtensionReadBackParsesOnlyOncePerDocument(): void
    {
        $text = ":::: tabs\n::: tab \"T0\"\nsee [r0].\n:::\n::::\n";
        $source = "[r0]: http://x/0\n\n" . $text;
        $parsed = Carve::parse($source, Opts::of(['extensions' => ['carve.tabs']]), false);
        $node = ReadonlyTree::document((new ReadonlyInput())->tree($parsed))->children[1] ?? null;
        if ($node === null) {
            self::fail('Expected a tabs extension');
        }
        $state = new State([], false, false);
        $state->labels = ['r0' => true];
        $state->extensions = ['carve.tabs'];

        for ($i = 0; $i < 200; ++$i) {
            self::assertTrue(ExtensionSource::readsBack($node, $text, $state->extensions, $state));
        }
        self::assertSame(2, $state->extensionReadBackParses);
    }

    public function testInlineExtensionBesideDefinitionKeepsItsSource(): void
    {
        $source = "[r0]: http://x/0\n\n:wiki[Page]\n";
        $tree = Carve::parse($source, Opts::of(['extensions' => ['carve.wiki']]));
        $result = Carve::writeWithDiagnostics($tree, Opts::of(['extensions' => ['carve.wiki']]));
        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
    }

    public function testTabsShortcutWithEscapedReferenceKeyKeepsItsSource(): void
    {
        $source = "[a\\\\b]: /u\n\n:::: tabs\n::: tab \"T\"\nsee [a\\\\b].\n:::\n::::\n";
        $result = Writer::formatWithDiagnostics($source, ['extensions' => ['carve.tabs']]);
        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
    }

    public function testIncludedTabsUseDefinitionsOfTheirOwnFile(): void
    {
        $resolver = static fn (): array => [
            'text' => ":::: tabs\n::: tab \"T\"\n[r] lit\n:::\n::::\n",
            'id' => 'child',
        ];
        $tree = json_decode(Carve::encodeTree(Carve::parse("[r]: /u\n\n{{ child }}\n", Opts::of([
            'includes' => $resolver,
            'extensions' => ['carve.tabs'],
        ]))), true);
        $source = $tree['children'][1]['children'][0]['source']['body'];
        $this->assertSame("::: tab \"T\"\n[r] lit\n:::\n", $source);
    }

    /**
     * C2-X-023, C2-X-049 (carve#8460): a matcher of another extension does not test the source of this one.
     */
    public function testUnrelatedMatcherKeepsTheSource(): void
    {
        $inline = [
            'type' => 'inline_extension',
            'name' => 'org.example.k',
            'version' => '1',
            'children' => [],
            'fallback' => [],
            'source' => ['form' => 'inline', 'name' => 'k', 'body' => 'ok'],
        ];
        $fence = [
            'type' => 'block_extension',
            'name' => 'org.example.k',
            'version' => '1',
            'children' => [],
            'fallback' => [],
            'source' => ['form' => 'fence', 'name' => 'k', 'body' => "x\n"],
        ];
        foreach ([[], ['carve.tabs'], ['carve.wiki', 'carve.details']] as $extensions) {
            $result = Writer::writeWithDiagnostics(
                self::doc([['type' => 'paragraph', 'children' => [$inline]], $fence]),
                null,
                ['extensions' => $extensions],
            );
            $this->assertSame(":k[ok]\n\n```k\nx\n```\n", $result->source);
            $this->assertSame([], $result->codes());
        }
        // The registered owner still tests the claim: this source is claimed with another target.
        $inline['name'] = 'carve.wiki';
        $inline['source']['name'] = 'wiki';
        $tree = self::doc([['type' => 'paragraph', 'children' => [$inline]]]);
        $tree['extensions'][0]['name'] = 'carve.wiki';
        $this->assertSame(['structure-unspellable'], Writer::writeWithDiagnostics($tree, null, ['extensions' => ['carve.wiki']])->codes());
    }

    /**
     * C2-X-024, C2-X-049: a transform that declines a language claims no source beside one.
     */
    public function testTheClaimIsTestedWithTheLanguage(): void
    {
        $definition = new ExtensionDefinition(
            'org.example.k',
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, 'k'),
            transform: new ClosureTransform(static function (Claim $claim): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock && ($fence->lang === null || $fence->attrs?->classes === ['translate'])
                    ? new BlockExtension([], 'org.example.k', [$fence], '1') : null;
            }),
        );
        $options = new Options(extensions: [$definition]);
        $tree = json_decode(Carve::encodeTree(Carve::parse("```k\nx\n```\n", $options)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        $this->assertSame([], Writer::writeWithDiagnostics($tree, null, ['extensions' => [$definition]])->codes());
        $tree['children'][0]['lang'] = 'de';
        $this->assertSame(
            ['structure-unspellable'],
            Writer::writeWithDiagnostics($tree, null, ['extensions' => [$definition]])->codes(),
        );
        $source = "{.translate :de}\n```k\nx\n```\n";
        $this->assertSame($source, Carve::format($source, $options));
    }

    /**
     * C2-X-049 (#7674): a transform that needs the class or the caption of its fence claims what the writer writes.
     *
     * @param string $source
     */
    #[TestWith(["{.translate}\n```k\nx\n```\n"])]
    #[TestWith(["```k\nx\n```\n^ A *b*\n"])]
    #[TestWith(["{.other}\n```k\nx\n```\n^ c\n"])]
    public function testTheClaimIsTestedWithAttributesAndCaption(string $source): void
    {
        $definition = new ExtensionDefinition(
            'org.example.k',
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, 'k'),
            transform: new ClosureTransform(static function (Claim $claim): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock && ($fence->attrs?->classes === ['translate'] || $fence->caption !== null)
                    ? new BlockExtension([], 'org.example.k', [$fence], '1') : null;
            }),
        );
        $result = Carve::formatWithDiagnostics($source, new Options(extensions: [$definition]));

        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
    }

    public function testTheLeafIsTestedAsWritten(): void
    {
        $definition = new ExtensionDefinition(
            'org.example.k',
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Leaf, 'k'),
            transform: new ClosureTransform(static function (Claim $claim): ?BlockExtension {
                $leaf = $claim->typedNode();

                return $leaf instanceof LeafExtension && $leaf->pos?->startLine === $leaf->pos?->endLine
                    ? new BlockExtension([], 'org.example.k', [], '1') : null;
            }),
        );
        $source = "::k[x]{:de}\n";
        $this->assertSame($source, Carve::format($source, new Options(extensions: [$definition])));
    }

    /**
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private static function doc(array $children): array
    {
        return [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'org.example.k', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => $children,
        ];
    }
}
