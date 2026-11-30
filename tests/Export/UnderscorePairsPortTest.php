<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports the carve-js Markdown export underscore pairing: a literal underscore takes a backslash only where another
 * underscore of the same inline text could close or open emphasis with it.
 */
final class UnderscorePairsPortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'closers only' => ["a_. b_, (_c and d_)\n", "a_. b_, (\\_c and d\\_)\n"],
            'autolink domain' => [
                "- *a@b_.c* {^mail:x^} a@b_.c\n- www. [awww.x](u)\n",
                "- **a<!---->@b_.c** <sup>mail:x</sup> a<!---->@b_.c\n- www\\. [awww.x](u)\n",
            ],
            'opener only in a cell' => [
                "| _(www.p.q)_http:/x and [ftp://q.r](u) | (www.p.q) |\n",
                "|  |  |\n| --- | --- |\n| _(www\\.p.q)_http:/x and [ftp://q.r](u) | (www\\.p.q) |\n",
            ],
            'pair across a strong' => ["*x _a* b_ and :a_b:\n", "**x \\_a** b\\_ and :a_b:\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testUnderscoresEscapeOnlyWhereTheyPair(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
