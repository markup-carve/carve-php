<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7316 (C2-M-050, C2-M-069): an `<a>` with `href` and no content is a spellable empty link, so the import keeps
 * it. Port of carve-js#6071.
 */
final class EmptyHtmlLink7316Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<string>}>
     */
    public static function shapes(): array
    {
        return [
            'CC-2748 empty link between text' => ['<p>a <a href="/u"></a> b</p>', "a [](/u) b\n", []],
            'empty destination as a heading child' => ['<h1><a href=""></a></h1>', "= []()\n", []],
            'attribute-only link' => ['<p>a<a href="/u" class="c"></a>b</p>', "a[](/u){.c}b\n", []],
            'link around a dropped empty code' => ['<p>a<a href="x"><code></code></a>b</p>', "a[](x)b\n", []],
            'link around a dropped empty em' => ['<p>a<a href="x"><em></em></a>b</p>', "a[](x)b\n", []],
            'anchor without href' => ['<p>a <a></a> b</p>', "a  b\n", []],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('shapes')]
    public function testEmptyLinkImport(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html);

        $this->assertSame($source, $result->source);
        $this->assertSame($codes, $result->codes());
    }

    public function testTreeHoldsTheEmptyLink(): void
    {
        $result = Carve::importDocument('<p>a <a href="/u"></a> b</p>');

        $this->assertSame(Corpus::sorted([
            [
                'type' => 'paragraph',
                'children' => [
                    ['type' => 'text', 'value' => 'a '],
                    ['type' => 'link', 'children' => [], 'href' => '/u'],
                    ['type' => 'text', 'value' => ' b'],
                ],
            ],
        ]), Corpus::sorted(ImportTree::array($result)['children']));
    }
}
