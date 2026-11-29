<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmAbbreviationExpansionPortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function expansions(): array
    {
        return [
            'strike' => ['~~strike~~', '~strike~'],
            'italic' => ['*italic*', '/italic/'],
            'nested italic' => ['~~*both*~~', '~/both/~'],
            'nested strike' => ['*~~both~~*', '/~both~/'],
            'HTML deletion' => ['<del>strike</del>', '~strike~'],
            'HTML strike' => ['<s>strike</s>', '~strike~'],
            'escaped literal' => ['a\\*b', 'a\\*b'],
        ];
    }

    #[DataProvider('expansions')]
    public function testGfmExpansionUsesReleasedSpelling(string $input, string $expected): void
    {
        $result = Carve::importDocument("*[A]: {$input}\n\nA\n", ['from' => 'gfm']);

        self::assertSame("*[A]: {$expected}\n\nA\n", $result->source);
        self::assertSame([], $result->codes());
        self::assertSame('abbreviation', $result->document['children'][1]['children'][0]['type']);
        self::assertSame($expected, $result->document['children'][1]['children'][0]['expansion']);
    }
}
