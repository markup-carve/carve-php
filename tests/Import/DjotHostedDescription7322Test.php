<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotHostedDescription7322Test extends TestCase
{
    public function testRawBlockAndParagraphInHostedDescription(): void
    {
        $input = "- : ``` =html\n    <b>x</b>\n    ```\n\n    p\n";
        $expected = "- :: %%\n  : ```=html\n    <b>x</b>\n    ```\n\n    p\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hosts(): iterable
    {
        yield 'ordered item' => ["1. : ``` =html\n     a\n     ```\n\n     p\n"];
        yield 'quote and item' => ["> - : ``` =html\n>     a\n>     ```\n>\n>     p\n"];
        yield 'div and item' => ["::: box\n- : ``` =html\n    a\n    ```\n\n    p\n:::\n"];
    }

    #[DataProvider('hosts')]
    public function testHostedDescriptionsKeepTwoBlocks(string $input): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $description = self::description(ImportTree::array($result));

        self::assertSame(['raw_block', 'paragraph'], array_column($description['children'], 'type'));
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function description(array $node): array
    {
        if (($node['type'] ?? null) === 'definition_description') {
            return $node;
        }
        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) {
                $found = self::description($child);
                if ($found !== []) {
                    return $found;
                }
            }
        }

        return [];
    }
}
