<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReferenceFormReadback7358Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function forms(): array
    {
        return [
            'collapsed link' => [
                '<p>a <a data-carve-ref="u" data-carve-ref-collapsed href="/u">x</a> b</p>',
                "a [x][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'shortcut link' => [
                '<p>a <a data-carve-ref="u" data-carve-ref-shortcut href="/u">x</a> b</p>',
                "a [x][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'collapsed image' => [
                '<p>a <img data-carve-ref="u" data-carve-ref-collapsed src="/u" alt="x"> b</p>',
                "a ![x][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'shortcut image' => [
                '<p>a <img data-carve-ref="u" data-carve-ref-shortcut src="/u" alt="x"> b</p>',
                "a ![x][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'line break label' => [
                '<p>a <a data-carve-ref="u" data-carve-ref-collapsed href="/u"><br></a> b</p>',
                "a [\\\n][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'empty element label' => [
                '<p>a <a data-carve-ref="u" data-carve-ref-collapsed href="/u"><em></em></a> b</p>',
                "a [][u] b\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'shortcut without definition' => [
                '<p><a data-carve-ref="x" data-carve-ref-shortcut>x</a></p>',
                "[x][x]\n", ['import-carrier-ignored'],
            ],
            'smart punctuation' => [
                '<p><a href="/u" data-carve-ref="a -- b" data-carve-ref-shortcut>a – b</a></p>',
                "[a – b][a -- b]\n\n[a -- b]: /u\n", ['import-carrier-ignored'],
            ],
            'matching markup' => [
                '<p><a href="/u" data-carve-ref="*x*" data-carve-ref-collapsed><strong>x</strong></a></p>',
                "[*x*][]\n\n[*x*]: /u\n", [],
            ],
            'matching emphasis' => [
                '<p><a href="/u" data-carve-ref="/a 1/" data-carve-ref-collapsed><em>a 1</em></a></p>',
                "[/a 1/][]\n\n[/a 1/]: /u\n", [],
            ],
            'matching strong shortcut' => [
                '<p><a href="/u" data-carve-ref="*a 1*" data-carve-ref-shortcut><strong>a 1</strong></a></p>',
                "[*a 1*]\n\n[*a 1*]: /u\n", [],
            ],
            'mismatched wrapped key' => [
                '<p><a href="/u" data-carve-ref="x" data-carve-ref-collapsed><strong>x</strong></a></p>',
                "[*x*][x]\n\n[x]: /u\n", ['import-carrier-ignored'],
            ],
            'matching plain label' => [
                '<p><a data-carve-ref="x" data-carve-ref-collapsed>x</a></p>',
                "[x][]\n", [],
            ],
            'block image after repair' => [
                '<blockquote><p><img data-carve-ref="u" data-carve-ref-shortcut src="/u" alt="x"></p></blockquote>',
                "> ![x][u]\n\n[u]: /u\n", ['import-carrier-ignored'],
            ],
            'shortcut image stays inline' => [
                '<ul><li><img data-carve-ref="u" data-carve-ref-shortcut src="/u" alt="u"></li></ul>',
                "- ![u]\n\n[u]: /u\n", [],
            ],
        ];
    }

    /**
      * @param string $html
     * @param string $source
@param array<string> $codes
     */
    #[DataProvider('forms')]
    public function testForm(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($source, $result->source);
        self::assertSame($codes, $result->codes());
    }
}
