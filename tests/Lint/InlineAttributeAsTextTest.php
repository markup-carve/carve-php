<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Lint\Linter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InlineAttributeAsTextTest extends TestCase
{
    /**
     * Source boundaries beside parsed inline hosts.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function cases(): array
    {
        return [
            'nested link destination' => ['[a [b](u)](/dest/[span]{#café}/x](y))', []],
            'editorial comment boundary' => ['{# [x #}]{#café}', []],
            'code boundary' => ['`[x`]{#café}', []],
            'formed attribute value' => ['*x*{title="["} ]{#?}', []],
            'formed attribute value in quote' => ['> *x*{title="["} ]{#?}', []],
            'attributed paragraph with invalid inline block' => ["{#p}\n[x]{bad {#a}", ['inline-attribute-as-text']],
            'unquoted value contains a brace' => ['*x*{title=[{x=y}{#?}', ['inline-attribute-as-text']],
            'span attribute run with empty block' => ['[x]{title="["}{} ]{#?}', []],
            'nested link host' => ['[a [b](u)](dest){#café}', ['inline-attribute-as-text']],
            'bracket across lines' => ["[first\nsecond]{#café}", ['inline-attribute-as-text']],
            'empty attribute block' => ['[a]{}', []],
            'space-only attribute block' => [':x[a]{ }', []],
        ];
    }

    public function testUnmatchedQuoteReachesLastBrace(): void
    {
        $cases = [
            '[x]{key="foo}bar}' => [3, 17],
            "[x]{key='foo}bar}" => [3, 17],
            '[x]{key="foo}bar}baz}' => [3, 21],
            '> [x]{key="foo}bar}' => [5, 19],
            '- [x]{key="foo}bar}' => [5, 19],
            '[x]{key="foo\\}bar}' => [3, 18],
            '[x]{key="foo}bar\\}' => [3, 18],
            '[x]{key="foo}bar}\\' => [3, 17],
            '[x]{key="foo} `"` tail}' => [3, 23],
            "[x]{key=\"foo}bar\rbaz}" => [3, 21],
            '[x]{key="a}b}c"' => [3, 11],
        ];
        foreach ($cases as $source => $expected) {
            $ranges = [];
            foreach (Linter::lint($source) as $diagnostic) {
                if ($diagnostic->code->value === 'inline-attribute-as-text') {
                    $ranges[] = [$diagnostic->range?->startOffset, $diagnostic->range?->endOffset];
                }
            }
            self::assertSame([$expected], $ranges, $source);
        }
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testInlineAttributeLint(string $source, array $expected): void
    {
        $codes = [];
        foreach (Linter::lint($source) as $diagnostic) {
            if ($diagnostic->code->value === 'inline-attribute-as-text') {
                $codes[] = $diagnostic->code->value;
            }
        }

        self::assertSame($expected, $codes);
    }
}
