<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Ast;

use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\TreeBuilder;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-T-082, C2-T-083: the tree builders against the shared cases of builders.json.
 */
final class TreeBuilderTest extends TestCase
{
    /**
     * @var array
     */
    private const BUILDERS = [
        'text', 'emphasis', 'strong', 'code', 'link', 'paragraph', 'heading', 'listItem', 'bulletList', 'orderedList',
        'table', 'codeBlock',
    ];

    /**
     * @throws \RuntimeException
     *
     * @return array<string, mixed>
     */
    private static function fixture(): array
    {
        $json = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/builders.json'), true);

        return is_array($json) ? $json : throw new RuntimeException('builders.json');
    }

    /**
     * @return iterable<string, array{0: array<int, array<string, mixed>>, 1: array<int, mixed>, 2: string}>
     */
    public static function sharedCases(): iterable
    {
        foreach (self::fixture()['cases'] as $case) {
            yield $case['id'] . ' ' . $case['name'] => [$case['blocks'], $case['expected']['children'], $case['expected']['carve']];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, mixed> $children
     * @param string $carve
     */
    #[DataProvider('sharedCases')]
    public function testSharedCase(array $blocks, array $children, string $carve): void
    {
        $document = new Document(array_map(self::evaluate(...), $blocks));
        $encoded = json_decode(Carve::encodeTree($document), true);
        self::assertTrue(TreeEquality::same($children, $encoded['children']), 'encodeTree children');
        $written = Carve::writeWithDiagnostics($document);
        self::assertSame($carve, $written->source);
        self::assertSame([], $written->diagnostics);
        $parsed = json_decode(Carve::encodeTree(Carve::parse($carve, positions: false)), true);
        self::assertTrue(TreeEquality::equal($parsed, $encoded), 'parse(expected.carve) equals the built document');
    }

    public function testCasesUseEveryBuilder(): void
    {
        preg_match_all('/"builder":"(\w+)"/', (string)json_encode(self::fixture()['cases']), $matches);
        $used = array_values(array_unique($matches[1]));
        sort($used);
        $all = self::BUILDERS;
        sort($all);
        self::assertSame($all, $used);
    }

    public function testStartOneIsLeftOut(): void
    {
        $list = (new TreeBuilder())->orderedList([(new TreeBuilder())->listItem('a')], start: 1);
        self::assertStringNotContainsString('start', Carve::encodeTree(new Document([$list])));
    }

    private static function evaluate(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!isset($value['builder'])) {
            return array_map(self::evaluate(...), $value);
        }
        self::assertContains($value['builder'], self::BUILDERS);
        $args = array_map(self::evaluate(...), $value['args']);

        return match ($value['builder']) {
            'bulletList' => (new TreeBuilder())->bulletList($args[0], self::spacing($args[1] ?? [])),
            'orderedList' => (new TreeBuilder())->orderedList($args[0], $args[1]['start'] ?? null, self::spacing($args[1] ?? [])),
            'table' => (new TreeBuilder())->table($args[0], ($args[1]['header'] ?? false) === true),
            default => (new TreeBuilder())->{$value['builder']}(...$args),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function spacing(array $options): ListSpacing
    {
        return ListSpacing::from($options['spacing'] ?? 'tight');
    }
}
