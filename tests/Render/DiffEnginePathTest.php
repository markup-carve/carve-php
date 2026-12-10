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
}
