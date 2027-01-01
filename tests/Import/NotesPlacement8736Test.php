<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-064: text in a later footnote section stands behind the first one (carve#8736).
 */
final class NotesPlacement8736Test extends TestCase
{
    /**
     * @var string
     */
    private const FIRST = '<section class=footnotes><ol><li id=x>a</ol></section>';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inputs(): array
    {
        return [
            'text before the later list' => [
                self::FIRST . '<section class=footnotes>b<ol></ol></section>',
                "::: footnotes\n\n:::\n\nb\n\n[^x]: a\n",
            ],
            'text behind the later list' => [
                self::FIRST . '<section class=footnotes><ol><li id=y>c</ol>b</section>',
                "::: footnotes\n\n:::\n\nb\n\n[^x]: a\n\n[^y]: c\n",
            ],
            'a later list alone' => [
                self::FIRST . '<section class=footnotes><hr><ol><li id=y>c</ol></section>',
                "[^x]: a\n\n[^y]: c\n",
            ],
        ];
    }

    #[DataProvider('inputs')]
    public function testTheDirectiveHoldsThePlace(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'html']))->source);
    }
}
