<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DialectPairFlanksTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function pairs(): array
    {
        return [
            'the ends of the text' => ['==x==', '{=x=}'],
            'punctuation of three bytes' => ['€==x==€', '€{=x=}€'],
            'punctuation of four bytes' => ['😀==x==😀', '😀{=x=}😀'],
            'a letter of two bytes before' => ['é==x==', 'é=x='],
            'a letter of three bytes behind' => ['==x==漢', '=x=漢'],
            'a letter of four bytes before' => ['𠀀==x==', '𠀀=x='],
            'a letter two characters away' => ['a€==x==€a', 'a€{=x=}€a'],
        ];
    }

    #[DataProvider('pairs')]
    public function testOnlyTheAdjacentCharactersDecide(string $markdown, string $carve): void
    {
        foreach ([false, true] as $superscript) {
            $host = new PhpImport(ImportFormat::Markdown, highlight: true, superscript: $superscript);
            self::assertSame($carve . "\n", Carve::importDocument($markdown, null, $host)->source);
        }
    }

    #[DataProvider('dialects')]
    public function testManyPairsInOneParagraphAreLinear(bool $superscript): void
    {
        $host = new PhpImport(ImportFormat::Markdown, highlight: true, superscript: $superscript);
        $unit = '==term== ' . str_repeat('x', 960) . ' ';
        $small = str_repeat($unit, 400);
        $large = str_repeat($unit, 3200);
        $excess = Linearity::excess(
            static fn () => Carve::importDocument($small, null, $host),
            static fn () => Carve::importDocument($large, null, $host),
            8,
            1,
        );
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function dialects(): array
    {
        return ['highlight' => [false], 'highlight and superscript' => [true]];
    }
}
