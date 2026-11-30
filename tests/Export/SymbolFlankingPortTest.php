<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js for carve#7180: cmark-gfm 0.29 counts only ASCII punctuation and Unicode P, and micromark reads an
 * astral character as a letter, so a run is written as Markdown only where every reader flanks it.
 */
final class SymbolFlankingPortTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'bmp symbol before' => ['a→*!b*', "a→<strong>!b</strong>\n"],
            'emoji before' => ['a😀*!b*', "a😀<strong>!b</strong>\n"],
            'bmp symbol after' => ['*b!*→a', "<strong>b!</strong>→a\n"],
            'symbols on both sides' => ['a+*¿b«*→c', "a+<strong>¿b«</strong>→c\n"],
            'delete' => ['a±{~¿b中~}→c', "a±<del>¿b中</del>→c\n"],
            'emoji then bmp symbol inside' => ['a😀*→b*', "a😀<strong>→b</strong>\n"],
            'bmp symbol inside then emoji' => ['*b→*😀a', "<strong>b→</strong>😀a\n"],
            'letter inside after symbol' => ['a→*b*', "a→**b**\n"],
            'letter inside after emoji' => ['a😀*b*', "a😀**b**\n"],
            'unicode punctuation outside' => ['a—*!b*', "a—**!b**\n"],
            'underscores pairing for one reader' => ['x«_¿y→_🎉z', "x«\\_¿y→\\_🎉z\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testRunsFlankForEveryReader(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
