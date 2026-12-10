<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotImageAlt7205Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function images(): iterable
    {
        yield 'unresolved' => ['![x][missing]{alt="custom"}', "![x][missing]{alt=custom}\n"];
        yield 'collapsed' => ['![x][]{alt="custom"}', "![x][]{alt=custom}\n"];
        yield 'class' => ['![x][missing]{.c alt="custom"}', "![x][missing]{.c alt=custom}\n"];
        yield 'quote' => ['> ![x][missing]{alt="custom"}', "> ![x][missing]{alt=custom}\n"];
        yield 'list' => ['- ![x][missing]{alt="custom"}', "- ![x][missing]{alt=custom}\n"];
        yield 'siblings' => ['a ![x][missing]{alt="custom"} z', "a ![x][missing]{alt=custom} z\n"];
        yield 'resolved' => ["![x][known]{alt=custom}\n\n[known]: /u", "![x](/u){alt=custom}\n"];
        yield 'inline' => ['![x](/u){alt=custom}', "![x](/u){alt=custom}\n"];

        yield 'carrier collision' => [
            '![x][missing]{data-carve-djot-alt=own alt=custom}',
            "![x][missing]{data-carve-djot-alt=own alt=custom}\n",
        ];

        yield 'carrier without alt' => [
            '![x][missing]{data-carve-djot-alt=own}',
            "![x][missing]{data-carve-djot-alt=own}\n",
        ];

        yield 'uppercase carrier collision' => [
            '![x][missing]{DATA-CARVE-DJOT-ALT=own alt=custom}',
            "![x][missing]{data-carve-djot-alt=own alt=custom}\n",
        ];
    }

    #[DataProvider('images')]
    public function testKeepsAuthoredImageAlt(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        // carve#7232: an unresolved reference loses its image element.
        self::assertSame(preg_match('/\]\[(missing)?\]/', $input) === 1 ? ['structure-unspellable'] : [], $result->codes());
    }

    public function testKeepsLabelAndAuthoredAltAsSeparateImageFields(): void
    {
        $result = Carve::importDocument('![x][missing]{alt=custom}', ...Opts::import(['from' => 'djot']));
        $image = ImportTree::array($result)['children'][0]['children'][0];

        self::assertSame('x', $image['alt']);
        self::assertSame([['alt', 'custom']], $image['attrs']['keyValues']);
    }

    public function testHtmlRouteDoesNotReadTheDjotCarrier(): void
    {
        $result = Carve::importDocument('<p><img alt="x" data-carve-djot-alt="custom"></p>', ...Opts::import(['from' => 'html']));
        $image = ImportTree::array($result)['children'][0]['children'][0];

        self::assertSame('x', $image['alt']);
        self::assertSame([['data-carve-djot-alt', 'custom']], $image['attrs']['keyValues']);
    }

    public function testRejectedDestinationRestoresAuthoredAltOnTheFallbackSpan(): void
    {
        $result = Carve::importDocument('![x](javascript:alert(1)){alt=custom}', ...Opts::import(['from' => 'djot']));

        self::assertSame("[x]{alt=custom}\n", $result->source);
        self::assertSame([['alt', 'custom']], ImportTree::array($result)['children'][0]['children'][0]['attrs']['keyValues']);
        self::assertSame(['import-destination-denied'], $result->codes());
    }
}
