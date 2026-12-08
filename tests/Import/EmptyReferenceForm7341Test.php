<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7341 (C2-H-186): a form carrier on a reference whose text folds to an empty key is ignored. Port of
 * carve-js#6083.
 */
final class EmptyReferenceForm7341Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string>}>
     */
    public static function shapes(): array
    {
        $shapes = [];
        foreach (['collapsed', 'shortcut'] as $form) {
            $shapes["empty a, $form"] = [
                "<p>a <a data-carve-ref=\"u\" data-carve-ref-$form href=\"/u\"></a> b</p>",
                "a [][u] b\n\n[u]: /u\n",
                ['import-carrier-ignored'],
            ];
            $shapes["whitespace a, $form"] = [
                "<ul><li><a data-carve-ref=\"u\" data-carve-ref-$form href=\"/u\"> </a></li></ul>",
                "- [ ][u]\n\n[u]: /u\n",
                ['import-carrier-ignored'],
            ];
            $shapes["empty alt img, $form"] = [
                "<p>a <img data-carve-ref=\"u\" data-carve-ref-$form src=\"/u\" alt=\"\"> b</p>",
                "a ![][u] b\n\n[u]: /u\n",
                ['import-carrier-ignored'],
            ];
        }
        $shapes['spelled collapsed a'] = [
            '<p><a data-carve-ref="u" data-carve-ref-collapsed href="/u">u</a></p>', "[u][]\n\n[u]: /u\n", [],
        ];
        $shapes['spelled shortcut a'] = [
            '<p><a data-carve-ref="u" data-carve-ref-shortcut href="/u">u</a></p>', "[u]\n\n[u]: /u\n", [],
        ];
        $shapes['spelled shortcut img'] = [
            '<p><img data-carve-ref="u" data-carve-ref-shortcut src="/u" alt="u"></p>', "![u]\n\n[u]: /u\n", [],
        ];

        return $shapes;
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('shapes')]
    public function testEmptyReferenceForm(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html);

        $this->assertSame($source, $result->source);
        $this->assertSame($codes, $result->codes());
    }
}
