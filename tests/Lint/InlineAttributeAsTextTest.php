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
            'nested link host' => ['[a [b](u)](dest){#café}', ['inline-attribute-as-text']],
            'bracket across lines' => ["[first\nsecond]{#café}", ['inline-attribute-as-text']],
            'empty attribute block' => ['[a]{}', []],
            'space-only attribute block' => [':x[a]{ }', []],
        ];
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
            if ($diagnostic->code === 'inline-attribute-as-text') {
                $codes[] = $diagnostic->code;
            }
        }

        self::assertSame($expected, $codes);
    }
}
