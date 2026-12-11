<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports the figure-caption case from 0.1.18 ACaptionSlotFlattensBlocksTest.
 */
final class CaptionFlattenedBlock7119Test extends TestCase
{
    public function testFlattenedDivReportsItsWrapperOnly(): void
    {
        $result = Carve::importDocument('<figure><img src=i alt=x><figcaption><div>y</div></figcaption></figure>');
        self::assertSame("![x](i)\n^ y\n", $result->source);
        self::assertSame(
            [
                [
                    'structure-unspellable',
                    'warning',
                    'render-loss',
                    'Carve source cannot spell a div node here',
                    '/children/0/caption/children/0',
                ],
            ],
            array_map(
                static fn ($d): array => [$d->code->value, $d->severity->value, $d->channel->value, $d->message, $d->path],
                $result->diagnostics,
            ),
        );
    }

    public function testNestedWrappersKeepTheirOwnLossesInTableCaption(): void
    {
        $html = '<table><caption><div><blockquote><p>y</p></blockquote></div></caption>'
            . '<tr><td>x</td></tr></table>';
        $result = Carve::importDocument($html);
        self::assertSame("| x |\n^ y\n", $result->source);
        self::assertSame(
            [
                ['/children/0/caption/children/0', 'Carve source cannot spell a div node here'],
                ['/children/0/caption/children/0/children/0', 'Carve source cannot spell a block_quote node here'],
            ],
            array_map(static fn ($d): array => [$d->path, $d->message], $result->diagnostics),
        );
    }

    public function testMergedParagraphsStillReportBothLostBoundaries(): void
    {
        $html = '<figure><img src=i alt=x><figcaption><div><p>x</p><p>y</p></div></figcaption></figure>';
        $result = Carve::importDocument($html);
        self::assertSame("![x](i)\n^ x y\n", $result->source);
        self::assertSame(
            [
                '/children/0/caption/children/0',
                '/children/0/caption/children/0/children/0',
                '/children/0/caption/children/0/children/1',
            ],
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }

    public function testParagraphInSiblingCaptionBlockKeepsBoundaryLoss(): void
    {
        $html = '<figure><img src=i alt=x><figcaption><div><p>x</p></div><p>y</p></figcaption></figure>';
        $result = Carve::importDocument($html);
        self::assertSame("![x](i)\n^ x y\n", $result->source);
        self::assertSame(
            [
                '/children/0/caption',
                '/children/0/caption/children/0',
                '/children/0/caption/children/0/children/0',
            ],
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }

    public function testOtherBlockTextDeterminesWhetherParagraphSurvives(): void
    {
        $prefix = '<figure><img src=i alt=x><figcaption><div><p>x!</p>';
        $suffix = '</div></figcaption></figure>';
        $cases = [
            ['<h1>y</h1>', "![x](i)\n^ x! y\n", [0, 1, 2]],
            ['<pre>y</pre>', "![x](i)\n^ x! y\n", [0, 1, 2]],
        ];
        foreach ($cases as [$block, $source, $losses]) {
            $result = Carve::importDocument($prefix . $block . $suffix);
            self::assertSame($source, $result->source);
            $paths = [
                '/children/0/caption/children/0',
                '/children/0/caption/children/0/children/0',
                '/children/0/caption/children/0/children/1',
            ];
            self::assertSame(
                array_map(static fn (int $at): string => $paths[$at], $losses),
                array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
            );
        }
    }

    public function testLeafAutolinkInSiblingHeadingKeepsParagraphLoss(): void
    {
        $html = '<figure><img src=i alt=x><figcaption><div><p>x</p><h1>y</h1></div></figcaption></figure>';
        $tree = ImportTree::array(Carve::importDocument($html));
        $tree['children'][0]['caption']['children'][0]['children'][1]['children'] = [
            ['type' => 'autolink', 'href' => 'https://a.test'],
        ];
        $result = Carve::writeWithDiagnostics(Opts::doc($tree));
        self::assertSame("![x](i)\n^ x <https://a.test>\n", $result->source);
        self::assertSame(
            [
                '/children/0/caption/children/0',
                '/children/0/caption/children/0/children/0',
                '/children/0/caption/children/0/children/1',
            ],
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }

    public function testParagraphAttributesKeepTheirOwnLoss(): void
    {
        $html = '<figure><img src=i alt=x><figcaption><div><p id=a>y</p></div></figcaption></figure>';
        $result = Carve::importDocument($html);
        self::assertSame("![x](i)\n^ y\n", $result->source);
        self::assertSame(
            [
                '/children/0/caption/children/0',
                '/children/0/caption/children/0/children/0',
            ],
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }

    public function testManyCaptionsReportOneWrapperEach(): void
    {
        $html = str_repeat('<figure><img src=i alt=x><figcaption><div>y</div></figcaption></figure>', 64);
        $result = Carve::importDocument($html);
        self::assertCount(64, $result->diagnostics);
        foreach ($result->diagnostics as $at => $diagnostic) {
            self::assertSame('/children/' . $at . '/caption/children/0', $diagnostic->path);
            self::assertSame('Carve source cannot spell a div node here', $diagnostic->message);
        }
    }
}
