<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Ast;

use MarkupCarve\Carve\Ast\TreeTypography;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionErrorReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TreeTypographyTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>}>
     */
    public static function stagedCases(): iterable
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/tree-typography.json'), true);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case['locale'], $case['input'], $case['expected'], $case['inputAfter'] ?? $case['input']];
        }
    }

    /**
     * @param string $locale
     * @param array<string, mixed> $input
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $inputAfter
     */
    #[DataProvider('stagedCases')]
    public function testStagedCase(string $locale, array $input, array $expected, array $inputAfter): void
    {
        self::assertSame(self::canonical($expected), self::json(self::typography($input, ['locale' => $locale])));
        self::assertSame($inputAfter, $input);
    }

    public function testGermanLocaleLeavesCallerTreeUntouched(): void
    {
        $input = Engine::decodeTree((string)json_encode(self::tree('"Hallo" -- sagte er...')));
        $before = Engine::encodeTree($input);
        $output = self::typography($input, ['locale' => 'de']);
        self::assertSame('„Hallo“ – sagte er…', self::text($output));
        self::assertSame($before, Engine::encodeTree($input));
        self::assertNotSame($input, $output);
        self::assertSame(self::json($output), self::json(self::typography($output, ['locale' => 'de'])));
        self::assertSame("„Hallo“ – sagte er…\n", Engine::write($output));
        self::assertSame('<p>„Hallo“ – sagte er…</p>', Engine::render($output, ['smartTypography' => false]));
    }

    public function testTypedFacadeLeavesCallerTreeUntouched(): void
    {
        $input = Carve::decodeTree((string)json_encode(self::tree('"Hallo" -- sagte er...')));
        $before = Carve::encodeTree($input);
        $engine = new CarveEngine();
        $output = $engine->smartTypographyTree($input, 'de');
        self::assertSame($before, Carve::encodeTree($input));
        self::assertNotSame($input, $output);
        self::assertSame("„Hallo“ – sagte er…\n", Carve::write($output));
        self::assertSame(Carve::encodeTree($output), Carve::encodeTree($engine->smartTypographyTree($output, 'de')));
    }

    public function testParsedTreeKeepsItsSource(): void
    {
        $parsed = Engine::parse("\\\"Hallo\\\" \\-\\- sagte er\\.\\.\\.\n");
        $before = Engine::encodeTree($parsed);
        $output = self::typography($parsed, ['locale' => 'de']);
        self::assertSame('„Hallo“ – sagte er…', self::text($output));
        self::assertSame($before, Engine::encodeTree($parsed));
    }

    /**
     * @return iterable<array{0: string, 1: string}>
     */
    public static function urlCases(): iterable
    {
        yield ['See https://x.test/a--b?q=... and "done"', 'See https://x.test/a--b?q=... and “done”'];
        yield ['See "https://x.test/a--b"...', 'See “https://x.test/a--b”…'];
        yield ["See https://x.test/o'clock and www.x.test/o'clock", "See https://x.test/o'clock and www.x.test/o'clock"];
        yield ['See xhttps://x.test/a--b', 'See xhttps://x.test/a–b'];
        yield ['See https://x.test/a--b...', 'See https://x.test/a--b…'];
    }

    #[DataProvider('urlCases')]
    public function testUrlTokensStayLiteral(string $input, string $expected): void
    {
        self::assertSame($expected, self::text(self::typography(self::tree($input))));
    }

    /**
     * @return iterable<array{0: array<string>, 1: array<string>|string}>
     */
    public static function splitCases(): iterable
    {
        yield [['See ht', 'tps://x.test/a', '--b?q=...', ' and "done"'], ['See ht', 'tps://x.test/a', '--b?q=...', ' and “done”']];
        yield [['See https://x.test/a--b', '...'], ['See https://x.test/a--b', '…']];
        yield [['https://x.test/a', '..', '.'], 'https://x.test/a…'];
        yield [['https://x.test/a', '....'], 'https://x.test/a.…'];
        yield [['See https://x.test/o', "'clock and ", '"done"'], "See https://x.test/o'clock and “done”"];
        yield [['"done', "'9"], ['“done', '’9']];
    }

    /**
     * @param array<string> $parts
     * @param array<string>|string $expected
     */
    #[DataProvider('splitCases')]
    public function testUrlsSplitAcrossTextNodes(array $parts, array|string $expected): void
    {
        $input = self::paragraph(array_map(static fn (string $value): array => ['type' => 'text', 'value' => $value], $parts));
        $copy = $input;
        $output = self::typography($input);
        self::assertSame($copy, $input);
        $values = array_map(static fn (Node $node): string => $node->f['value'], $output->children[0]->children ?? []);
        self::assertSame($expected, is_string($expected) ? implode('', $values) : $values);
        self::assertSame(self::json($output), self::json(self::typography($output)));
    }

    public function testUrlTypographyIsStableAcrossSplitPositions(): void
    {
        foreach (["See https://x.test/o'clock...", 'See https://x.test/a....', 'See "https://x.test/a"...'] as $value) {
            $expected = self::text(self::typography(self::tree($value)));
            $length = strlen($value);
            for ($split = 1; $split < $length; $split++) {
                $output = self::typography(self::paragraph([
                    ['type' => 'text', 'value' => substr($value, 0, $split)],
                    ['type' => 'text', 'value' => substr($value, $split)],
                ]));
                $joined = implode('', array_map(static fn (Node $node): string => $node->f['value'], $output->children[0]->children ?? []));
                self::assertSame($expected, $joined, $value . ' split at ' . $split);
            }
        }
    }

    public function testLanguageFallbackAndUnitSpacing(): void
    {
        $fallback = self::typography(self::tree('"Hallo"... 45 kW'), ['locale' => 'DE_at']);
        self::assertSame('„Hallo“… 45 kW', self::text($fallback));
        self::assertSame('“Hello”', self::text(self::typography(self::tree('"Hello"'), ['locale' => 'xx'])));
    }

    public function testQuoteGlyphsMatchThePinnedLocaleCatalog(): void
    {
        $catalog = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/typography-locales.json'), true);
        $pinned = [];
        foreach ($catalog['locales'] as $row) {
            $pinned[$row['locale']] = [$row['openDouble'], $row['closeDouble'], $row['openSingle'], $row['closeSingle']];
        }
        $own = SmartQuotes::LOCALES;
        ksort($pinned);
        ksort($own);
        self::assertSame($pinned, $own);
    }

    public function testBoundaryNodes(): void
    {
        $nbsp = self::typography(self::paragraph([
            ['type' => 'text', 'value' => 'Hello'], ['type' => 'non_breaking_space'], ['type' => 'text', 'value' => '"world"'],
        ]));
        self::assertSame('“world”', $nbsp->children[0]->children[2]->f['value'] ?? null);

        $code = self::typography(self::paragraph([
            ['type' => 'code', 'value' => 'x'], ['type' => 'text', 'value' => '"done'], ['type' => 'text', 'value' => "'9"],
        ]));
        self::assertSame(['”done', '’9'], [$code->children[0]->children[1]->f['value'], $code->children[0]->children[2]->f['value']]);

        $smart = self::typography(self::paragraph([
            ['type' => 'smart_punctuation', 'kind' => 'left_double_quote', 'source' => '"', 'glyph' => '“'],
            ['type' => 'text', 'value' => '"abc'],
        ]), ['locale' => 'de']);
        self::assertSame('“', $smart->children[0]->children[0]->f['glyph']);
        self::assertSame('„abc', $smart->children[0]->children[1]->f['value']);
    }

    public function testOnlyBracedCommentsAreTransparent(): void
    {
        $comments = array_fill(0, 1000, ['type' => 'comment', 'form' => 'braced', 'value' => '']);
        $output = self::typography(self::paragraph([
            ['type' => 'text', 'value' => 'a'],
            ...$comments,
            ['type' => 'text', 'value' => '"b'],
        ]));
        self::assertSame('”b', $output->children[0]->children[1001]->f['value']);
        foreach (['braced' => '“word', 'line' => '”word', 'block' => '”word'] as $form => $expected) {
            $output = self::typography(self::paragraph([
                ['type' => 'text', 'value' => ' '],
                ['type' => 'comment', 'form' => $form, 'value' => 'c'],
                ['type' => 'text', 'value' => '"word'],
            ]));
            self::assertSame($expected, $output->children[0]->children[2]->f['value'], $form);
        }
    }

    public function testLiteralGermanQuoteDiffersFromConvertedOpener(): void
    {
        self::assertSame('„“abc', self::text(self::typography(self::tree('„"abc'), ['locale' => 'de'])));
        self::assertSame('„„abc', self::text(self::typography(self::tree('""abc'), ['locale' => 'de'])));
    }

    public function testTextNodeMetadataIsAProseSlot(): void
    {
        $input = self::tree('"body"');
        $input['children'][0]['children'][0]['metadata'] = ['title' => [['type' => 'text', 'value' => '"Title"...']]];
        $output = json_decode(self::json(self::typography($input)), true);
        self::assertSame('“body”', $output['children'][0]['children'][0]['value']);
        self::assertSame([['type' => 'text', 'value' => '“Title”…']], $output['children'][0]['children'][0]['metadata']['title']);
    }

    public function testRequiredExtensionNeedsItsRegistration(): void
    {
        $input = self::tree('"Hello"...');
        $input['extensions'] = [['name' => 'example.foo', 'version' => '1', 'required' => true, 'slots' => []]];
        $definition = new ExtensionDefinition('example.foo', '1');
        self::assertSame('“Hello”…', self::text(self::typography($input, ['extensions' => [$definition]])));
        $this->expectException(CarveTreeError::class);
        self::typography($input);
    }

    public function testNestedProseSlots(): void
    {
        $output = json_decode(self::json(self::typography([
            'type' => 'document',
            'astVersion' => '3.0', 'children' => [
                ['type' => 'heading', 'level' => 2, 'children' => [['type' => 'text', 'value' => '"Title"...']]],
                [

                    'type' => 'block_quote',
                    'children' => [
                        ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '"Nested" -- yes']]],
                    ],
                ],
            ],
        ], ['locale' => 'de'])), true);
        self::assertSame('„Title“…', $output['children'][0]['children'][0]['value']);
        self::assertSame('„Nested“ – yes', $output['children'][1]['children'][0]['children'][0]['value']);
    }

    /**
     * @return iterable<array{0: array<string, mixed>}>
     */
    public static function invalidOptions(): iterable
    {
        yield [['locale' => 1]];
        yield [['unknown' => true]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidOptions')]
    public function testRefusesInvalidOptions(array $options): void
    {
        $this->expectException(CarveOptionError::class);
        self::typography(self::tree('x'), $options);
    }

    public function testGeneratedVariantsStayStableThroughTheWriter(): void
    {
        $words = ['Hallo', 'friend', '45 kW', 'a', 'word'];
        $dashes = ['--', '---', '----', '-----'];
        for ($index = 0; $index < 1000; $index++) {
            $value = str_repeat('a', $index % 3) . '"' . $words[$index % 5] . '" ' . $dashes[$index % 4] . ' '
                . $words[($index * 7) % 5] . '...';
            $block = $index % 6 === 0
                ? ['type' => 'heading', 'level' => $index % 3 + 1, 'children' => [['type' => 'text', 'value' => $value]]]
                : ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $value]]];
            for ($depth = 0; $depth < $index % 4; $depth++) {
                $block = ['type' => 'block_quote', 'children' => [$block]];
            }
            $children = $index % 5 === 0 ? [$block, ['type' => 'code_block', 'value' => "\"code\"...\n"]] : [$block];
            $input = ['type' => 'document', 'astVersion' => '3.0', 'children' => $children];
            $copy = $input;
            $locale = $index % 2 === 1 ? 'en' : 'de';
            $output = self::typography($input, ['locale' => $locale]);
            self::assertSame($copy, $input);
            self::assertSame(self::json($output), self::json(self::typography($output, ['locale' => $locale])));
            $reparsed = json_decode(Engine::encodeTree(Engine::parse(Engine::write($output))), true);
            self::assertTrue(TreeEquality::equal($reparsed, json_decode(Engine::encodeTree($output), true)), $value);
        }
    }

    /**
     * The staged transform on an engine tree: the tree as `smartTypographyTree()` reads it, transformed in a copy.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $document
     * @param array<string, mixed> $options `locale` and `extensions`.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private static function typography(Node|array $document, array $options = []): Node
    {
        foreach (array_diff(array_keys($options), ['locale', 'extensions']) as $name) {
            throw new CarveOptionError($name, 'unknown option', OptionErrorReason::UnknownOption);
        }
        $locale = $options['locale'] ?? 'en';
        if (!is_string($locale)) {
            throw new CarveOptionError('locale', 'expected a string');
        }
        unset($options['locale']);
        $json = $document instanceof Node
            ? Engine::encodeTree($document)
            : (string)json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $copy = TreeReader::read($json, Engine::readerOptions($options));
        (new TreeTypography($locale))->apply($copy);

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $value): array
    {
        return self::paragraph([['type' => 'text', 'value' => $value]]);
    }

    /**
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array $children): array
    {
        return ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];
    }

    private static function text(Node $document): string
    {
        return $document->children[0]->children[0]->f['value'] ?? '';
    }

    /**
     * The canonical JSON of a tree without positions.
     */
    private static function json(Node $tree): string
    {
        return self::canonical(json_decode(Engine::encodeTree($tree), true));
    }

    /**
     * @param array<string, mixed> $tree
     */
    private static function canonical(array $tree): string
    {
        return (string)json_encode(self::strip($tree), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function strip(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::strip(...), $value);
    }
}
