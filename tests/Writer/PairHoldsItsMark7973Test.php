<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-069, C2-W-088: a pair takes braces where its own delimiter pairs in its content or its content reads on past it,
 * and stays bare otherwise (carve-php#7973).
 */
final class PairHoldsItsMark7973Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        yield 'a run of the outer mark in a nested pair' => ["/*a // b*/\n", "{/*a // b*/}\n"];
        yield 'a mark behind a tag' => ["{/#taga/b/} and{/italic*bold*/}\n", "/#taga\\/b/ and{/italic*bold*/}\n"];
    }

    #[DataProvider('inputs')]
    public function testBracesOnlyAPairThatHoldsItsMark(string $input, string $source): void
    {
        self::assertSame($source, Carve::format($input));
        self::assertSame($source, Carve::format($source));
        self::assertSame(Carve::render($input), Carve::render($source));
    }
}
