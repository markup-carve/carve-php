<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-055, C2-W-088: behind an escaped brace a mark is no braced opener's, so it stays bare where carve-js leaves it
 * bare (carve-php#6331), and keeps the backslash where carve-js's repair pairs it.
 */
final class MarkBehindEscapedBraceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCanonical(): array
    {
        return [
            'slash run before the closer' => ['{//a\\{///}', '{//a\\{///}'],
            'star run before the closer' => ['{**a\\{***}', '{**a\\{***}'],
            'slash run before a word' => ['{//a\\{//a}/}', '{//a\\{//a}/}'],
            'slash run inside an underline' => ['{_{//a\\{///}_}', '{_{//a\\{///}_}'],
            'star run in link text' => ['[{**a\\{***}](u)', '[{**a\\{***}](u)'],
            'slash run behind a spaced mark before a word' => ['{/ /a\\{//b/}', '{/ /a\\{//b/}'],
            // carve-js's probe of the content alone pairs these marks, so they keep the backslash.
            'slash run behind a spaced mark' => ['{/ /a\\{///}', '{/ \\/a\\{/\\//}'],
            'slash run before a later slash' => ['{/ /a\\{//x//}', '{/ \\/a\\{/\\/x//}'],
        ];
    }

    #[DataProvider('provideCanonical')]
    public function testWritesTheMarksCarveJsWrites(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        $tree = json_decode(Carve::toJson($source), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expected . "\n", Carve::write($tree));
        self::assertSame(Carve::toHtml($source), Carve::toHtml($expected));
    }
}
