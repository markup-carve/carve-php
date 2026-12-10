<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6887: `RenderView::tree()` is the view as a `Document`, as carve-js `renderView()` returns it.
 */
final class TypedRenderViewRecordTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (($case['kind'] ?? null) === 'view' && is_string($case['input'] ?? null) && !isset($case['host']['limits'])) {
                $out[$case['id']] = [$case['input'], Corpus::caseOptions($case)];
            }
        }

        return $out;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     */
    #[DataProvider('cases')]
    public function testTheTreeIsTheViewWithoutOrigins(string $source, array $options): void
    {
        $view = Carve::renderView($source, ...Opts::render($options));
        $tree = $view->tree();

        self::assertSame(self::withoutOrigins(json_decode($view->json(), true)), json_decode(Carve::encodeTree($tree), true));
        self::assertSame($tree, $view->tree());
    }

    public function testASnippetCopyKeepsItsOriginInTheJsonOnly(): void
    {
        $view = Carve::renderView("{\$v}: X\n\n{{ \$v }}\n");

        self::assertSame('v', json_decode($view->json(), true)['children'][1]['origin']['name']);
        self::assertStringNotContainsString('"origin"', Carve::encodeTree($view->tree()));
        self::assertSame('X', Carve::plainText($view->tree()->children[1]));
    }

    private static function withoutOrigins(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value['type'])) {
            unset($value['origin']);
        }

        return array_map(self::withoutOrigins(...), $value);
    }

    public function testExtensionDataKeepsItsOriginField(): void
    {
        $data = ['org.example.x' => ['origin' => 'keep', 'type' => 'thing']];
        $tree = Carve::decodeTree((string)json_encode([
            'astVersion' => '3.0',
            'extensions' => [['name' => 'org.example.x', 'version' => '1', 'required' => false, 'slots' => []]],
            'document' => ['type' => 'document', 'astVersion' => '3.0', 'data' => $data, 'children' => []],
        ]));

        $view = Carve::renderView($tree)->tree();

        self::assertSame($data, json_decode(Carve::encodeTree($view), true)['data'] ?? null);
    }
}
