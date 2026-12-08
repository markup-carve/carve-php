<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-068: a caption line cannot spell a paragraph's block image role.
 */
final class ImageOnlyCaption7528Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function captions(): array
    {
        return [
            'table image' => [
                '<table><caption><img src="p.png" alt="t"></caption><tr><td>x</td></tr></table>',
                "| x |\n^ ![t](p.png)\n",
            ],
            'table wrapped image' => [
                '<table><caption><p><img src="p.png" alt="t"></p></caption><tr><td>x</td></tr></table>',
                "| x |\n^ ![t](p.png)\n",
            ],
            'figure image' => [
                '<figure><img src="/i" alt="i"><figcaption><img src="/u" alt="r"></figcaption></figure>',
                "![i](/i)\n^ ![r](/u)\n",
            ],
            'figure wrapped image' => [
                '<figure><img src="/i" alt="i"><figcaption><p><img src="/u" alt="r"></p></figcaption></figure>',
                "![i](/i)\n^ ![r](/u)\n",
            ],
        ];
    }

    #[DataProvider('captions')]
    public function testDirectCaptionParagraphReadsBackWithoutRole(string $html, string $source): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($source, $result->source);
        self::assertSame([], $result->codes());
        $readback = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($readback);
        self::assertSame(
            Corpus::sorted(Corpus::withoutPositions($readback['children'])),
            Corpus::sorted(Corpus::withoutPositions(ImportTree::array($result)['children'])),
        );
    }

    public function testNestedCaptionedImageKeepsItsOwnRole(): void
    {
        $html = '<figure><img src="outer" alt="o"><figcaption>'
            . '<figure><img src="inner" alt="i"><figcaption>inner cap</figcaption></figure>'
            . '</figcaption></figure>';
        $tree = ImportTree::array(Carve::importDocument($html));
        $outerChildren = $tree['children'];
        self::assertIsArray($outerChildren);
        $outer = $outerChildren[0];
        self::assertIsArray($outer);
        $caption = $outer['caption'];
        self::assertIsArray($caption);
        $captionChildren = $caption['children'];
        self::assertIsArray($captionChildren);
        $child = $captionChildren[0];
        self::assertIsArray($child);
        self::assertSame('image', $child['role']);
        self::assertIsArray($child['caption']);
        self::assertSame('caption', $child['caption']['type']);
    }
}
