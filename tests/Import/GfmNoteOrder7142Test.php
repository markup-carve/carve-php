<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7142: GFM import writes the first definition of every label in source order, unused ones
// included. Cases from carve-js main import/test/gfm-note-order-7142.test.ts; bytes match carve-js main.
final class GfmNoteOrder7142Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function orderProvider(): array
    {
        return [
            'reference order differs' => [
                "t[^b] [^a]\n\n[^a]: one\n\n[^b]: two\n",
                "t[^b] [^a]\n\n[^a]: one\n\n[^b]: two\n",
            ],
            'unused definition stays' => [
                "t[^b]\n\n[^a]: one\n\n[^b]: two\n",
                "t[^b]\n\n[^a]: one\n\n[^b]: two\n",
            ],
            'first of a duplicate label' => [
                "t[^a] [^b]\n\n[^b]: one\n\n[^a]: two\n\n[^b]: three\n",
                "t[^a] [^b]\n\n[^b]: one\n\n[^a]: two\n",
            ],
            'definition before its call' => [
                "[^b]: B\n\nt[^a] [^b]\n\n[^a]: A\n\nend\n",
                "t[^a] [^b]\n\nend\n\n[^b]: B\n\n[^a]: A\n",
            ],
            'numeric labels' => [
                "t[^2] [^1] [^10]\n\n[^10]: x\n\n[^1]: one\n\n[^2]: two\n",
                "t[^2] [^1] [^10]\n\n[^10]: x\n\n[^1]: one\n\n[^2]: two\n",
            ],
            'definition in a list item' => [
                "t[^b] [^a]\n\n- x\n\n  [^b]: two\n\n[^a]: one\n",
                "t[^b] [^a]\n\n- x\n\n[^b]: two\n\n[^a]: one\n",
            ],
            'only unused definitions' => [
                "t\n\n[^a]: one\n",
                "t\n\n[^a]: one\n",
            ],
        ];
    }

    #[DataProvider('orderProvider')]
    public function testDefinitionsKeepSourceOrder(string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }
}
