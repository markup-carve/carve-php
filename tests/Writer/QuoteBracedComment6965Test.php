<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuoteBracedComment6965Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'glued second line' => [
                "> /{=\\`{//`{%\n>%}\n",
                "> /\\{=\\`\\{\\//\\`{%\n> > %}\n",
            ],
            'authored escaped form' => [
                "> /\\{=\\`\\{\\//\\`{%\n> > %}\n",
                "> /\\{=\\`\\{\\//\\`{%\n> > %}\n",
            ],
            'authored compact second line' => [
                "> /{=\\`{//`{%\n> >%}\n",
                "> /{=\\`{//`{%\n> >%}\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testQuoteFallback(string $input, string $expected): void
    {
        WrittenAs::assert($expected, Carve::format($input));
    }
}
