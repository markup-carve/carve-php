<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownExport;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownEdgeNestedMarks8190Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function rows(): array
    {
        return [
            'emphasis closing with strong' => ['*a /b/*', "**a *b***\n"],
            'strong closing with emphasis' => ['/a *b*/', "*a **b***\n"],
            'emphasis opening with strong' => ['*/a/ b*', "***a* b**\n"],
            'strong opening with emphasis' => ['/*a* b/', "***a** b*\n"],
            'punctuation inside' => ['*a, /b./*', "**a, *b.***\n"],
            'smart quote beside' => ['*a "/b/"*', "**a “*b*”**\n"],
            'smart quote at the edge' => ['*"/b/*', "**“*b***\n"],
            'symbol that one reader counts as punctuation' => ['{*{/b/}.{/✅b/}*}', "***b*.<em>✅b</em>**\n"],
            'both edges keep the element' => ['{*{/b/}*}', "**<em>b</em>**\n"],
            'edge whitespace keeps the element' => ['{*a {/b/} *}', "**a <em>b</em>**\n"],
            'whitespace both sides of a strong (carve#8069)' => ['{/ {*b*} /}', "***b***\n"],
        ];
    }

    #[DataProvider('rows')]
    public function testExportInBothPaths(string $source, string $expected): void
    {
        $tree = Carve::parse($source);
        self::assertSame($expected, Carve::writeTo('markdown', $tree));
        $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
        self::assertSame($expected, $typed->output);
        self::assertSame($this->marks(Carve::render($source)), $this->marks(Carve::render($this->reimported($expected))));
    }

    public function testGeneratedVariantsKeepTheHierarchy(): void
    {
        $sources = $this->variants();
        self::assertCount(5280, $sources);
        foreach ($sources as $source) {
            $tree = $this->marks(Carve::render($source));
            $exported = Carve::writeTo('markdown', Carve::parse($source));
            self::assertSame($tree, $this->marks(Carve::render($this->reimported($exported))), $source);
            $again = Carve::writeTo('markdown', Carve::parse($this->reimported($exported)));
            self::assertSame($tree, $this->marks(Carve::render($this->reimported($again))), $source);
            self::assertSame($again, Carve::writeTo('markdown', Carve::parse($this->reimported($again))), $source);
        }
    }

    /**
     * The carve-js test's variants: outer and inner mark, the text beside, the inner word, what follows, container.
     *
     * @return array<string>
     */
    private function variants(): array
    {
        $sides = ['a', 'a ', 'a, ', '(', '"', 'a b ', '7 ', 'x(', ' ', '.', 'a✅'];
        $words = ['b', 'b.', '(b)', 'b c', 'b_c', '✅b', 'b€', '«b»'];
        $outsides = ['', ' z', 'z', '.', ' {/q/}'];
        $containers = ['', '> ', '- '];
        $sources = [];
        foreach (['*', '/'] as $outer) {
            $inner = $outer === '*' ? '/' : '*';
            foreach ($sides as $side) {
                foreach ($words as $word) {
                    foreach ($outsides as $outside) {
                        foreach ($containers as $container) {
                            $nested = '{' . $inner . $word . $inner . '}';
                            $sources[] = "{$container}{{$outer}{$side}{$nested}{$outer}}{$outside}";
                            $reversed = implode('', array_reverse(mb_str_split($side)));
                            $sources[] = "{$container}{{$outer}{$nested}{$reversed}{$outer}}{$outside}";
                        }
                    }
                }
            }
        }

        return $sources;
    }

    private function reimported(string $markdown): string
    {
        return Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source;
    }

    /**
     * @return array<string>
     */
    private function marks(string $html): array
    {
        preg_match_all('#</?(?:em|strong)>#', $html, $matches);

        return $matches[0];
    }
}
