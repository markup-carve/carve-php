<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewClauseCasesTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (($case['kind'] ?? null) === 'view') {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testRenderViewCase(array $case): void
    {
        $source = $case['input'];
        SnippetExpander::$testLimits = $case['host']['limits'] ?? null;
        try {
            $view = Carve::renderView($source, Corpus::caseOptions($case));
        } finally {
            SnippetExpander::$testLimits = null;
        }
        $tree = json_decode(TreeEncoder::renderViewJson($view, $source), true, 512, JSON_THROW_ON_ERROR);
        $expected = $case['expected']['children'];
        self::assertSame(Corpus::sorted($expected), Corpus::sorted(self::stated($expected, $tree['children'])));
    }

    private static function stated(mixed $expected, mixed $actual): mixed
    {
        if (!is_array($expected) || !is_array($actual)) {
            return $actual;
        }
        $out = [];
        foreach ($expected as $key => $value) {
            $out[$key] = self::stated($value, $actual[$key] ?? null);
        }

        return $out;
    }
}
