<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ruled spellings of an emphasis pair whose text begins with its own forced opener.
 */
final class BraceBesideEmphasisEdge8499Test extends TestCase
{
    #[DataProvider('rows')]
    public function testRuledSpelling(string $html, string $expected): void
    {
        $strong = strtr($html, ['em>' => 'strong>', '{/' => '{*', '}/' => '}*', '</em>/' => '</strong>*']);
        foreach ([[$html, $expected], [$strong, str_replace('/', '*', $expected)]] as [$input, $source]) {
            WrittenAs::assert($source, rtrim(Carve::importDocument($input)->source, "\n"), $input);
            self::assertSame($source . "\n", Carve::format($source), $input);
            self::assertSame($input, rtrim(Carve::render($source), "\n"), $input);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rows(): array
    {
        return [
            'row 2, text behind' => ['<p><em>{/ x</em>}</p>', '{/\\{/ x/}}'],
            'row 3, word character behind' => ['<p><em>{/</em>x</p>', '{/\\{//}x'],
            'row 4, two openers' => ['<p><em>{/{/</em>/}</p>', '{/\\{/\\{//}/}'],
            // The plain fallback escapes the marks here instead of bracing the pair (markup-carve/carve#8757).
            'row 5, closer text behind' => ['<p><em>{/{/</em>}/ A</p>', '/\\{\\/\\{\\//\\}\\/ A'],
            'row 6, bare pair' => ['<p><em>{/</em>} c</p>', '/\\{\\//} c'],
        ];
    }
}
