<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The engine path of renderDiff() (extensions, a legacy code block renderer, listTable or a host adapter) writes the
 * pinned shapes of `diff-render-rdiff6.json` as the readonly path and carve-js do.
 */
final class DiffEnginePathTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function cases(): array
    {
        $source = file_get_contents(__DIR__ . '/diff-render-rdiff6.json');
        self::assertIsString($source);
        $out = [];
        foreach (json_decode($source, true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
            $out[$case['id']] = [$case['before'], $case['after'], $case['expected']['html']];
        }

        return $out;
    }

    #[DataProvider('cases')]
    public function testEnginePath(string $before, string $after, string $html): void
    {
        self::assertSame(
            $html,
            Engine::renderDiff(TypedSources::internal(Carve::parse($before)), TypedSources::internal(Carve::parse($after)), []),
        );
    }

    /**
     * carve#7995: a `data-value` attribute of a live item is not its ordinal, so the item still states one.
     */
    public function testADataValueAttributeIsNotTheLiveOrdinal(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("1. B\n")), true, 512, JSON_THROW_ON_ERROR);
        $tree['children'][0]['children'][0]['attrs'] = ['keyValues' => [['data-value', 'x']]];
        $after = Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR));
        $before = Carve::parse("1. A\n2. B\n");
        $item = '<li value="1" data-value="x"><ins class="carve-diff">B</ins></li>';

        self::assertStringContainsString($item, Carve::renderDiff($before, $after));
        self::assertStringContainsString(
            $item,
            Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), []),
        );
    }
}
