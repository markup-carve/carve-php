<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6408: djot.js ends a list at an unindented line that opens an attribute block, even one that closes on a
// later line, so the block's attributes go to the next paragraph (carve-js main output).
final class DjotListAttributeBlock6408Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'ticket' => ["- a\n{.c\n .d}\npara\n", "- a\n\n{.c .d}\npara\n"],
            'one-line' => ["- a\n{.c}\npara\n", "- a\n\n{.c}\npara\n"],
            'id-and-key' => ["- a\n{#i\n k=v}\npara\n", "- a\n\n{#i k=v}\npara\n"],
            'open-brace' => ["- a\n{\n .d}\npara\n", "- a\n\n{.d}\npara\n"],
            'ordered' => ["1. a\n{.c\n .d}\npara\n", ". a\n\n{.c .d}\npara\n"],
            'task' => ["- [ ] a\n{.c\n .d}\npara\n", "- [ ] a\n\n{.c .d}\npara\n"],
            'nested' => ["- o\n\n  - a\n  {.c\n   .d}\n  para\n", "- o\n  - a\n\n  {.c .d}\n  para\n"],
            'in-div' => ["::: d\n- a\n{.c\n .d}\npara\n:::\n", "::: d\n- a\n\n{.c .d}\npara\n:::\n"],
            'second-item' => ["- a\n- b\n{.c\n .d}\npara\n", "- a\n- b\n\n{.c .d}\npara\n"],
            'lazy-text-stays' => ["- a\n{.c d\n .d}\npara\n", "- a\n  \\{.c d\n  .d}\n  para\n"],
            'refused-run-is-text' => ["- a\n{.c\n text}\npara\n", "- a\n\n\\{.c\ntext}\npara\n"],
            'refused-run-at-top' => ["x\n\n{.c\n text}\npara\n", "x\n\n\\{.c\ntext}\npara\n"],
            'refused-percent' => ["x\n\n{.c\n .d%}\npara\n", "x\n\n\\{.c\n.d%}\npara\n"],
            'unindented-in-fence' => ["- a\n\n  ```\n{.c\n .d}\n  ```\nend\n", "- a\n\n  ```\n  ```\n\n{.c .d}\n```\nend\n```\n"],
            'missing-value-stays' => ["- a\n{k=\n .d}\npara\n", "- a\n  \\{k=\n  .d}\n  para\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testEndsTheListWhereDjotJsOpensAnAttributeBlock(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
