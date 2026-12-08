<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlAnchorImage7343Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function imageFlows(): array
    {
        return [
            'list item' => ['<ul><li><a><img src="i.png" alt="a"></a></li></ul>', "- ![a](i.png)\n"],
            'ordered list' => ['<ol><li><a><img src="i.png" alt="a"></a></li></ol>', ". ![a](i.png)\n"],
            'quote' => ['<blockquote><a><img src="i.png" alt="a"></a></blockquote>', "> ![a](i.png)\n"],
            'explicit paragraph' => ['<p><a><img src="i.png" alt="a"></a></p>', "![a](i.png)\n"],
            'following block' => [
                '<ul><li><a><img src="i.png" alt="a"></a><p>tail</p></li></ul>',
                "- ![a](i.png)\n\n  tail\n",
            ],
            'attributed anchor' => [
                '<ul><li><a class="x"><img src="i.png" alt="a"></a></li></ul>',
                "- [![a](i.png)]{.x}\n",
            ],
        ];
    }

    #[DataProvider('imageFlows')]
    public function testImageRoleAfterInlineNormalization(string $html, string $source): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testListImageHasAnImageRoleParagraph(): void
    {
        $result = Carve::importDocument('<ul><li><a><img src="i.png" alt="a"></a></li></ul>');
        $paragraph = ImportTree::array($result)['children'][0]['children'][0]['children'][0];
        self::assertSame('image', $paragraph['role'] ?? null);
        self::assertSame('image', $paragraph['children'][0]['type']);
    }
}
