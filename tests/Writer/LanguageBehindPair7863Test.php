<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-069: an attribute block that holds only a language ends a bare pair before a letter (carve-php#7863).
 */
final class LanguageBehindPair7863Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'strong' => ["*x*{:fr}a\n"];
        yield 'emphasis' => ["/x/{:fr}a\n"];
        yield 'a pair in a pair' => ["/*x*{:fr}a/\n"];
        yield 'a cell' => ["| *x*{:fr}a |\n| --- |\n"];
        yield 'braces that the start needs' => ["a{*x*}{:fr}a\n"];
    }

    #[DataProvider('sources')]
    public function testKeepsTheBareForm(string $source): void
    {
        self::assertSame($source, Carve::format($source));
    }
}
