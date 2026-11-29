<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports the figure-caption case from 0.1.18 ACaptionSlotFlattensBlocksTest.
 */
final class CaptionFlattenedBlock7119Test extends TestCase
{
    public function testFlattenedDivReportsItsWrapperOnly(): void
    {
        $result = Carve::importHtml('<figure><img src=i alt=x><figcaption><div>y</div></figcaption></figure>');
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
                static fn ($d): array => [$d->code, $d->severity, $d->channel, $d->message, $d->path],
                $result->diagnostics,
            ),
        );
    }

    public function testNestedWrappersKeepTheirOwnLossesInTableCaption(): void
    {
        $html = '<table><caption><div><blockquote><p>y</p></blockquote></div></caption>'
            . '<tr><td>x</td></tr></table>';
        $result = Carve::importHtml($html);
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
        $result = Carve::importHtml($html);
        self::assertSame("![x](i)\n^ xy\n", $result->source);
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
        $result = Carve::importHtml($html);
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
}
